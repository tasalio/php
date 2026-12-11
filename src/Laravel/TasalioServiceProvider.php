<?php

declare(strict_types=1);

namespace Tasalio\Laravel;

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Application as Foundation;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Foundation\Http\Kernel as FoundationKernel;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Log\Context\Repository as Context;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\Message as MailMessage;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Compilers\BladeCompiler;
use Monolog\Logger;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;
use Tasalio\Client;
use Tasalio\Internal\Heartbeats;
use Tasalio\Internal\Privacy;
use Tasalio\Internal\Redactor;
use Tasalio\Internal\Sql;
use Tasalio\Monolog\TasalioHandler;
use Tasalio\Span;

/**
 * Discovered by Laravel on its own: errors from the exception handler, a span for each request,
 * job, command and scheduled task, queries, outgoing HTTP calls, mail and notifications as their children, the `tasalio`
 * log channel, and the user Laravel has signed in, read when something is captured.
 *
 * One client per process, built in register(). Nothing here holds the application: under Octane each
 * request runs in a copy of it, so what a hook needs from the container is looked up when it runs.
 * Every hook runs its own work in the client's guard, so a failure there never reaches the app.
 */
final class TasalioServiceProvider extends ServiceProvider
{
    /** Commands that run until stopped, whose own work is traced instead. */
    private const LONG_RUNNING = [
        'queue:work', 'queue:listen', 'queue:monitor', 'horizon', 'horizon:work', 'horizon:supervisor', 'octane:start',
        'octane:frankenphp', 'octane:roadrunner', 'octane:swoole', 'octane:status', 'schedule:work', 'schedule:run',
        'schedule:finish', 'serve', 'tinker', 'reverb:start', 'pail', 'pulse:work', 'pulse:check', 'inertia:start-ssr',
        'invoke-serialized-closure',
    ];

    private Client $client;

    /** @var list<array{span: Span, name: string}> the units running now, innermost last */
    private array $units = [];

    private bool $reporting = false;

    /** @var \WeakMap<\Throwable, true> what failed a job or a scheduled task, reported to the handler after its unit ended */
    private \WeakMap $workFailures;

    /** @var \WeakMap<object, float> when a mail message or a notification started sending */
    private \WeakMap $sending;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/tasalio.php', 'tasalio');
        $config = $this->app->make(Config::class);
        $this->client = new Client($this->options($config));
        $this->app->instance(Client::class, $this->client);
        $this->app->alias(Client::class, 'tasalio');

