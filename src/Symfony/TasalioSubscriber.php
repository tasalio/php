<?php

declare(strict_types=1);

namespace Tasalio\Symfony;

use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Exception\ExceptionInterface as ConsoleException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Mailer\Event\FailedMessageEvent;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\Event\SentMessageEvent;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Scheduler\Event\FailureEvent;
use Symfony\Component\Scheduler\Event\PostRunEvent;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;
use Symfony\Component\Scheduler\Trigger\AbstractDecoratedTrigger;
use Symfony\Contracts\Service\ResetInterface;
use Tasalio\Client;
use Tasalio\Internal\ExceptionBuilder;
use Tasalio\Span;

/**
 * The units of work of a Symfony app: requests, console commands and Messenger messages, each in a
 * fresh scope with its span, and Scheduler runs reported to their heartbeat monitors.
 *
 * Every listener runs its work in the client's guard. `kernel.reset` (a worker between requests or
 * messages) ends what is still open and sends it.
 *
 * @internal
 */
final class TasalioSubscriber implements EventSubscriberInterface, ResetInterface
{
    /** Commands that run until stopped, whose own work is traced instead. */
    private const LONG_RUNNING = ['messenger:consume', 'cache:clear', 'cache:warmup'];

    /** @var list<array{name: string, span: Span}> the units running now, innermost last */
    private array $units = [];

    /** @var array<string, array{string, int|float}> heartbeat handle => the run id of its current run and when it began */
    private array $runs = [];

    /** @var \WeakMap<object, float> when each message being mailed started */
    private \WeakMap $mailing;

    /**
     * @param list<string>               $ignorePaths path prefixes that are not traced
     * @param array<string, string|null> $heartbeats  scheduler message class or `service::method` => heartbeat handle, or null for its name
     */
    public function __construct(private readonly Client $client, private readonly array $ignorePaths = [], private readonly array $heartbeats = [])
    {
        $this->mailing = new \WeakMap();
    }

    public static function getSubscribedEvents(): array
    {
        $events = [
            KernelEvents::REQUEST => ['request', 512],
            KernelEvents::CONTROLLER => ['controller', 0],
            // Before the error listener logs it; captured after the security and app listeners had their say.
            KernelEvents::EXCEPTION => [['seen', 64], ['exception', -64]],
            KernelEvents::TERMINATE => ['terminate', -1024],
        ];
        if (class_exists(ConsoleEvents::class)) {
            $events += [
                ConsoleEvents::COMMAND => ['command', 1024],
                // Before the console's error listener logs it.
                ConsoleEvents::ERROR => ['consoleError', 0],
                ConsoleEvents::TERMINATE => ['commandEnd', -1024],
            ];
        }
        if (class_exists(WorkerMessageReceivedEvent::class)) {
            $events += [
                SendMessageToTransportsEvent::class => ['stamp', 0],
                WorkerMessageReceivedEvent::class => ['received', 64],
                WorkerMessageHandledEvent::class => ['handled', -1024],
                // Messenger's own listener logs the failure at priority 100; the report comes before that line.
                WorkerMessageFailedEvent::class => [['failure', 128], ['failed', 0]],
            ];
        }
        if (class_exists(SentMessageEvent::class)) {
            $events += [
                // Last, so the message is the one a listener may have put in its place.
                MessageEvent::class => ['mailing', -1024],
                SentMessageEvent::class => ['mailed', 0],
                FailedMessageEvent::class => ['mailed', 0],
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
            $route = $request->attributes->get('_route');
            if (!\is_string($route)) {
                return;
            }
            $path = $request->getPathInfo();
            $segments = explode('/', $path);
            $params = $request->attributes->get('_route_params');
            foreach (\is_array($params) ? $params : [] as $name => $value) {
                if (!\is_string($name) || str_starts_with($name, '_') || !\is_scalar($value) || (string) $value === '') {
                    continue;
                }
                $value = (string) $value;
                $at = array_keys(array_filter($segments, static fn (string $s): bool => $s === $value || $s === rawurlencode($value)));
                // Two segments alike, or a value that is not a whole segment (`.+`, `{id}.{_format}`): the route's name says it.
                if (\count($at) > 1 || ($at === [] && str_contains($path, $value))) {
                    $this->client->setRoute($route);

                    return;
                }
                foreach ($at as $i) {
                    $segments[$i] = '{'.$name.'}';
                }
            }
            $this->client->setRoute(implode('/', $segments));
        });
    }

    public function seen(ExceptionEvent $event): void
    {
        $this->client->guard(fn () => $this->client->markSeen($event->getThrowable()));
    }

    public function exception(ExceptionEvent $event): void
    {
        $this->client->guard(function () use ($event): void {
            $error = $event->getThrowable();
            if ($event->hasResponse() || ($error instanceof HttpExceptionInterface && $error->getStatusCode() < 500)) {
                return;
            }
            $this->capture($error, 'framework');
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
            $this->units[] = ['name' => 'command:'.$name, 'span' => $this->client->startUnit($name, ['kind' => Span::INTERNAL])];
            $this->client->setTag('command', $name);
        });
    }

