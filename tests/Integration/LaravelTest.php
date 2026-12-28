<?php

declare(strict_types=1);

namespace Tasalio\Tests\Integration;

use Illuminate\Auth\GenericUser;
use Illuminate\Config\Repository;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route as RouteObject;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification as Notifications;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Process\Process;
use Tasalio\Client;
use Tasalio\Laravel\TasalioServiceProvider;
use Tasalio\Span;
use Tasalio\Tests\Support\RecordingTransport;
use Tasalio\Tests\Support\Wire;

/**
 * The Laravel integration in a real application, without a server: requests through the HTTP
 * kernel, sync jobs, queue events as a worker fires them, and every hook handed what breaks it.
 * Several requests through one application stand in for a worker runtime such as Octane.
 */
final class LaravelTest extends TestCase
{
    private static int $sentDuringRequest = -1;
    private static int $stackDepth = 0;

    /** @var array<string, mixed> tasalio config for the next setUp() */
    private static array $config = [];
    private RecordingTransport $transport;
    private Application $app;

    protected function setUp(): void
    {
        $base = sys_get_temp_dir().'/tasalio-laravel-'.getmypid();
        foreach (['bootstrap/cache', 'storage/framework/cache', 'storage/framework/views', 'storage/logs'] as $dir) {
            @mkdir($base.'/'.$dir, 0o777, true);
        }
        $this->transport = new RecordingTransport();
        $transport = $this->transport;
        self::$sentDuringRequest = -1;

        $this->app = Application::configure($base)
            ->withRouting(using: static function () use ($transport): void {
                Route::get('/orders/{id}', static function (string $id) {
                    Container::getInstance()->make(Client::class)->setTag('order', $id);
                    if (request()->query('user') !== null) {
                        Container::getInstance()->make(Client::class)->setUser(request()->string('user')->toString());
                    }
                    DB::select('select ? as id', [$id]);
                    self::$stackDepth = \count(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS));
                    app()->terminating(static fn () => Container::getInstance()->make(Client::class)->track('after_response'));

                    return 'order '.$id;
                });
                Route::get('/later', static function () {
                    Container::getInstance()->make(Client::class)->setUser('7');
                    app()->terminating(static fn () => Container::getInstance()->make(Client::class)->track('terminating'));
                    \Illuminate\Support\defer(static fn () => Container::getInstance()->make(Client::class)->track('deferred'));

                    return 'later';
                });
                Route::get('/charges/{id}', static function (string $id) {
                    Http::fake();
                    Http::get('https://user:pass@api.example.com/v1/charges/'.$id.'?expand=1');

                    throw new \RuntimeException('charge failed');
                });
                Route::get('/checkout', static function () use ($transport) {
                    Auth::setUser(new GenericUser(['id' => '42']));
                    dispatch_sync(new SendReceipt());
                    try {
                        dispatch_sync(new FailingJob(new IgnoredFailure('not reported')));
                    } catch (IgnoredFailure) {
                    }
                    self::$sentDuringRequest = \count($transport->requests);
                    throw new \RuntimeException('checkout failed');
                });
            })
            ->withMiddleware()
            ->withExceptions(static function (Exceptions $exceptions): void {
                $exceptions->dontReport(IgnoredFailure::class);
                $exceptions->dontFlash('door_code');
            })
            ->withProviders([TasalioServiceProvider::class])
            ->create();
        $this->app->beforeBootstrapping(RegisterProviders::class, static function (Application $app) use ($transport): void {
            $app->make(Repository::class)->set('tasalio', self::$config + ['key' => 'tsl_sk_laravel', 'enabled' => true, 'heartbeats' => 'true', 'trace_propagation_targets' => [' api.internal'], 'options' => ['transport' => $transport, 'autoFlush' => false, 'logger' => static function (): void {}]]);
            $app->make(Repository::class)->set('database.default', 'sqlite');
            $app->make(Repository::class)->set('database.connections.sqlite.database', ':memory:');
            $app->make(Repository::class)->set('queue.default', 'sync');
            $app->make(Repository::class)->set('logging.default', 'null');
            $app->make(Repository::class)->set('mail.default', 'discard');
            $app->make(Repository::class)->set('mail.mailers.discard', ['transport' => 'discard']);
        });
        $this->app->make(Kernel::class)->bootstrap();
    }

    protected function tearDown(): void
    {
        $this->app->flush();
        Container::setInstance(null);
        HandleExceptions::flushState($this);
    }

    public function testARequestIsTracedAndSentAfterTheTerminatingCallbacks(): void
    {
        $response = $this->get('/orders/7');

        self::assertSame(200, $response);
        $server = $this->span(Span::SERVER);
        self::assertSame('GET /orders/{id}', $server['name']);
        $query = $this->span(Span::CLIENT);
        self::assertSame($server['spanId'], $query['parentSpanId']);
        self::assertContains('after_response', array_column($this->transport->records('/v1/batch', 'batch'), 'name'));
    }

    public function testTerminatingCallbacksAndDeferredWorkKeepTheRequestsUserAndTrace(): void
    {
        $this->get('/later');

        $server = $this->span(Span::SERVER);
        $events = $this->transport->records('/v1/batch', 'batch');
        self::assertSame(['deferred', 'terminating'], array_column($events, 'name'));
        foreach ($events as $event) {
            self::assertSame('7', $event['user_id'] ?? null);
            self::assertSame($server['traceId'], $event['trace_id'] ?? null);
        }
    }

    public function testAJobThatFailsOrTimesOutIsAFailedSpanAndATimeoutIsSentAtOnce(): void
    {
        $events = $this->app->make(Dispatcher::class);
        $events->dispatch(new JobProcessing('redis', $this->job('A')));
        $events->dispatch(new JobFailed('redis', $this->job('A'), new \RuntimeException('gave up')));
        $events->dispatch(new JobProcessed('redis', $this->job('A')));
        $events->dispatch(new JobProcessing('redis', $this->job('B')));
        $events->dispatch(new JobTimedOut('redis', $this->job('B')));

        self::assertSame(['gave up', 'timed out'], array_map(static fn (array $s): mixed => Wire::get($s, 'status', 'message'), $this->transport->spans()));
        self::assertSame([], $this->transport->records('/v1/errors', 'errors'));
    }

    public function testAFailedQuerysValuesStayInTheAppWhereverItsMessageIsSent(): void
    {
        $error = new QueryException('mysql', "select * from users where email = ? and token = ? and plan = 'gold'", ['dana@okafor.example', 'letmein'], new \RuntimeException('no such table'));

        $client = $this->app->make(Client::class);
        $client->captureException(new \RuntimeException('Checkout failed', 0, $error));
        $client->log('error', $error->getMessage(), ['exception' => $error, 'cause' => $error]);
        try {
            $client->startSpan('checkout', static fn () => throw $error);
        } catch (QueryException) {
        }
        $client->flush();

        $sent = implode("\n", array_map(static fn (array $request): string => json_encode($request['body'], \JSON_THROW_ON_ERROR), $this->transport->requests));
        self::assertStringContainsString('no such table (Connection: mysql, SQL: select * from users where email = ? and token = ? and plan = ?)', $sent);
        self::assertStringNotContainsString('dana@okafor.example', $sent);
        self::assertStringNotContainsString('letmein', $sent);
    }

    public function testMailAndNotificationsAreSpansWithoutAddresses(): void
    {
        Mail::extend('discard', static fn () => new NullTransport());
        $client = $this->app->make(Client::class);
        $unit = $client->startUnit('mailer');
        Mail::raw('hello', static fn (\Illuminate\Mail\Message $message) => $message->to('ada@example.com')->subject('hi'));
        Notifications::route(PingChannel::class, 'ada@example.com')->notifyNow(new Ping());
        Notifications::route(PingChannel::class, 'ada@example.com')->notifyNow(new Ping(fail: true));
        $unit->end();
        $client->flush();

        $spans = array_values(array_filter($this->transport->spans(), static fn (array $s): bool => $s['name'] !== 'mailer'));
        self::assertSame(['mail.send', 'notification.send', 'notification.send'], array_column($spans, 'name'));
        self::assertSame([Span::CLIENT, Span::CLIENT, Span::CLIENT], array_column($spans, 'kind'));
        self::assertSame(PingChannel::class, Wire::attribute($spans[1], 'notification.channel'));
        self::assertSame([0, 0, 2], array_map(static fn (array $s): mixed => Wire::get($s, 'status', 'code'), $spans));
        self::assertStringNotContainsString('ada@', (string) json_encode($spans));
    }

    public function testTheNextRequestDoesNotSendInsideTheFloorAnUnavailableHostSet(): void
    {
        $batches = fn (): int => \count(array_filter($this->transport->requests, static fn (array $r): bool => $r['path'] === '/v1/batch'));
        $this->transport->respond(503, null, [], '/v1/batch');
        $this->get('/orders/1');
        self::assertSame(1, $batches());

        $this->get('/orders/2');
        self::assertSame(1, $batches(), 'the end of a request lifted the 10 s floor');

        self::assertTrue($this->app->make(Client::class)->flush(), 'an explicit flush did not try again at once');
    }

    public function testARequestSendsItsRouteSafeHeadersAndReducedUrls(): void
    {
        $kernel = $this->app->make(Kernel::class);
        $request = Request::create('/charges/ch_3NqLk2Ab9xYz0123?token=abc', server: [
            'HTTP_USER_AGENT' => 'curl/8', 'HTTP_REFERER' => 'https://app.example.com/u/dana@example.com?x=1', 'HTTP_X_API_KEY' => 'k1', 'HTTP_CF_CONNECTING_IP' => '203.0.113.7',
        ]);
        $kernel->terminate($request, $kernel->handle($request));

        $errors = $this->transport->records('/v1/errors', 'errors');
        self::assertSame('/charges/{id}', Wire::get($errors, 0, 'request', 'url'));
        self::assertEqualsCanonicalizing(['host', 'user-agent', 'referer', 'accept', 'accept-language'], array_keys((array) Wire::get($errors, 0, 'request', 'headers')));
        self::assertSame('https://app.example.com/u/*', Wire::get($errors, 0, 'request', 'headers', 'referer'));
        $server = $this->span(Span::SERVER);
        self::assertSame('/charges/{id}', Wire::attribute($server, 'url.path'));
        self::assertSame('https://api.example.com/v1/charges/*', Wire::attribute($this->span(Span::CLIENT), 'url.full'));
    }

    public function testASyncJobNestsInTheRequestAndIgnoredFailuresStayIgnored(): void
    {
        self::assertSame(500, $this->get('/checkout'));

        $errors = $this->transport->records('/v1/errors', 'errors');
        self::assertSame(['checkout failed'], array_map(static fn (array $e): mixed => Wire::get($e, 'exceptions', 0, 'value'), $errors));
        self::assertSame('framework', Wire::get($errors, 0, 'mechanism', 'type'));
        self::assertSame('42', $errors[0]['user_id'] ?? null);
        self::assertSame('/checkout', Wire::get($errors, 0, 'context', '$route'));

        $ran = array_values(array_filter($this->transport->records('/v1/batch', 'batch'), static fn (array $e): bool => $e['name'] === 'receipt_sent'));
        self::assertSame('42', $ran[0]['user_id'] ?? null, 'the sync job carried the request user');
        $server = $this->span(Span::SERVER);
        foreach ($this->transport->spans() as $span) {
            if ($span['kind'] === Span::CONSUMER) {
                self::assertSame($server['traceId'], $span['traceId']);
            }
        }
        self::assertSame(0, self::$sentDuringRequest, 'the sync job sent before the response');
    }

    public function testRequestsInOneWorkerShareNothing(): void
    {
        for ($i = 1; $i <= 100; ++$i) {
            $this->get('/orders/'.$i.($i === 1 ? '?user=7' : ''));
        }
        $servers = array_values(array_filter($this->transport->spans(), static fn (array $s): bool => $s['kind'] === Span::SERVER));
        self::assertCount(100, $servers);
        self::assertCount(100, array_unique(array_column($servers, 'traceId'), \SORT_REGULAR));
        $users = array_map(static fn (array $s): ?string => Wire::attribute($s, 'user.id'), $servers);
        self::assertSame('7', $users[0]);
        self::assertSame([null], array_values(array_unique(\array_slice($users, 1), \SORT_REGULAR)));

        $memory = memory_get_usage();
        $depth = self::$stackDepth;
        for ($i = 0; $i < 2000; ++$i) {
            $this->get('/orders/'.$i);
            $this->transport->requests = [];
        }
        self::assertLessThan(1_000_000, memory_get_usage() - $memory);
        self::assertSame($depth, self::$stackDepth, 'the handler was wrapped again on a later request');
    }

    public function testWithRequestTracingOffEachRequestStillStartsFresh(): void
    {
        $this->tearDown();
        self::$config = ['integrations' => ['requests' => false]];
        try {
            $this->setUp();
        } finally {
            self::$config = [];
        }
        $this->get('/orders/1?user=7');
        $this->get('/orders/2');
        $this->app->make(Client::class)->flush();

        $events = array_values(array_filter($this->transport->records('/v1/batch', 'batch'), static fn (array $e): bool => $e['name'] === 'after_response'));
        $users = array_map(static fn (array $e): ?string => \is_string($e['user_id'] ?? null) ? $e['user_id'] : null, $events);
        self::assertSame('7', $users[0]);
        self::assertSame([null], array_values(array_unique(\array_slice($users, 1), \SORT_REGULAR)));
        self::assertSame([], array_filter($this->transport->spans(), static fn (array $s): bool => $s['kind'] === Span::SERVER));
    }

    public function testAWorkerJobTakesNoUserFromAnEarlierJob(): void
    {
        $events = $this->app->make(Dispatcher::class);
        $client = $this->app->make(Client::class);

        $this->app->instance('request', Request::create('/'));
        $events->dispatch(new JobProcessing('redis', $this->job('A')));
        Auth::setUser(new GenericUser(['id' => '7']));
        $events->dispatch(new JobProcessed('redis', $this->job('A')));

        $events->dispatch(new JobProcessing('redis', $this->job('B')));
        $client->track('b_ran');
        $events->dispatch(new JobProcessed('redis', $this->job('B')));

        $ran = $this->transport->records('/v1/batch', 'batch');
        self::assertSame('b_ran', $ran[0]['name']);
        self::assertArrayNotHasKey('user_id', $ran[0]);
    }

    public function testJobAndScheduledTaskFailuresFollowTheHandlersRules(): void
    {
        $events = $this->app->make(Dispatcher::class);
        $handler = $this->app->make(ExceptionHandler::class);
        // What the worker and schedule:run do: the event, then the handler's report().
        foreach (['A' => new IgnoredFailure('job ignored'), 'B' => new \RuntimeException('job failed')] as $name => $error) {
            $events->dispatch(new JobProcessing('redis', $this->job($name)));
            $events->dispatch(new JobExceptionOccurred('redis', $this->job($name), $error));
            $handler->report($error);
        }
        $events->dispatch(new JobProcessing('redis', $this->job('C')));
        $events->dispatch(new JobExceptionOccurred('redis', $this->job('C'), new \RuntimeException('caught around dispatchSync')));

        $task = new ScheduledEvent($this->app->make(CacheEventMutex::class), 'reports:send');
        foreach ([new IgnoredFailure('task ignored'), new \RuntimeException('task failed')] as $error) {
            $events->dispatch(new ScheduledTaskStarting($task));
            $events->dispatch(new ScheduledTaskFailed($task, $error));
            $handler->report($error);
        }
        $this->app->make(Client::class)->flush();

        $errors = $this->transport->records('/v1/errors', 'errors');
        self::assertSame(['job failed', 'task failed'], array_map(static fn (array $e): mixed => Wire::get($e, 'exceptions', 0, 'value'), $errors));
        self::assertSame(['job', 'job'], array_map(static fn (array $e): mixed => Wire::get($e, 'mechanism', 'type'), $errors));
        self::assertSame([false, false], array_map(static fn (array $e): mixed => Wire::get($e, 'mechanism', 'handled'), $errors));
    }

    public function testAJobThatCallsACommandThatThrowsStillEnds(): void
    {
        $events = $this->app->make(Dispatcher::class);
        $kernel = $this->app->make(ConsoleKernel::class);
        self::assertInstanceOf(\Illuminate\Foundation\Console\Kernel::class, $kernel);
        $kernel->registerCommand(new ExplodeCommand());
        $events->dispatch(new JobProcessing('redis', $this->job('A')));
        try {
            $kernel->call('explode');
            self::fail('the command did not throw');
        } catch (\RuntimeException) {
        }
        $events->dispatch(new JobProcessed('redis', $this->job('A')));

        self::assertSame(['explode', 'A'], array_column(array_values(array_filter($this->transport->spans(), static fn (array $s): bool => $s['kind'] !== Span::CLIENT)), 'name'));
    }

    public function testTheMonitorMacroExistsWithTheSchedulerIntegrationOff(): void
    {
        $this->app->make(Repository::class)->set('tasalio.integrations.scheduler', false);
        $provider = new TasalioServiceProvider($this->app);
        $provider->register();
        $provider->boot();

        self::assertTrue(ScheduledEvent::hasMacro('tasalioMonitor'));
    }

    public function testOutgoingCallsKeepTheAppsTraceparentAndBaggageAndPagesGetTheTraceMeta(): void
    {
        $client = $this->app->make(Client::class);
        $sent = [];
        Http::fake(static function (\Illuminate\Http\Client\Request $request) use (&$sent) {
            $sent[] = $request->headers();

            return Http::response();
        });
        $client->startRequest(['headers' => ['baggage' => 'tasalio.device_id=d1']]);
        Http::withHeaders(['Traceparent' => '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01', 'Baggage' => 'vendor=1'])->get('https://eu.api.internal/x');
        $meta = \Illuminate\Support\Facades\Blade::render('@tasalioMeta');
        $client->endRequest();

        self::assertSame(['00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01'], $sent[0]['Traceparent'] ?? $sent[0]['traceparent'] ?? null);
        self::assertSame(['vendor=1,tasalio.device_id=d1'], $sent[0]['Baggage'] ?? $sent[0]['baggage'] ?? null);
        self::assertMatchesRegularExpression('/^<meta name="traceparent" content="00-[0-9a-f]{32}-[0-9a-f]{16}-0[01]">\n<meta name="baggage" content="tasalio.device_id=d1">$/', $meta);
        self::assertSame('', \Illuminate\Support\Facades\Blade::render('@tasalioMeta'));
    }

    public function testALivewireUpdateIsNamedByAWellFormedComponentNameOnly(): void
    {
        $route = new RouteObject(['POST'], 'livewire/update', static fn () => null);
        $named = static fn (string $name): string => \Tasalio\Laravel\TraceRequests::route(Request::create('/livewire/update', 'POST', ['components' => [['snapshot' => json_encode(['memo' => ['name' => $name]]), 'calls' => [['method' => 'save']]]]]), $route);

        self::assertSame('livewire:admin.users-table', $named('admin.users-table'));
        self::assertSame('/livewire/update', $named(str_repeat('x', 101)));
        self::assertSame('/livewire/update', $named('a b'));
    }

    public function testABackgroundTaskFinishesTheRunItStartedFromTheScheduleFinishProcess(): void
    {
        $mutex = $this->app->make(CacheEventMutex::class);
        $define = static function () use ($mutex): ScheduledEvent {
            $task = (new ScheduledEvent($mutex, "'php' 'artisan' reports:send --all", 'Europe/Amsterdam'))->runInBackground();
            $task->tasalioMonitor(); // @phpstan-ignore method.notFound (a macro)
            $task->dailyAt('03:30');

            return $task;
        };

        $define()->callBeforeCallbacks($this->app);
        self::assertCount(1, $this->checkIns(), 'the start waits for the task to end before it is sent');
        // schedule:finish is a child of the process Laravel starts, and gets only its environment.
        $child = new Process([\PHP_BINARY, '-r', "echo getenv('TASALIO_SCHEDULE_RUN_ID');"]);
        $child->run();
        unset($_ENV['TASALIO_SCHEDULE_RUN_ID']);
        putenv('TASALIO_SCHEDULE_RUN_ID='.$child->getOutput());
        try {
            $define()->finish($this->app, 0);
        } finally {
            putenv('TASALIO_SCHEDULE_RUN_ID');
        }
        $this->app->make(Client::class)->flush();

        [$start, $finish] = $this->checkIns();
        self::assertSame(['reports-send---all', 'start', ['schedule' => '30 3 * * *', 'timezone' => 'Europe/Amsterdam']], [$start['handle'] ?? null, $start['status'] ?? null, $start['monitor'] ?? null]);
        self::assertSame(['reports-send---all', 'ok', null], [$finish['handle'] ?? null, $finish['status'] ?? null, $finish['monitor'] ?? null]);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', \is_string($start['runId'] ?? null) ? $start['runId'] : '');
        self::assertSame($start['runId'] ?? null, $finish['runId'] ?? null);
    }

    public function testAScheduledTaskChecksInItsExitCodeAndTheEndOfItsOutput(): void
    {
        $output = tempnam(sys_get_temp_dir(), 'tasalio-task');
        self::assertIsString($output);
        file_put_contents($output, str_repeat("working\n", 5000)."password=hunter2hunter2\nthe last line\n");
        $task = new ScheduledEvent($this->app->make(CacheEventMutex::class), 'reports:send');
        $task->tasalioMonitor('nightly-reports', ['grace' => 5]); // @phpstan-ignore method.notFound (a macro)
        $task->sendOutputTo($output);

        $task->callBeforeCallbacks($this->app);
        try {
            $task->finish($this->app, 3);
        } finally {
            unlink($output);
        }
        $this->app->make(Client::class)->flush();

        [$start, $finish] = $this->checkIns();
        self::assertSame(['nightly-reports', 5], [$start['handle'] ?? null, Wire::get($start, 'monitor', 'grace')]);
        self::assertSame(['fail', 3], [$finish['status'] ?? null, $finish['exitCode'] ?? null]);
        self::assertIsInt($finish['durationMs'] ?? null);
        $sent = \is_string($finish['output'] ?? null) ? $finish['output'] : '';
        self::assertStringEndsWith("password=[Filtered]\nthe last line\n", $sent);
        self::assertLessThanOrEqual(10_000, \strlen($sent));
    }

    public function testATaskThatRunsMoreOftenThanOnceAMinuteIsNotCheckedIn(): void
    {
        $task = new ScheduledEvent($this->app->make(CacheEventMutex::class), 'queue:prune');
        $task->tasalioMonitor(); // @phpstan-ignore method.notFound (a macro)
        $task->everyTenSeconds();

        $task->callBeforeCallbacks($this->app);
        $task->finish($this->app, 0);
        $this->app->make(Client::class)->flush();

        self::assertSame([], $this->checkIns());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function checkIns(): array
    {
        return array_values(array_map(static fn (array $r): array => $r['body'], array_filter($this->transport->requests, static fn (array $r): bool => $r['path'] === '/v1/check-ins')));
    }

    public function testWhatTheHandlerNeverFlashesIsRedactedByItsExactName(): void
    {
        $client = $this->app->make(Client::class);
        $client->track('door_opened', ['door_code' => '4821', 'door_code_length' => 4]);
        $client->flush();

        self::assertSame(['door_code' => '[Filtered]', 'door_code_length' => 4], $this->transport->records('/v1/batch', 'batch')[0]['payload'] ?? null);
    }

    public function testTheTestCommandSaysWhatArrivedAndFailsWhenTheClientIsOff(): void
    {
        $console = $this->app->make(ConsoleKernel::class);
        self::assertSame(0, $console->call('tasalio:test', [], $output = new BufferedOutput()));
        self::assertSame(['ok   error accepted', 'ok   event accepted', 'ok   log   accepted', 'ok   span  accepted'], Wire::lines($output->fetch()));

        $this->app->instance(Client::class, new Client(['key' => 'tsl_sk_laravel', 'enabled' => false]));
        self::assertSame(1, $console->call('tasalio:test', [], $output));
        self::assertSame('fail setup nothing was sent: Tasalio is switched off (enabled is false)', trim($output->fetch()));

        $this->app->instance(Client::class, new Client(['key' => 'tsl_sk_laravel', 'transport' => $this->transport, 'logs' => false]));
        self::assertSame(0, $console->call('tasalio:test', [], $output), 'a signal that is off does not fail the test');
        self::assertSame(['ok   error accepted', 'ok   event accepted', 'off  log   the logs option is false', 'ok   span  accepted'], Wire::lines($output->fetch()));
    }

    public function testInstallWithAKeyWritesItWithoutSayingThereIsNone(): void
    {
        $this->tearDown();
        $base = sys_get_temp_dir().'/tasalio-install-'.getmypid();
        @mkdir($base.'/bootstrap/cache', 0o777, true);
        @unlink($base.'/.env');
        $lines = [];
        $argv = $_SERVER['argv'];
        $_SERVER['argv'] = ['artisan', 'tasalio:install', '--key=tsl_sk_given'];
        try {
            $this->app = Application::configure($base)->withProviders([TasalioServiceProvider::class])->create();
            $this->app->beforeBootstrapping(RegisterProviders::class, static function (Application $app) use (&$lines): void {
                $app->make(Repository::class)->set('tasalio', ['enabled' => true, 'options' => ['logger' => static function (string $level, string $message) use (&$lines): void {
                    $lines[] = $message;
                }]]);
            });
            $console = $this->app->make(ConsoleKernel::class);
            $console->bootstrap();

            self::assertSame(0, $console->call('tasalio:install', ['--key' => 'tsl_sk_given'], new BufferedOutput()));
        } finally {
            $_SERVER['argv'] = $argv;
        }

        self::assertSame([], array_filter($lines, static fn (string $line): bool => str_contains($line, 'no key')));
        self::assertStringContainsString("TASALIO_KEY=tsl_sk_given\n", (string) file_get_contents($base.'/.env'));
    }

    public function testATickBetweenRequestsGetsAFreshScope(): void
    {
        $client = $this->app->make(Client::class);
        $client->startRequest();
        $client->setTag('leftover', 'yes');
        $this->app->make(Dispatcher::class)->dispatch('Laravel\Octane\Events\TickReceived', [new \stdClass()]);

        self::assertSame([], $client->scope()->tags());
    }

    public function testNoHookThrowsIntoTheApp(): void
    {
        $events = $this->app->make(Dispatcher::class);
        $connection = $this->createStub(Connection::class);
        $connection->method('getDriverName')->willThrowException(new \LogicException('driver'));
        $job = $this->createStub(Job::class);
        $job->method('resolveName')->willThrowException(new \LogicException('payload'));
        $job->method('attempts')->willThrowException(new \LogicException('attempts'));
        $route = $this->createStub(RouteObject::class);
        $route->method('uri')->willThrowException(new \LogicException('uri'));
        $task = $this->createStub(ScheduledEvent::class);
        $task->method('getSummaryForDisplay')->willThrowException(new \LogicException('summary'));

        $this->app->make(Client::class)->startRequest();
        foreach ([
            new QueryExecuted('select 1', [], 200.0, $connection),
            new JobProcessing('redis', $job),
            new JobExceptionOccurred('redis', $job, new \RuntimeException('job')),
            new JobProcessed('redis', $job),
            new RouteMatched($route, Request::create('/')),
            new ScheduledTaskStarting($task),
        ] as $event) {
            $events->dispatch($event);
        }
        $this->addToAssertionCount(1);
    }

    private function get(string $uri): int
    {
        $kernel = $this->app->make(Kernel::class);
        $request = Request::create($uri);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        if ($response->getStatusCode() === 500 && !str_starts_with($uri, '/checkout')) {
            $error = property_exists($response, 'exception') ? $response->exception : null;
            self::fail($error instanceof \Throwable ? $error->getMessage().' at '.$error->getFile().':'.$error->getLine() : (string) $response->getContent());
        }

        return $response->getStatusCode();
    }

    /**
     * @return array<string, mixed>
     */
    private function span(int $kind): array
    {
        foreach ($this->transport->spans() as $span) {
            if ($span['kind'] === $kind) {
                return $span;
            }
        }
        self::fail("no span of kind {$kind}");
    }

    private function job(string $name): Job
    {
        $job = $this->createStub(Job::class);
        $job->method('resolveName')->willReturn($name);
        $job->method('getQueue')->willReturn('default');
        $job->method('attempts')->willReturn(1);

        return $job;
    }
}

final class IgnoredFailure extends \RuntimeException
{
}

final class ExplodeCommand extends \Illuminate\Console\Command
{
    protected $signature = 'explode';

    public function handle(): never
    {
        throw new \RuntimeException('boom');
    }
}

final class Ping extends Notification
{
    public function __construct(public readonly bool $fail = false)
    {
    }

    /** @return list<class-string> */
    public function via(object $notifiable): array
    {
        return [PingChannel::class];
    }
}

final class PingChannel
{
    public function send(object $notifiable, Ping $notification): void
    {
        if ($notification->fail) {
            Container::getInstance()->make(Dispatcher::class)->dispatch(new NotificationFailed($notifiable, $notification, self::class));
        }
    }
}

final class SendReceipt
{
    public function handle(Client $client): void
    {
        $client->track('receipt_sent');
    }
}

final class FailingJob
{
    public function __construct(private readonly \Throwable $error)
    {
    }

    public function handle(): void
    {
        throw $this->error;
    }
}