        if (!\is_array($config->get('logging.channels.tasalio'))) {
            $default = $config->get('logging.default');
            $level = (\is_string($default) ? $config->get("logging.channels.{$default}.level") : null) ?? $config->get('logging.channels.single.level');
            $config->set('logging.channels.tasalio', ['driver' => 'tasalio', 'level' => \is_string($level) ? $level : 'debug']);
        }
    }

    public function boot(): void
    {
        $this->workFailures = new \WeakMap();
        $this->sending = new \WeakMap();
        $this->publishes([__DIR__.'/../../config/tasalio.php' => $this->app->configPath('tasalio.php')], 'tasalio-config');
        if ($this->app->runningInConsole()) {
            $this->commands([Console\InstallCommand::class, Console\TestCommand::class]);
        }
        $client = $this->client;
        // Not static: Laravel binds a driver's closure to its log manager.
        Log::extend('tasalio', fn (Application $app, array $config): Logger => new Logger('tasalio', [new TasalioHandler($client, \is_string($config['level'] ?? null) ? $config['level'] : 'debug')]));

        $this->callAfterResolving('blade.compiler', static function (BladeCompiler $blade): void {
            $blade->directive('tasalioMeta', static fn (): string => '<?php echo app(\\'.Client::class.'::class)->traceMeta(); ?>');
        });
        $this->callAfterResolving(ExceptionHandler::class, function (ExceptionHandler $handler): void {
            if ($this->reporting || !$handler instanceof Handler) {
                return;
            }
            $this->reporting = true;
            $this->client->guard(fn () => $this->client->redactKeys(\Closure::bind(fn (): array => $this->dontFlash, $handler, Handler::class)()));
            $handler->reportable(function (\Throwable $error): void {
                $this->client->guard(function () use ($error): void {
                    $context = self::app()->make(Context::class)->all();
                    $this->client->captureException($error, ['mechanism' => isset($this->workFailures[$error]) || $this->unit()?->kind === Span::CONSUMER ? 'job' : 'framework', 'handled' => false, 'context' => $context === [] ? [] : ['laravel' => $context]]);
                });
            });
        });

        // The handler holds the names the app never flashes back; an app that tracks before it fails needs them from the start.
        $this->app->booted(fn () => $this->client->guard(fn () => $this->app->make(ExceptionHandler::class)));

        $integrations = (array) $this->app->make(Config::class)->get('tasalio.integrations', []);
        $on = static fn (string $name): bool => ($integrations[$name] ?? true) !== false;
        $events = $this->app->make(Dispatcher::class);
        $listen = function (string $event, \Closure $hook) use ($events): void {
            $events->listen($event, fn (object $e) => $this->client->guard(static fn () => $hook($e)));
        };

        $kernel = $this->app->make(HttpKernel::class);
        if ($kernel instanceof FoundationKernel) {
            $kernel->prependMiddleware(TraceRequests::class);
            // The kernel runs these last, after the terminating callbacks and defer(): what those do belongs to the request.
            $kernel->whenRequestLifecycleIsLongerThan(-\INF, fn (mixed $start, mixed $request, mixed $response) => $this->client->guard(function () use ($response): void {
                $this->client->endRequest($response instanceof Response ? $response->getStatusCode() : 200);
                $this->client->sendQueued();
            }));
        }
        if ($on('requests')) {
            $listen(RouteMatched::class, function (RouteMatched $event): void {
                $this->client->setRoute(TraceRequests::route($event->request, $event->route));
            });
        }
        // Octane ticks and tasks run between requests, in the same worker.
        foreach (['TaskReceived', 'TickReceived'] as $name) {
            $listen('Laravel\Octane\Events\\'.$name, fn () => $this->client->enterScope());
        }
        foreach (['TaskTerminated', 'TickTerminated', 'WorkerStopping'] as $name) {
            $listen('Laravel\Octane\Events\\'.$name, fn () => $this->client->sendQueued());
        }

        if ($on('queue')) {
            $this->traceJobs($listen);
        }
        if ($on('database')) {
            $listen(QueryExecuted::class, fn (QueryExecuted $query) => $this->query($query));
        }
        if ($on('http_client') && class_exists(HttpFactory::class)) {
            $this->app->make(HttpFactory::class)->globalMiddleware(fn (callable $handler): callable => $this->traceHttp($handler));
        }
        if ($on('mail')) {
            $listen(MessageSending::class, function (MessageSending $event): void {
                // The transport sends a clone of the Symfony message; Laravel's own message is in both events.
                if (($event->data['message'] ?? null) instanceof MailMessage) {
                    $this->sending[$event->data['message']] = microtime(true);
                }
            });
            $listen(MessageSent::class, function (MessageSent $event): void {
                $this->sent('mail.send', $event->data['message'] ?? null);
            });
        }
        if ($on('notifications')) {
            $listen(NotificationSending::class, function (NotificationSending $event): void {
                $this->sending[$event->notification] = microtime(true);
            });
            $listen(NotificationSent::class, function (NotificationSent $event): void {
                $this->sent('notification.send', $event->notification, $event->channel);
            });
            $listen(NotificationFailed::class, function (NotificationFailed $event): void {
                $this->sent('notification.send', $event->notification, $event->channel, 'failed');
            });
        }
        if ($on('commands')) {
            $listen(CommandStarting::class, function (CommandStarting $event): void {
                $name = (string) $event->command;
                if ($name !== '' && !\in_array($name, self::LONG_RUNNING, true) && !str_starts_with($name, 'tasalio:') && ($this->units !== [] || $this->app->runningInConsole())) {
                    $this->startUnit('command:'.$name, $name, Span::INTERNAL);
                    $this->client->setTag('command', $name);
                }
            });
            $listen(CommandFinished::class, function (CommandFinished $event): void {
                $this->endUnitNamed('command:'.$event->command, $event->exitCode !== 0 ? "exit code {$event->exitCode}" : null);
            });
        }
        $this->monitorSchedule($listen, $on('scheduler'));
        // A command that throws never sends CommandFinished: whatever is still open ends with the process.
        $this->app->terminating(function (): void {
            $this->client->guard(function (): void {
                while ($this->units !== []) {
                    $this->endUnit();
                }
            });
        });
    }

    private static function app(): Container
    {
        return Container::getInstance();
    }

    /**
     * @return array<string, mixed>
     */
    private function options(Config $config): array
    {
        $get = static fn (string $key): mixed => $config->get('tasalio.'.$key);
        $enabled = $get('enabled');
        $options = [
            'key' => $get('key'),
            'host' => $get('host'),
            // tasalio:install is what sets the key, so the client it runs beside has none to report missing and nothing to send.
            'enabled' => !($this->app instanceof Foundation && $this->app->runningConsoleCommand('tasalio:install')) && ($enabled === null || $enabled === '' ? $config->get('app.env') !== 'testing' : filter_var($enabled, \FILTER_VALIDATE_BOOL)),
            'environment' => $get('environment') ?? $config->get('app.env'),
            'heartbeats' => match (true) {
                \in_array($get('heartbeats'), [null, ''], true) => null,
                \is_string($get('heartbeats')) && strtolower(trim($get('heartbeats'))) === 'all' => 'all',
                default => filter_var($get('heartbeats'), \FILTER_VALIDATE_BOOL),
            },
            'release' => $get('release'),
            'service' => $get('service') ?? $config->get('app.name'),
            'proxy' => $get('proxy'),
            'caBundle' => $get('ca_bundle'),
            'tracesSampleRate' => is_numeric($get('traces_sample_rate')) ? (float) $get('traces_sample_rate') : 1.0,
            'tracePropagationTargets' => (array) ($get('trace_propagation_targets') ?? []),
            'projectRoot' => $this->app->basePath(),
            'captureErrors' => false,
            'userResolver' => fn (): string|int|null => $this->signedIn(),
        ];

        $extra = $get('options');

        return array_replace(array_filter($options, static fn (mixed $v): bool => $v !== null && $v !== ''), \is_array($extra) ? array_filter($extra, \is_string(...), \ARRAY_FILTER_USE_KEY) : []);
    }

    /**
     * Who the request's guard has signed in. Outside a request (a job, a command, a scheduled task, a
     * worker between jobs) the user comes only from what the work carried: a worker's guard still
     * holds whoever an earlier job signed in.
     */
    private function signedIn(): string|int|null
    {
        $app = self::app();
        if ($this->client->scope()->root()?->kind !== Span::SERVER || !$app->resolved('auth')) {
            return null;
        }
        $guard = $app->make(Auth::class)->guard();
        $id = $guard->hasUser() ? $guard->id() : null;

        return \is_string($id) || \is_int($id) ? $id : null;
    }

    private function unit(): ?Span
    {
        $last = end($this->units);

        return $last === false ? null : $last['span'];
    }

    /**
     * @param array<string, mixed> $options
     */
    private function startUnit(string $name, string $spanName, int $kind, array $options = []): void
    {
        $this->units[] = ['name' => $name, 'span' => $this->client->startUnit($spanName, ['kind' => $kind] + $options)];
    }

    private function unitAt(string $name): ?int
    {
        for ($at = \count($this->units) - 1; $at >= 0; --$at) {
            if ($this->units[$at]['name'] === $name) {
                return $at;
            }
        }

        return null;
    }

    /** Ends the innermost unit called $name, and every unit opened inside it that never ended. */
    private function endUnitNamed(string $name, ?string $error = null): void
    {
        $at = $this->unitAt($name);
        if ($at === null) {
            return;
        }
        if ($error !== null) {
            $this->units[$at]['span']->setError($error);
        }
        while (\count($this->units) > $at) {
            $this->endUnit();
        }
    }

    /** Sent once the outermost unit ends: a sync job inside a request leaves sending to the request. */
    private function endUnit(): void
    {
        if ($this->units === []) {
            return;
        }
        array_pop($this->units)['span']->end();
        if ($this->units === [] && $this->client->scope()->root()?->isEnded() !== false) {
            $this->client->sendQueued();
        }
    }

    /**
     * What a job carries rides in Laravel's Context, hidden from logs, and is read when it runs. A failed
     * job is captured when the worker reports it to the handler, after the job's unit has ended.
     *
     * @param \Closure(string, \Closure): void $listen
     */
    private function traceJobs(\Closure $listen): void
    {
        $this->app->make(Context::class)->dehydrating(function (Context $context): void {
            $this->client->guard(fn () => $context->addHidden('tasalio', $this->client->carry()));
        });
        $listen(JobProcessing::class, function (JobProcessing $event): void {
            $name = $event->job->resolveName();
            $this->startUnit('job', $name, Span::CONSUMER, ['carried' => self::app()->make(Context::class)->getHidden('tasalio'), 'attributes' => [
                'messaging.system' => 'laravel',
                'messaging.destination.name' => $event->job->getQueue(),
            ]]);
            $this->client->setTags(['job' => $name, 'job.attempts' => $event->job->attempts()]);
        });
        $listen(JobExceptionOccurred::class, function (JobExceptionOccurred $event): void {
            $this->workFailures[$event->exception] = true;
            $this->endUnitNamed('job', $event->exception->getMessage());
        });
        // A job that called fail() itself, or ran out of attempts: the worker reports nothing when it threw nothing.
        $listen(JobFailed::class, function (JobFailed $event): void {
            $this->workFailures[$event->exception] = true;
            $at = $this->unitAt('job');
            if ($at !== null) {
                $this->units[$at]['span']->setError($event->exception->getMessage());
            }
        });
        // The worker kills itself next, without running shutdown functions: the job ends and is sent now.
        $listen(JobTimedOut::class, fn () => $this->endUnitNamed('job', 'timed out'));
        $listen(JobProcessed::class, fn () => $this->endUnitNamed('job'));
        $listen(Looping::class, fn () => $this->client->sendQueued());
        $listen(WorkerStopping::class, fn () => $this->client->sendQueued());
    }

    /** Queries and calls are traced inside a request, job or command that is recorded, never a worker's polling between them. */
    private function recording(): bool
    {
        $root = $this->client->scope()->root();

        return $root !== null && $root->recording && !$root->isEnded();
    }

    private function query(QueryExecuted $query): void
    {
        if (!$this->recording()) {
            return;
        }
        $span = $this->client->openSpan(Sql::operation($query->sql), [
            'kind' => Span::CLIENT,
            'start' => microtime(true) - $query->time / 1000,
            'attributes' => Sql::attributes($query->connection->getDriverName(), $query->sql),
        ]);
        if ($query->time > 100) {
            // A slow query says where it came from.
            foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 40) as $frame) {
                $file = $frame['file'] ?? '';
                if ($file !== '' && !str_contains($file, \DIRECTORY_SEPARATOR.'vendor'.\DIRECTORY_SEPARATOR)) {
                    $span->setAttributes(['code.file.path' => $file, 'code.line.number' => $frame['line'] ?? 0]);
                    break;
                }
            }
        }
        $span->end();
    }

    /** A mail message or notification that finished sending, as a span from when it started. Never its addresses. */
    private function sent(string $name, mixed $sending, mixed $channel = null, ?string $error = null): void
    {
        if (!\is_object($sending) || !isset($this->sending[$sending])) {
            return;
        }
        $start = $this->sending[$sending];
        unset($this->sending[$sending]);
        if (!$this->recording()) {
            return;
        }
        $span = $this->client->openSpan($name, ['kind' => Span::CLIENT, 'start' => $start, 'attributes' => \is_string($channel) ? ['notification.channel' => $channel, 'notification.name' => $sending::class] : []]);
        if ($error !== null) {
            $span->setError($error);
        }
        $span->end();
    }

    /** The trace headers go out on every call; a span is made only when the request is recorded. */
    private function traceHttp(callable $handler): callable
    {
        return function (RequestInterface $request, array $options) use ($handler): mixed {
            $client = $this->client;
            $span = $client->guard(function () use ($client, &$request): ?Span {
                $uri = $request->getUri();
                $span = $this->recording() ? $client->openSpan($request->getMethod(), ['kind' => Span::CLIENT, 'attributes' => [
                    'http.request.method' => $request->getMethod(),
                    'url.full' => Privacy::url((string) $uri),
                    'server.address' => $uri->getHost(),
                ]]) : null;
                foreach ($client->outgoingHeaders((string) $uri, $span, $request->getHeaders()) as $name => $value) {
                    $request = $request->withHeader($name, $value);
                }

                return $span;
            });

            $promise = $handler($request, $options);
            if ($span === null) {
                return $promise;
            }
            if (!$promise instanceof PromiseInterface) {
                $span->end();

                return $promise;
            }

            return $promise->then(static function (mixed $response) use ($span, $client): mixed {
                $client->guard(static function () use ($span, $response): void {
                    if ($response instanceof ResponseInterface) {
                        $span->setAttribute('http.response.status_code', $response->getStatusCode());
                        if ($response->getStatusCode() >= 500) {
                            $span->setError('HTTP '.$response->getStatusCode());
                        }
                    }
                    $span->end();
                });

                return $response;
            }, static function (mixed $reason) use ($span): mixed {
                $span->setError($reason instanceof \Throwable ? $reason->getMessage() : 'request failed');
                $span->end();

                return Create::rejectionFor($reason);
            });
        };
    }

    /**
     * Scheduled tasks are units of their own, and `->tasalioMonitor()` on a task checks each run in to
     * the heartbeat of that handle, which the start creates or updates from the task's own schedule.
     * Without a handle it is the task's name. `$monitor` adds to what is sent: `name`, `grace`.
     * With `heartbeats` set to `all`, every task checks in as if it had `->tasalioMonitor()`, from
     * every schedule command, so a background task's `schedule:finish` sends its end too.
     *
     * @param \Closure(string, \Closure): void $listen
     */
    private function monitorSchedule(\Closure $listen, bool $units): void
    {
        $client = $this->client;
        /** @var \WeakMap<ScheduledEvent, true> $monitored */
        $monitored = new \WeakMap();
        ScheduledEvent::macro('tasalioMonitor', function (?string $handle = null, array $monitor = []) use ($client, $monitored): ScheduledEvent {
            /** @var ScheduledEvent $this */
            $event = $this;
            $monitored[$event] = true;
            $run = '';
            $began = 0;
            // Read when the task runs: what follows `->tasalioMonitor()` in the chain still counts.
            $handle = static function () use ($client, $event, $handle): ?string {
                $name = $event->description ?: (string) preg_replace('/^.*?\bartisan\W+/', '', (string) $event->command);

                return $client->handleFor($handle ?? $name, $event->isRepeatable());
            };

            return $this
                ->before(static function () use ($client, $handle, $monitor, $event, &$run, &$began): void {
                    if (($id = $handle()) === null) {
                        return;
                    }
                    $run = bin2hex(random_bytes(16));
                    $began = hrtime(true);
                    if ($event->runInBackground) {
                        // A background task finishes in `schedule:finish`, a child process that inherits $_ENV.
                        $_ENV['TASALIO_SCHEDULE_RUN_ID'] = $run;
                    }
                    $zone = $event->timezone instanceof \DateTimeZone ? $event->timezone->getName() : $event->timezone;
                    $config = array_filter(['schedule' => $event->expression, 'timezone' => $zone]);
                    foreach ($monitor as $name => $value) {
                        $config[(string) $name] = $value;
                    }
                    $client->checkIn($id, 'start', ['runId' => $run, 'monitor' => $config]);
                    $client->sendCheckIns();
                })
                ->after(static function () use ($client, $handle, $event, &$run, &$began): void {
                    if (($id = $handle()) === null) {
                        return;
                    }
                    $code = $event->exitCode ?? 0;
                    $output = $code !== 0 && $event->output !== $event->getDefaultOutput() && is_file($event->output)
                        ? file_get_contents($event->output, false, null, max(0, (int) filesize($event->output) - Heartbeats::MAX_OUTPUT_BYTES - Redactor::SLACK_BYTES))
                        : '';
                    $client->checkIn($id, $code, [
                        'runId' => $run !== '' ? $run : (string) getenv('TASALIO_SCHEDULE_RUN_ID'),
                        'output' => $output === false ? '' : $output,
                    ] + ($began > 0 ? ['durationMs' => (hrtime(true) - $began) / 1e6] : []));
                });
        });
        $listen(ScheduledTaskFailed::class, function (ScheduledTaskFailed $event): void {
            $this->workFailures[$event->exception] = true;
        });
        if (!$units) {
            return;
        }
        $listen(CommandStarting::class, function (CommandStarting $event) use ($monitored): void {
            if (!$this->client->options()->everyScheduledJob || !str_starts_with((string) $event->command, 'schedule:')) {
                return;
            }
            foreach ($this->app->make(Schedule::class)->events() as $task) {
                if (!isset($monitored[$task])) {
                    $task->tasalioMonitor(); // @phpstan-ignore method.notFound (the macro above)
                }
            }
        });
        $listen(ScheduledTaskStarting::class, function (ScheduledTaskStarting $event): void {
            $this->startUnit('task', $event->task->description ?: $event->task->getSummaryForDisplay(), Span::INTERNAL);
        });
        $listen(ScheduledTaskFinished::class, function (ScheduledTaskFinished $event): void {
            $this->endUnitNamed('task', ($event->task->exitCode ?? 0) !== 0 ? 'exit code '.$event->task->exitCode : null);
        });
        $listen(ScheduledTaskFailed::class, function (ScheduledTaskFailed $event): void {
            $this->endUnitNamed('task', $event->exception->getMessage());
        });
    }
}
