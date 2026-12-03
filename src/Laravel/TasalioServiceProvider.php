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
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Log\Context\Repository as Context;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Monolog\Logger;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tasalio\Client;
use Tasalio\Internal\Sql;
use Tasalio\Monolog\TasalioHandler;
use Tasalio\Span;

/**
 * Discovered by Laravel on its own: errors from the exception handler, a span for each request,
 * job, command and scheduled task, queries and outgoing HTTP calls as their children, the `tasalio`
 * log channel, and the user Laravel has signed in, read when something is captured.
 */
final class TasalioServiceProvider extends ServiceProvider
{
    /** Commands that run until stopped, whose own work is traced instead. */
    private const LONG_RUNNING = ['queue:work', 'queue:listen', 'horizon', 'horizon:work', 'octane:start', 'octane:frankenphp', 'octane:roadrunner', 'octane:swoole', 'schedule:work', 'schedule:run', 'serve', 'tinker', 'reverb:start', 'pail', 'pulse:work', 'pulse:check'];

    private ?Span $unit = null;
    private ?string $command = null;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/tasalio.php', 'tasalio');
        $this->app->singleton(Client::class, fn (Application $app): Client => new Client($this->options($app)));
        $this->app->alias(Client::class, 'tasalio');

        $config = $this->app->make(Config::class);
        if (!\is_array($config->get('logging.channels.tasalio'))) {
            $config->set('logging.channels.tasalio', ['driver' => 'tasalio', 'level' => env('LOG_LEVEL', 'debug')]);
        }
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/../../config/tasalio.php' => $this->app->configPath('tasalio.php')], 'tasalio-config');
        if ($this->app->runningInConsole()) {
            $this->commands([Console\InstallCommand::class, Console\TestCommand::class]);
        }
        Log::extend('tasalio', fn (Application $app, array $config): Logger => new Logger('tasalio', [new TasalioHandler($app->make(Client::class), \is_string($config['level'] ?? null) ? $config['level'] : 'debug')]));

        $this->callAfterResolving(ExceptionHandler::class, function (ExceptionHandler $handler): void {
            if ($handler instanceof Handler) {
                $handler->reportable(function (\Throwable $error): void {
                    $context = $this->app->make(Context::class)->all();
                    $this->client()->captureException($error, ['mechanism' => $this->unit?->kind === Span::CONSUMER ? 'job' : 'framework', 'handled' => false, 'context' => $context === [] ? [] : ['laravel' => $context]]);
                });
            }
        });

        $integrations = (array) $this->app->make(Config::class)->get('tasalio.integrations', []);
        $on = static fn (string $name): bool => ($integrations[$name] ?? true) !== false;
        $events = $this->app->make(Dispatcher::class);

