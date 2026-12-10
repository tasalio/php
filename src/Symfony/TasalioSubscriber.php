<?php

declare(strict_types=1);

namespace Tasalio\Symfony;

use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Scheduler\Event\FailureEvent;
use Symfony\Component\Scheduler\Event\PostRunEvent;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Contracts\Service\ResetInterface;
use Tasalio\Client;
use Tasalio\Span;

/**
 * The units of work of a Symfony app: requests, console commands and Messenger messages, each in a
 * fresh scope with its span, and Scheduler runs reported to their heartbeat monitors.
 *
 * Every listener runs its work in the client's guard. `kernel.reset` (a worker between requests or
 * messages) ends what is still open and sends it.
 *
 * @internal wired up by the bundle or the service provider
 */
final class TasalioSubscriber implements EventSubscriberInterface, ResetInterface
{
    /** Commands that run until stopped, whose own work is traced instead. */
    private const LONG_RUNNING = ['messenger:consume', 'server:run', 'server:start', 'cache:clear', 'cache:warmup'];

    /** @var list<Span> the units running now, innermost last */
    private array $units = [];

    /** @var array<string, array{string, int|float}> heartbeat handle => the run id of its current run and when it began */
    private array $runs = [];

    /**
     * @param list<string>               $ignorePaths path prefixes that are not traced
     * @param array<string, string|null> $heartbeats  scheduler message class => heartbeat handle, or null for the class name
     */
    public function __construct(private readonly Client $client, private readonly array $ignorePaths = [], private readonly array $heartbeats = [])
    {
    }

    public static function getSubscribedEvents(): array
    {
        $events = [
            KernelEvents::REQUEST => ['request', 512],
            KernelEvents::CONTROLLER => ['controller', 0],
            KernelEvents::EXCEPTION => ['exception', 64],
            KernelEvents::TERMINATE => ['terminate', -1024],
        ];
        if (class_exists(ConsoleEvents::class)) {
            $events += [
                ConsoleEvents::COMMAND => ['command', 1024],
                ConsoleEvents::ERROR => ['consoleError', 0],
                ConsoleEvents::TERMINATE => ['commandEnd', -1024],
            ];
        }
        if (class_exists(WorkerMessageReceivedEvent::class)) {
            $events += [
                SendMessageToTransportsEvent::class => ['stamp', 0],
                WorkerMessageReceivedEvent::class => ['received', 0],
                WorkerMessageHandledEvent::class => ['handled', -1024],
                // Messenger's own listener logs the failure at priority 100; the report comes before that line.
                WorkerMessageFailedEvent::class => [['failure', 128], ['failed', 0]],
            ];
        }
        if (class_exists(PreRunEvent::class)) {
            $events += [
                PreRunEvent::class => ['scheduled', 0],
                PostRunEvent::class => ['scheduledDone', 0],
                FailureEvent::class => ['scheduledFailed', 0],
            ];
        }

        return $events;
    }

    public function request(RequestEvent $event): void
    {
        $this->client->guard(function () use ($event): void {
            if (!$event->isMainRequest()) {
                return;
            }
            $request = $event->getRequest();
            foreach ($this->ignorePaths as $prefix) {
                if (str_starts_with($request->getPathInfo(), $prefix)) {
                    $this->client->enterScope();

                    return;
                }
            }
            $this->client->startRequest([
                'method' => $request->getMethod(),
                'path' => $request->getPathInfo(),
                'headers' => $request->headers->all(),
                'host' => $request->getHost(),
            ]);
        });
    }

    /** The route template, rebuilt from the path and the matched parameters: the router is not asked again. */
    public function controller(ControllerEvent $event): void
    {
        $this->client->guard(function () use ($event): void {
            if (!$event->isMainRequest()) {
                return;
            }
            $request = $event->getRequest();
            if (!\is_string($request->attributes->get('_route'))) {
                return;
            }
            $segments = explode('/', $request->getPathInfo());
            $params = $request->attributes->get('_route_params');
            foreach (\is_array($params) ? $params : [] as $name => $value) {
                if (\is_string($name) && !str_starts_with($name, '_') && \is_scalar($value) && (string) $value !== '') {
                    $segments = array_map(static fn (string $s): string => $s === rawurlencode((string) $value) || $s === (string) $value ? '{'.$name.'}' : $s, $segments);
                }
            }
            $this->client->setRoute(implode('/', $segments));
        });
    }

    public function exception(ExceptionEvent $event): void
    {
        $this->client->guard(function () use ($event): void {
            $error = $event->getThrowable();
            if ($error instanceof HttpExceptionInterface && $error->getStatusCode() < 500) {
                return;
            }
            $this->client->captureException($error, ['mechanism' => 'framework', 'handled' => false]);
        });
    }

    public function terminate(TerminateEvent $event): void
    {
        $this->client->guard(function () use ($event): void {
            $this->client->endRequest($event->getResponse()->getStatusCode());
            $this->client->sendQueued();
        });
    }

    public function command(ConsoleCommandEvent $event): void
    {
        $this->client->guard(function () use ($event): void {
            $name = $event->getCommand()?->getName();
            if ($name === null || \in_array($name, self::LONG_RUNNING, true) || str_starts_with($name, 'tasalio:')) {
                return;
            }
            $this->units[] = $this->client->startUnit($name, ['kind' => Span::INTERNAL]);
            $this->client->setTag('command', $name);
        });
    }