    public function consoleError(ConsoleErrorEvent $event): void
    {
        $this->client->guard(function () use ($event): void {
            $error = $event->getError();
            $this->client->markSeen($error);
            // A mistyped command or a missing argument: the person at the terminal sees it.
            if (!$error instanceof ConsoleException) {
                $this->capture($error, 'framework');
            }
        });
    }

    public function commandEnd(ConsoleTerminateEvent $event): void
    {
        $this->client->guard(function () use ($event): void {
            $this->endUnitNamed('command:'.$event->getCommand()?->getName(), $event->getExitCode() !== 0 ? 'exit code '.$event->getExitCode() : null);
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
            $this->units[] = ['name' => 'message', 'span' => $this->client->startUnit($envelope->getMessage()::class, [
                'kind' => Span::CONSUMER,
                'carried' => $envelope->last(TasalioStamp::class)?->carried,
                'attributes' => ['messaging.system' => 'symfony_messenger', 'messaging.destination.name' => $event->getReceiverName()],
            ])];
            $this->client->setTags(['job' => $envelope->getMessage()::class, 'job.attempts' => 1 + (int) $envelope->last(RedeliveryStamp::class)?->getRetryCount()]);
        });
    }

    public function handled(): void
    {
        $this->client->guard(fn () => $this->endUnitNamed('message'));
    }

    public function failure(WorkerMessageFailedEvent $event): void
    {
        $this->client->guard(fn () => $this->capture($event->getThrowable(), 'job'));
    }

    public function failed(WorkerMessageFailedEvent $event): void
    {
        $this->client->guard(fn () => $this->endUnitNamed('message', $event->getThrowable()->getMessage()));
    }

    /** Messenger's HandlerFailedException, from a worker or a synchronous bus, is the handlers' failures. */
    private function capture(\Throwable $error, string $mechanism): void
    {
        foreach (interface_exists(WrappedExceptionsInterface::class) && $error instanceof WrappedExceptionsInterface ? $error->getWrappedExceptions(null, true) : [$error] as $each) {
            $this->client->captureException($each, ['mechanism' => $mechanism, 'handled' => false]);
        }
    }

    public function scheduled(PreRunEvent $event): void
    {
        $this->client->guard(function () use ($event): void {
            $context = $event->getMessageContext();
            $trigger = $context->trigger;
            $spec = (string) ($trigger instanceof AbstractDecoratedTrigger ? $trigger->inner() : $trigger);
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

    /**
     * The handle the app gave the message's class, or `service::method` for an `#[AsCronTask]`, else
     * that name; null when it is not checked in, which with `heartbeats: all` none is.
     */
    private function handle(object $message, bool $subMinute = false): ?string
    {
        if ($message instanceof RedispatchMessage) {
            $message = $message->envelope instanceof Envelope ? $message->envelope->getMessage() : $message->envelope;
        }
        $key = $message instanceof ServiceCallMessage ? $message->getServiceId().'::'.$message->getMethod() : $message::class;
        if (!\array_key_exists($key, $this->heartbeats) && !$this->client->options()->everyScheduledJob) {
            return null;
        }

        return $this->client->handleFor(($this->heartbeats[$key] ?? null) ?: ($message instanceof ServiceCallMessage ? $key : substr((string) strrchr('\\'.$key, '\\'), 1)), $subMinute);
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

    public function mailing(MessageEvent $event): void
    {
        // A queued message comes through here again when a worker sends it.
        if (!$event->isQueued()) {
            $this->client->guard(fn () => $this->mailing[$event->getMessage()] = microtime(true));
        }
    }

    /** A span from when the message started sending, never its addresses. */
    public function mailed(SentMessageEvent|FailedMessageEvent $event): void
    {
        $this->client->guard(function () use ($event): void {
            $message = $event instanceof SentMessageEvent ? $event->getMessage()->getOriginalMessage() : $event->getMessage();
            $start = $this->mailing[$message] ?? null;
            unset($this->mailing[$message]);
            $root = $this->client->scope()->root();
            if ($start === null || $root === null || !$root->recording || $root->isEnded()) {
                return;
            }
            $span = $this->client->openSpan('mail.send', ['kind' => Span::CLIENT, 'start' => $start]);
            if ($event instanceof FailedMessageEvent) {
                // The transport's message often quotes a recipient.
                $span->setError(ExceptionBuilder::type($event->getError()));
            }
            $span->end();
        });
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

    /** Ends the innermost unit called $name, and every unit opened inside it that never ended. */
    private function endUnitNamed(string $name, ?string $error = null): void
    {
        for ($at = \count($this->units) - 1; $at >= 0 && $this->units[$at]['name'] !== $name; --$at) {
        }
        if ($at < 0) {
            return;
        }
        if ($error !== null) {
            $this->units[$at]['span']->setError($error);
        }
        while (\count($this->units) > $at) {
            $this->endUnit();
        }
    }

    /** Sent once the outermost unit ends. */
    private function endUnit(): void
    {
        if ($this->units === []) {
            return;
        }
        array_pop($this->units)['span']->end();
        if ($this->units === []) {
            $this->client->sendQueued();
        }
    }
}