        if ($on('requests')) {
            $kernel = $this->app->make(HttpKernel::class);
            if (method_exists($kernel, 'prependMiddleware')) {
                $kernel->prependMiddleware(TraceRequests::class);
            }
            $events->listen(RouteMatched::class, function (RouteMatched $event): void {
                $this->client()->setRoute(TraceRequests::route($event->request, $event->route));
            });
        }
        if ($on('queue')) {
            $this->propagateToJobs($events);
        }
        if ($on('database')) {
            $events->listen(QueryExecuted::class, function (QueryExecuted $query): void {
                $this->query($query);
            });
        }
        if ($on('http_client') && class_exists(HttpFactory::class)) {
            $this->app->make(HttpFactory::class)->globalMiddleware(fn (callable $handler): callable => $this->traceHttp($handler));
        }
        if ($on('commands')) {
            $events->listen(CommandStarting::class, function (CommandStarting $event): void {
                $name = $event->command;
                if ($this->unit === null && $this->app->runningInConsole() && !\in_array($name, self::LONG_RUNNING, true) && !str_starts_with($name, 'tasalio:')) {
                    $this->command = $name;
                    $this->unit = $this->client()->startUnit($name, ['kind' => Span::INTERNAL]);
                    $this->client()->setTag('command', $name);
                }
            });
            $events->listen(CommandFinished::class, function (CommandFinished $event): void {
                if ($event->command !== $this->command) {
                    return;
                }
                if ($event->exitCode !== 0) {
                    $this->unit?->setError("exit code {$event->exitCode}");
                }
                $this->command = null;
                $this->endUnit();
            });
        }
        if ($on('scheduler')) {
            $this->monitorSchedule($events);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function options(Application $app): array
    {
        $config = $app->make(Config::class);
        $get = static fn (string $key): mixed => $config->get('tasalio.'.$key);
        $enabled = $get('enabled');
        $options = [
            'key' => $get('key'),
            'host' => $get('host'),
            'enabled' => $enabled === null || $enabled === '' ? $config->get('app.env') !== 'testing' : filter_var($enabled, \FILTER_VALIDATE_BOOL),
            'environment' => $get('environment') ?? $config->get('app.env'),
            'release' => $get('release'),
            'service' => $get('service') ?? $config->get('app.name'),
            'tracesSampleRate' => is_numeric($get('traces_sample_rate')) ? (float) $get('traces_sample_rate') : 1.0,
            'tracePropagationTargets' => (array) ($get('trace_propagation_targets') ?? []),
            'projectRoot' => $app->basePath(),
            'captureErrors' => false,
            'userResolver' => static function () use ($app): string|int|null {
                if (!$app->resolved('auth')) {
                    return null;
                }
                $guard = $app->make(Auth::class)->guard();
                $id = $guard->hasUser() ? $guard->id() : null;

                return \is_string($id) || \is_int($id) ? $id : null;
            },
        ];

        $extra = $get('options');

        return array_replace(array_filter($options, static fn (mixed $v): bool => $v !== null), \is_array($extra) ? array_filter($extra, \is_string(...), \ARRAY_FILTER_USE_KEY) : []);
    }

    private function client(): Client
    {
        return $this->app->make(Client::class);
    }

    private function endUnit(): void
    {
        $this->unit?->end();
        $this->unit = null;
        $this->client()->flush();
    }

    /** What a job carries rides in Laravel's Context, hidden from logs, and is read when it runs. */
    private function propagateToJobs(Dispatcher $events): void
    {
        $this->app->make(Context::class)->dehydrating(function (Context $context): void {
            $context->addHidden('tasalio', $this->client()->carry());
        });
        $events->listen(JobProcessing::class, function (JobProcessing $event): void {
            $carried = $this->app->make(Context::class)->getHidden('tasalio');
            $this->unit = $this->client()->startUnit($event->job->resolveName(), ['kind' => Span::CONSUMER, 'carried' => $carried, 'attributes' => [
                'messaging.system' => 'laravel',
                'messaging.destination.name' => $event->job->getQueue(),
            ]]);
            $this->client()->setTags(['job' => $event->job->resolveName(), 'job.attempts' => $event->job->attempts()]);
        });
        $events->listen(JobExceptionOccurred::class, function (JobExceptionOccurred $event): void {
            // Before the unit ends: the worker reports it to the exception handler only afterwards.
            $this->client()->captureException($event->exception, ['mechanism' => 'job', 'handled' => false]);
            $this->unit?->setError($event->exception->getMessage());
            $this->endUnit();
        });
        $events->listen(JobProcessed::class, function (): void {
            $this->endUnit();
        });
    }

    /** Queries and calls are traced inside a request, job or command, never a worker's polling between them. */
    private function inUnit(): bool
    {
        return $this->client()->scope()->root()?->isEnded() === false;
    }

    private function query(QueryExecuted $query): void
    {
        if (!$this->inUnit()) {
            return;
        }
        $span = $this->client()->openSpan(Sql::operation($query->sql), [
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

    private function traceHttp(callable $handler): callable
    {
        return function (RequestInterface $request, array $options) use ($handler): mixed {
            if (!$this->inUnit()) {
                return $handler($request, $options);
            }
            $uri = $request->getUri();
            $span = $this->client()->openSpan($request->getMethod(), ['kind' => Span::CLIENT, 'attributes' => [
                'http.request.method' => $request->getMethod(),
                'url.full' => (string) $uri->withQuery('')->withFragment('')->withUserInfo(''),
                'server.address' => $uri->getHost(),
            ]]);
            foreach ($this->client()->outgoingHeaders((string) $uri, $span) as $name => $value) {
                $request = $request->withHeader($name, $value);
            }

            $promise = $handler($request, $options);
            if (!$promise instanceof PromiseInterface) {
                $span->end();

                return $promise;
            }

            return $promise->then(static function (ResponseInterface $response) use ($span): ResponseInterface {
                $span->setAttribute('http.response.status_code', $response->getStatusCode());
                if ($response->getStatusCode() >= 500) {
                    $span->setError('HTTP '.$response->getStatusCode());
                }
                $span->end();

                return $response;
            }, static function (mixed $reason) use ($span): mixed {
                $span->setError($reason instanceof \Throwable ? $reason->getMessage() : 'request failed');
                $span->end();

                return Create::rejectionFor($reason);
            });
        };
    }

    /**
     * Scheduled tasks are units of their own, and `->tasalioMonitor($token)` on a task reports each
     * run to that heartbeat monitor.
     */
    private function monitorSchedule(Dispatcher $events): void
    {
        $client = fn (): Client => $this->client();
        ScheduledEvent::macro('tasalioMonitor', function (string $token) use ($client): ScheduledEvent {
            /** @var ScheduledEvent $this */
            $run = '';

            return $this
                ->before(static function () use ($client, $token, &$run): void {
                    $run = bin2hex(random_bytes(16));
                    $client()->checkIn($token, 'start', ['runId' => $run]);
                })
                ->onSuccess(static function () use ($client, $token, &$run): void {
                    $client()->checkIn($token, 'ok', ['runId' => $run]);
                })
                ->onFailure(static function () use ($client, $token, &$run): void {
                    $client()->checkIn($token, 'fail', ['runId' => $run]);
                });
        });
        $events->listen(ScheduledTaskStarting::class, function (ScheduledTaskStarting $event): void {
            $this->unit = $this->client()->startUnit($event->task->description ?: $event->task->getSummaryForDisplay(), ['kind' => Span::INTERNAL]);
        });
        $events->listen(ScheduledTaskFinished::class, function (ScheduledTaskFinished $event): void {
            if (($event->task->exitCode ?? 0) !== 0) {
                $this->unit?->setError('exit code '.$event->task->exitCode);
            }
            $this->endUnit();
        });
        $events->listen(ScheduledTaskFailed::class, function (ScheduledTaskFailed $event): void {
            $this->client()->captureException($event->exception, ['mechanism' => 'job', 'handled' => false]);
            $this->unit?->setError($event->exception->getMessage());
            $this->endUnit();
        });
    }
}