    public function consoleError(ConsoleErrorEvent $event): void
    {
        $this->client->guard(function () use ($event): void {
            $this->client->captureException($event->getError(), ['mechanism' => 'framework', 'handled' => false]);
        });
    }

    public function commandEnd(ConsoleTerminateEvent $event): void
    {
        $this->client->guard(function () use ($event): void {
            if ($event->getExitCode() !== 0) {
                $this->unit()?->setError('exit code '.$event->getExitCode());
            }
            $this->endUnit();
        });
    }

    public function stamp(SendMessageToTransportsEvent $event): void
    {
        $this->client->guard(function () use ($event): void {
            $envelope = $event->getEnvelope();
            if ($envelope->last(TasalioStamp::class) === null) {
                $event->setEnvelope($envelope->with(new TasalioStamp($this->client->carry())));
            }
        });
    }

    public function received(WorkerMessageReceivedEvent $event): void
    {
        $this->client->guard(function () use ($event): void {
            $envelope = $event->getEnvelope();
            $this->units[] = $this->client->startUnit($envelope->getMessage()::class, [
                'kind' => Span::CONSUMER,
                'carried' => $envelope->last(TasalioStamp::class)?->carried,
                'attributes' => ['messaging.system' => 'symfony_messenger', 'messaging.destination.name' => $event->getReceiverName()],
            ]);
            $this->client->setTags(['job' => $envelope->getMessage()::class, 'job.attempts' => 1 + (int) $envelope->last(RedeliveryStamp::class)?->getRetryCount()]);
        });
    }

    public function handled(): void
    {
        $this->client->guard(function (): void {
            $this->endUnit();
        });
    }

    public function failure(WorkerMessageFailedEvent $event): void
    {
        $this->client->guard(function () use ($event): void {
            $error = $event->getThrowable();
            $errors = $error instanceof WrappedExceptionsInterface ? $error->getWrappedExceptions(null, true) : [$error];
            foreach ($errors as $wrapped) {
                $this->client->captureException($wrapped, ['mechanism' => 'job', 'handled' => false]);
            }
        });
    }

    public function failed(WorkerMessageFailedEvent $event): void
    {
        $this->client->guard(function () use ($event): void {
            $this->unit()?->setError($event->getThrowable()->getMessage());
            $this->endUnit();
        });
    }

    public function scheduled(PreRunEvent $event): void
    {
        $this->client->guard(function () use ($event): void {
            $context = $event->getMessageContext();
            $spec = (string) $context->trigger;
            $every = $context->nextTriggerAt === null ? null : $context->nextTriggerAt->getTimestamp() - $context->triggeredAt->getTimestamp();
            $cron = preg_match('/^\S+(\s+\S+){4}$/', $spec) === 1;
            if (($handle = $this->handle($event->getMessage(), !$cron && $every !== null && $every < 60)) === null) {
                return;
            }
            $zone = $context->triggeredAt->getTimezone()->getName();
            $this->runs[$handle] = [bin2hex(random_bytes(16)), hrtime(true)];
            $this->client->checkIn($handle, 'start', ['runId' => $this->runs[$handle][0], 'monitor' => match (true) {
                $cron => ['schedule' => $spec] + ($zone === 'UTC' || str_contains($zone, '/') ? ['timezone' => $zone] : []),
                $every !== null => ['interval_seconds' => $every],
                default => [],
            }]);
            $this->client->sendCheckIns();
        });
    }

    public function scheduledDone(PostRunEvent $event): void
    {
        $this->client->guard(fn () => $this->finish($event->getMessage(), 'ok'));
    }

    public function scheduledFailed(FailureEvent $event): void
    {
        $this->client->guard(fn () => $this->finish($event->getMessage(), 'fail', $event->getError()::class.': '.$event->getError()->getMessage()));
    }

    /** The handle the app gave the message's class, or its class name; null when it is not checked in, which with `heartbeats: all` none is. */
    private function handle(object $message, bool $subMinute = false): ?string
    {
        if (!\array_key_exists($message::class, $this->heartbeats) && !$this->client->options()->everyScheduledJob) {
            return null;
        }

        return $this->client->handleFor(($this->heartbeats[$message::class] ?? null) ?: substr((string) strrchr('\\'.$message::class, '\\'), 1), $subMinute);
    }

    /**
     * @param 'ok'|'fail' $status
     */
    private function finish(object $message, string $status, string $output = ''): void
    {
        $handle = $this->handle($message);
        if ($handle === null || !isset($this->runs[$handle])) {
            return;
        }
        [$run, $began] = $this->runs[$handle];
        unset($this->runs[$handle]);
        $this->client->checkIn($handle, $status, ['runId' => $run, 'durationMs' => (hrtime(true) - $began) / 1e6, 'output' => $output]);
    }

    public function reset(): void
    {
        $this->client->guard(function (): void {
            while ($this->units !== []) {
                $this->endUnit();
            }
            $this->runs = [];
            $this->client->sendQueued();
        });
    }

    private function unit(): ?Span
    {
        return $this->units === [] ? null : $this->units[\count($this->units) - 1];
    }

    /** Sent once the outermost unit ends. */
    private function endUnit(): void
    {
        array_pop($this->units)?->end();
        if ($this->units === []) {
            $this->client->sendQueued();
        }
    }
}
