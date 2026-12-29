<?php

declare(strict_types=1);

namespace Tasalio;

use Tasalio\Internal\Breadcrumbs;
use Tasalio\Internal\Bytes;
use Tasalio\Internal\Clock;
use Tasalio\Internal\Dedupe;
use Tasalio\Internal\Dispatcher;
use Tasalio\Internal\ExceptionBuilder;
use Tasalio\Internal\Handlers;
use Tasalio\Internal\Heartbeats;
use Tasalio\Internal\Hooks;
use Tasalio\Internal\Ids;
use Tasalio\Internal\InboundFilter;
use Tasalio\Internal\Input;
use Tasalio\Internal\KeyedValve;
use Tasalio\Internal\Limits;
use Tasalio\Internal\Logger;
use Tasalio\Internal\LogRecord;
use Tasalio\Internal\Normalizer;
use Tasalio\Internal\Options;
use Tasalio\Internal\Privacy;
use Tasalio\Internal\Propagation;
use Tasalio\Internal\Redactor;
use Tasalio\Internal\Sampling;
use Tasalio\Internal\ScopeStore;
use Tasalio\Internal\SharedHold;
use Tasalio\Internal\Shutdown;
use Tasalio\Internal\Trace;
use Tasalio\Internal\TraceContext;
use Tasalio\Internal\Traits;
use Tasalio\Internal\Valve;
use Tasalio\Transport\Response;

/**
 * Errors, events, logs, traces and heartbeats, for one project.
 *
 *     $tasalio = new Tasalio\Client(['key' => getenv('TASALIO_KEY')]);
 *     $tasalio->track('order_created', ['total' => 42]);
 *     $tasalio->captureException($e);
 *
 * Everything one request or job sets lives in its scope, which belongs to this client alone; what
 * is configured for the whole service lives here. Nothing is kept in a static, so two clients never
 * see each other's scopes.
 *
 * Sending is synchronous and bounded, and never inside a web request: records are queued and sent
 * when the request has ended (the framework's terminate step, or at shutdown after
 * `fastcgi_finish_request()`), when you call `flush()`, and in CLI scripts and workers when the queue
 * reaches `flushAt` or `flushIntervalMs` has passed.
 *
 * Nothing here throws into your code, raises a PHP warning in it, or holds it up for longer than it
 * asked, whatever it is handed. The types are in the PHPDoc and the signatures accept anything,
 * because a caller with `declare(strict_types=1)` would otherwise get a TypeError for `identify(42)`
 * before a line of this class ran. The one thing that passes through is what your own callback
 * throws inside `withScope()`, `startSpan()` or `withHeartbeat()`.
 *
 * @phpstan-import-type WireException from ExceptionBuilder
 */
final class Client
{
    private const PENDING_ERRORS = 200;

    private readonly Options $o;
    private readonly Logger $logger;
    private readonly Scope $root;
    private readonly ScopeStore $scopes;
    private Dispatcher $dispatcher;
    private readonly Dedupe $dedupe;
    private readonly Valve $eventValve;
    private readonly ?Valve $logValve;
    /** One valve per error shape (section 7.4): a storm of one error never mutes another. */
    private readonly KeyedValve $errorValve;
    private readonly Redactor $redactor;
    private readonly Normalizer $normalizer;
    private readonly ExceptionBuilder $exceptions;
    private readonly LogRecord $logRecords;
    /** @var \WeakMap<\Throwable, true> one failure seen by two handlers is reported once */
    private \WeakMap $reported;

    /** @var array<string, string> withHeartbeat() runs not yet ended: run id => handle */
    private array $openRuns = [];

    /** @var \WeakMap<\Throwable, true> failures a framework adapter decides on itself: logging one never captures it */
    private \WeakMap $seen;
    /** @var array<string, mixed> */
    private readonly array $context;
    private readonly string $resource;
    private bool $closed = false;
    private ?bool $closeResult = null;
    private bool $handlersInstalled = false;
    private bool $shutdownFlushed = false;
    private bool $logging = false;
    private bool $inHook = false;

    /** @var array<string, true> scheduled tasks already said to run too often to check in */
    private array $skipped = [];
    private float $lastFlush;
    private int $pid;
    private Heartbeats $pings;
    /** @var array<string, Heartbeat> */
    private array $beats = [];
    /** The next scope entered belongs to a unit started inside a running one. */
    private bool $nesting = false;
    private bool $unsampled = false;
    /** @var array<string, string> the user each device was last linked to by userOf() */
    private array $linked = [];

    /**
     * Never throws. With no key (and `enabled` not false) the client logs one error and is inert.
     *
     * @param array<string, mixed>|string $options the options, or just the key
     */
    public function __construct(mixed $options = [])
    {
        $given = \is_string($options) ? ['key' => $options] : Input::map($options);
        try {
            $logger = new Logger($given['logger'] ?? null, ($given['debug'] ?? false) === true || \in_array(strtolower((string) getenv('TASALIO_DEBUG')), ['1', 'true'], true));
        } catch (\Throwable) {
            $logger = new Logger();
        }
        if ($given === null) {
            $logger->warn('the options must be an array or a key; '.Input::describe($options).' was ignored');
        }
        try {
            $o = Options::resolve($given ?? [], $logger);
        } catch (\Throwable $error) {
            // Whatever went wrong, it is not the application's problem: it gets a client that does nothing.
            $logger->error('the client could not be set up, so nothing will be sent', ['error' => $error->getMessage()]);
            $o = Options::inert('the client could not be set up');
        }
        $this->logger = $logger;
        $this->o = $o;
        $this->reported = new \WeakMap();
        $this->seen = new \WeakMap();

        $this->redactor = $redactor = new Redactor($this->o->redactedKeys, $this->o->redactValues);
        $this->normalizer = new Normalizer($redactor);
        $this->exceptions = new ExceptionBuilder($this->o->projectRoot, false, $this->o->contextLines);
        $this->logRecords = new LogRecord($redactor, Limits::MAX_DEPTH);
        $this->context = $this->baseContext();
        $this->resource = LogRecord::resource($this->o);

        // The configured identity is the root's and nobody else's: fresh scopes and reset() never bring it back.
        $this->root = new Scope($this->o->maxBreadcrumbs, $this->o->initialScope['tags'], $this->o->initialScope['context'], $this->logger, $this->normalizer);
        $this->root->setUserId($this->o->initialScope['userId']);
        $this->root->setDeviceId($this->o->initialScope['deviceId']);
        $this->root->setSessionId($this->o->initialScope['sessionId']);
        $this->scopes = new ScopeStore($this->root);

        $this->dedupe = new Dedupe();
        $this->eventValve = new Valve($this->o->maxEventsPerMinute);
        $this->errorValve = new KeyedValve($this->o->maxErrorsPerMinute);
        $rate = $this->o->maxLogsPerSecond;
        $this->logValve = $rate > 0 ? new Valve($rate * 60, burst: $rate * 10) : null;
        $this->dispatcher = $this->newDispatcher();
        $this->pings = new Heartbeats($this->o, $this->logger);
        $this->lastFlush = $this->o->clock->now();
        $this->pid = (int) getmypid();

        if ($this->o->inert === null && $this->o->autoFlush) {
            $this->guarded(fn () => Shutdown::register($this, static function (object $client): void {
                if ($client instanceof self) {
                    $client->flushAtShutdown();
                }
            }, $this->o->handleSignals));
        }
        if ($this->o->inert === null && $this->o->captureErrors) {
            $this->registerHandlers();
        }
    }

    // Events ----------------------------------------------------------------------------------------

    /**
     * @param string                                                                                                                                 $name       never `$`-prefixed: those are the SDKs' own
     * @param array<string, mixed>                                                                                                                   $properties
     * @param array{userId?: string|int|null, deviceId?: string|null, sessionId?: string|null, timestamp?: string|int|float|\DateTimeInterface|null} $options    per-call identity, which never changes the scope
     */
    public function track(mixed $name, mixed $properties = [], mixed $options = []): void
    {
        $this->guarded(function () use ($name, $properties, $options): void {
            if (!$this->ready('track')) {
                return;
            }
            $name = Bytes::truncate(trim(Input::text($name) ?? ''), 255);
            if ($name === '') {
                $this->logger->warn('track() needs an event name; nothing was sent');

                return;
            }
            if (str_starts_with($name, '$')) {
                $this->drop('invalid', 'event');
                $this->logger->warn("\"{$name}\" was not sent: names starting with \$ are reserved for the SDKs");

                return;
            }
            $properties = $this->arrayArgument('track', 'properties', $properties);
            $options = $this->arrayArgument('track', 'options', $options);
            if (!$this->o->events) {
                $this->logger->debug("events is off; \"{$name}\" was not sent");

                return;
            }

            $scope = $this->scopes->current();
            $overrides = [
                'userId' => self::override($options, 'userId'),
                'deviceId' => self::override($options, 'deviceId'),
                'sessionId' => self::override($options, 'sessionId'),
            ];
            $invalid = array_keys(array_filter($overrides, static fn (string|false|null $v): bool => $v === false));
            if ($invalid !== []) {
                // Falling back to the scope's actor would attribute this event to someone the caller did not name.
                $this->drop('invalid', 'event');
                $this->logger->warn("\"{$name}\" was not sent: ".implode(' and ', $invalid).' is not a usable id, and it will not be sent as someone else');

                return;
            }
            $userId = \is_string($overrides['userId']) ? $overrides['userId'] : $this->userOf($scope);
            $deviceId = \is_string($overrides['deviceId']) ? $overrides['deviceId'] : $scope->deviceId();
            $sessionId = \is_string($overrides['sessionId']) ? $overrides['sessionId'] : $scope->sessionId();

            if (!$this->eventValve->take()) {
                $this->drop('ratelimit', 'event');
                $this->logger->warn("more than {$this->o->maxEventsPerMinute} events in a minute; dropping until the valve refills");

                return;
            }
            if (!$this->unsampled && !Sampling::sampled($userId ?? $deviceId ?? '', $this->o->eventSampleRate)) {
                $this->drop('sample_rate', 'event');

                return;
            }
            $timestamp = $this->timestampFor($options['timestamp'] ?? null, $name);
            if ($timestamp === null) {
                return;
            }

            // A hook sees the record before it is redacted, and what it returns is redacted after it.
            $raw = $this->o->beforeTrack !== [] && !$this->inHook;
            $context = $this->normalizer->normalize($scope->route() === null ? $this->context : $this->context + ['$route' => $scope->route()], null, $raw);
            $payload = $this->normalizer->normalize(array_replace($scope->properties(), $properties), $this->propertyWarning($name), $raw);
            $event = [
                'name' => $name,
                'event_id' => $this->eventId($options) ?? Ids::uuidv7(),
                'timestamp' => $timestamp,
                'payload' => $this->capProperties($name, $payload, $context),
                'context' => $context,
            ];
            $trace = $this->traceIds($scope);
            $event += array_filter(['user_id' => $userId, 'device_id' => $deviceId, 'session_id' => $sessionId, 'trace_id' => $trace['trace_id'], 'span_id' => $trace['span_id']], static fn (?string $v): bool => $v !== null);

            $hooked = $this->hooked($this->o->beforeTrack, $event);
            if ($hooked['value'] === null) {
                $this->drop('before_send', 'event');
                if ($hooked['threw'] !== null) {
                    $this->logger->warn('beforeTrack threw; the event was dropped', ['error' => $hooked['threw']->getMessage()]);
                }

                return;
            }
            $final = $raw ? $this->renormalizeEvent($name, $hooked['value']) : $hooked['value'];
            if (!$this->dispatcher->push($this->dispatcher->events, 'event', $final)) {
                $this->drop('before_send', 'event');
                $this->logger->warn("\"{$name}\" was dropped: beforeTrack returned something that cannot be sent (a resource, NAN or INF, or not an array)");

                return;
            }
            $this->afterCapture();
        });
    }

    /**
     * Set the user on the current scope, and send their traits and the device they were seen on.
     *
     * @param string|int                                          $userId  an integer id is sent as its string
     * @param array<string, string|int|float|bool>                $set     last write wins
     * @param array<string, string|int|float|bool>                $setOnce first write wins
     * @param array{unset?: list<string>, deviceId?: string|null} $options `deviceId` links that device for this call only
     */
    public function identify(mixed $userId, mixed $set = [], mixed $setOnce = [], mixed $options = []): void
    {
        $this->guarded(function () use ($userId, $set, $setOnce, $options): void {
            if (!$this->ready('identify')) {
                return;
            }
            $id = Ids::validUserId($userId);
            if ($id === null) {
                $this->scopes->current()->setUserId(null);
                $this->drop('invalid', 'identify');
                $this->logger->warn('identify('.Input::describe($userId).') was ignored: not a usable user id');

                return;
            }
            $set = $this->arrayArgument('identify', 'set', $set);
            $setOnce = $this->arrayArgument('identify', 'setOnce', $setOnce);
            $options = $this->arrayArgument('identify', 'options', $options);
            $device = self::override($options, 'deviceId');
            if ($device === false) {
                $this->drop('invalid', 'identify');
                $this->logger->warn("identify(\"{$id}\") was ignored: its deviceId is not a usable id");

                return;
            }
            $parsed = Traits::parse(['$set' => $set, '$set_once' => $setOnce, '$unset' => $options['unset'] ?? null]);
            $parsed['set'] = $this->normalizer->redact($parsed['set']);
            $parsed['setOnce'] = $this->normalizer->redact($parsed['setOnce']);
            foreach ($parsed['drops'] as $drop) {
                $this->logger->warn("trait \"{$drop['key']}\" was dropped ({$drop['code']})");
            }

            $scope = $this->scopes->current();
            $scope->setUserId($id);
            $deviceId = $device ?? $scope->deviceId();

            if ($deviceId === null && $parsed['set'] === [] && $parsed['setOnce'] === [] && $parsed['unset'] === []) {
                // The server needs a device to link or a trait to store; a bare user id is a no-op there.
                $this->logger->debug("identify(\"{$id}\"): no device to link and no traits; the user is set on the scope only");

                return;
            }
            $entry = ['user_id' => $id];
            if ($deviceId !== null) {
                $entry['device_id'] = $deviceId;
            }
            foreach (['$set' => $parsed['set'], '$set_once' => $parsed['setOnce'], '$unset' => $parsed['unset']] as $op => $values) {
                if ($values !== []) {
                    $entry[$op] = $values;
                }
            }
            $this->dispatcher->push($this->dispatcher->events, 'identify', $entry);
            $this->afterCapture();
        });
    }

    /**
     * Traits of the scope's user.
     *
     * @param array<string, string|int|float|bool> $set
     * @param array<string, string|int|float|bool> $setOnce
     */
    public function setTraits(mixed $set = [], mixed $setOnce = []): void
    {
        $this->withUser('setTraits', fn (string $id) => $this->identify($id, $set, $setOnce));
    }

    /**
     * @param list<string> $keys
     */
    public function unsetTraits(mixed $keys): void
    {
        $this->withUser('unsetTraits', fn (string $id) => $this->identify($id, [], [], ['unset' => $keys]));
    }

    /**
     * The user of the current scope: an id, `['id' => …, …traits]`, or null. Null clears the user
     * and nothing else: the device stays, and events from a device the server has linked still
     * resolve to that user. Start a fresh scope per request, or call reset(), to forget an actor.
     *
     * @param string|int|array<string, mixed>|null $user
     */
    public function setUser(mixed $user): void
    {
        $this->guarded(function () use ($user): void {
            if ($user === null) {
                $this->scopes->current()->setUserId(null);

                return;
            }
            $map = Input::map($user);
            $id = Input::text($map === null ? $user : ($map['id'] ?? null));
            if ($id === null) {
                $this->scopes->current()->setUserId(null);
                $this->logger->warn('setUser() needs an id, ["id" => …] or null');

                return;
            }
            unset($map['id']);
            $this->identify($id, array_filter($map ?? [], static fn (mixed $v): bool => \is_scalar($v)));
        });
    }

    /**
     * Forget everything on the current scope (identity, tags, context, request, breadcrumbs and
     * registered properties) and apply the configured tags and context again. A configured identity is
     * never restored, and nothing queued is flushed or dropped.
     */
    public function reset(): void
    {
        $this->guarded(fn () => $this->scopes->current()->reset($this->o->initialScope['tags'], $this->o->initialScope['context']));
    }

    /**
     * Properties sent on this scope's events, and on nothing else.
     *
     * @param array<string, mixed> $properties
     */
    public function register(mixed $properties): void
    {
        $this->guarded(fn () => $this->scopes->current()->register($properties));
    }

    /**
     * @param string $key
     */
    public function unregister(mixed $key): void
    {
        $this->guarded(fn () => $this->scopes->current()->unregister($key));
    }

    // Errors ----------------------------------------------------------------------------------------

    /**
     * @param \Throwable                                                                                                                                                                                                                                            $error
     * @param array{level?: string, tags?: array<string, string>, context?: array<string, mixed>, fingerprint?: list<string>, handled?: bool, userId?: string|int|null, mechanism?: string, eventId?: string, timestamp?: string|int|float|\DateTimeInterface|null} $hint
     *
     * @return string the event id, or '' when nothing was captured
     */
    public function captureException(mixed $error, mixed $hint = []): string
    {
        return $this->guarded(function () use ($error, $hint): string {
            if (!$this->ready('captureException')) {
                return '';
            }
            if (!$error instanceof \Throwable) {
                $this->logger->warn('captureException() needs a Throwable; '.Input::describe($error).' was ignored. captureMessage() takes text');

                return '';
            }
            if (isset($this->reported[$error])) {
                // The same failure, seen by a second handler. It is one occurrence.
                return '';
            }
            $hint = $this->arrayArgument('captureException', 'hint', $hint);
            if ($this->o->shouldCapture !== null && ($this->o->shouldCapture)($error) === false) {
                $this->drop('event_processor', 'error');

                return '';
            }
            try {
                $own = \is_callable([$error, 'context']) ? $error->context() : null;
            } catch (\Throwable) {
                $own = null;
            }
            if (\is_array($own) && $own !== []) {
                $hint['context'] = array_replace($own, \is_array($hint['context'] ?? null) ? $hint['context'] : []);
            }
            $mechanism = \is_string($hint['mechanism'] ?? null) && \in_array($hint['mechanism'], Limits::MECHANISMS, true) ? $hint['mechanism'] : 'manual';
            $exceptions = $this->exceptions->fromThrowable($error);
            $this->reported[$error] = true;

            return $this->emit($exceptions, false, $mechanism, ($hint['handled'] ?? true) !== false, $hint, \is_string($hint['level'] ?? null) ? $hint['level'] : 'error');
        }, '');
    }

    /**
     * A failure a framework adapter captures itself, or decides not to: a log line about it is only a log line.
     *
     * @internal
     */
    public function markSeen(\Throwable $error): void
    {
        $this->seen[$error] = true;
    }

    /**
     * @param string                                                                                                                                                    $message
     * @param string|array<string, mixed>                                                                                                                               $level   a level, or the hint
     * @param array{level?: string, tags?: array<string, string>, context?: array<string, mixed>, fingerprint?: list<string>, handled?: bool, userId?: string|int|null} $hint
     *
     * @return string the event id, or '' when nothing was captured
     */
    public function captureMessage(mixed $message, mixed $level = null, mixed $hint = []): string
    {
        return $this->guarded(function () use ($message, $level, $hint): string {
            if (!$this->ready('captureMessage')) {
                return '';
            }
            $text = Input::text($message);
            if ($text === null) {
                $this->logger->warn('captureMessage() needs text; '.Input::describe($message).' was ignored');

                return '';
            }
            $hint = $this->arrayArgument('captureMessage', 'hint', $hint);
            if (\is_array($level)) {
                $hint = array_replace($level, $hint);
            } elseif (\is_string($level)) {
                $hint['level'] = $level;
            }
            $frames = [];
            if ($this->o->attachStacktrace) {
                // The frames of the call site; this method and the guard around it are the SDK's own.
                $backtrace = debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS);
                foreach ($backtrace as $i => $call) {
                    if ($call['function'] === 'captureMessage' && ($call['class'] ?? null) === self::class) {
                        $frames = $this->exceptions->frames(\array_slice($backtrace, $i + 1), $call['file'] ?? '', $call['line'] ?? 0);
                        break;
                    }
                }
            }

            // Synthetic: the stack, if any, is where the message was written, not where anything failed.
            return $this->emit(ExceptionBuilder::fromMessage($text, $frames), true, 'manual', ($hint['handled'] ?? true) !== false, $hint, \is_string($hint['level'] ?? null) ? $hint['level'] : 'info');
        }, '');
    }

    /**
     * A step on the way to an error, kept on the current scope and sent with its next error.
     *
     * @param array{message?: string, category?: string, level?: string, data?: array<string, mixed>, timestamp?: string} $crumb
     */
    public function addBreadcrumb(mixed $crumb): void
    {
        $this->guarded(function () use ($crumb): void {
            if ($this->closed || $this->o->inert !== null) {
                return;
            }
            $shaped = Breadcrumbs::shape($crumb, $this->normalizer);
            if ($shaped === null) {
                $this->logger->warn('addBreadcrumb() needs an array with a message or data; nothing was added');

                return;
            }
            $hooked = $this->hooked($this->o->beforeBreadcrumb, $shaped);
            if ($hooked['value'] !== null) {
                $this->scopes->current()->addBreadcrumb($hooked['value']);
            }
        });
    }

    /**
     * @param string                $key
     * @param string|int|float|bool $value
     */
    public function setTag(mixed $key, mixed $value): void
    {
        $this->guarded(fn () => $this->scopes->current()->setTag($key, $value));
    }

    /**
     * @param array<string, string|int|float|bool> $tags
     */
    public function setTags(mixed $tags): void
    {
        $this->guarded(fn () => $this->scopes->current()->setTags($tags));
    }

    /**
     * Error context for this scope: sent with errors, never with events.
     *
     * @param string|array<string, mixed>|null $name    a block's name, or a map to merge in
     * @param array<string, mixed>|null        $context
     */
    public function setContext(mixed $name, mixed $context = null): void
    {
        $this->guarded(fn () => $this->scopes->current()->setContext($name, $context));
    }

    // Logs ------------------------------------------------------------------------------------------

    /** `logger()->info('message', ['key' => 'value'])`, and every other level. */
    public function logger(): Log
    {
        return new Log($this);
    }

    /**
     * One log line, with the scope's user, device and session and the unit of work's trace. An
     * error-level line with a Throwable under `exception` is also captured as an error, once.
     *
     * @param string                                                            $level      trace, debug, info, warn, error, fatal, or a PSR-3 level
     * @param string|\Stringable                                                $message    `{placeholders}` are filled from the attributes
     * @param array<string, mixed>                                              $attributes
     * @param array{channel?: string|null, timestamp?: \DateTimeInterface|null} $options
     */
    public function log(mixed $level, mixed $message, mixed $attributes = [], mixed $options = []): void
    {
        // What the SDK causes to be logged (its own lines, its transport, a value being read) is not
        // the application's, and recording it could go on forever.
        if ($this->logging || $this->logger->isEmitting() || $this->dispatcher->isSending()) {
            return;
        }
        $this->logging = true;
        try {
            $this->guarded(fn () => $this->record($level, $message, $attributes, $options));
        } finally {
            $this->logging = false;
        }
    }

    // Traces ----------------------------------------------------------------------------------------

    /**
     * Run $work inside a span, a child of the active one. Returns what $work returns; what it throws
     * marks the span as failed and goes on through.
     *
     * @template T
     *
     * @param string               $name
     * @param callable(Span): T    $work
     * @param array<string, mixed> $options as for openSpan()
     *
     * @return T|null
     */
    public function startSpan(mixed $name, mixed $work, mixed $options = []): mixed
    {
        if (!\is_callable($work)) {
            $this->logger->warn('startSpan() needs a callable; '.Input::describe($work).' was not run');

            return null;
        }
        $span = $this->openSpan($name, $options);
        $scope = $this->scopes->current();
        $previous = $scope->spanId();
        $scope->setSpanId($span->spanId);
        try {
            return $work($span);
        } catch (\Throwable $error) {
            $span->setError(ExceptionBuilder::message($error));
            throw $error;
        } finally {
            $scope->setSpanId($previous);
            $span->end();
        }
    }

    /**
     * A span you end yourself, a child of the active one, which does not become active: a query, an
     * outgoing request.
     *
     * @param string               $name
     * @param array<string, mixed> $options `kind` (a Span constant), `attributes`, and `start` in unix seconds
     */
    public function openSpan(mixed $name, mixed $options = []): Span
    {
        return $this->guarded(function () use ($name, $options): Span {
            $options = Input::map($options) ?? [];
            $scope = $this->scopes->current();
            $trace = $scope->trace();
            // Decided once, at the root, unless the caller decided already.
            $trace->sampled ??= $this->unsampled || Sampling::sampled($trace->id, $this->o->tracesSampleRate);
            $recording = $trace->sampled && $this->o->traces && $this->o->secretKey && $this->o->inert === null && !$this->closed;
            if ($recording && ++$trace->spans > Trace::MAX_SPANS) {
                $recording = false;
                $this->drop('queue_overflow', 'span');
                if ($trace->spans === Trace::MAX_SPANS + 1) {
                    $this->logger->warn('a trace keeps at most '.Trace::MAX_SPANS.' spans; the rest are dropped and counted');
                }
            }
            $kind = \is_int($options['kind'] ?? null) && $options['kind'] >= 1 && $options['kind'] <= 5 ? $options['kind'] : Span::INTERNAL;
            $start = \is_float($options['start'] ?? null) || \is_int($options['start'] ?? null) ? (float) $options['start'] : microtime(true);
            $span = new Span($trace->id, Ids::spanId(), $scope->spanId() ?? $trace->remoteParent, Bytes::truncate(Input::text($name) ?? 'span', LogRecord::MAX_NAME_BYTES + Redactor::SLACK_BYTES), $kind, $trace->sampled, $recording, $start, $this->spanEnded(...));

            foreach (Input::map($options['attributes'] ?? null) ?? [] as $key => $value) {
                if (\is_scalar($value)) {
                    $span->setAttribute($key, $value);
                }
            }

            return $span;
        }) ?? Span::none();
    }

    /**
     * The headers to set on an outgoing request to $url, when the URL is one of
     * `tracePropagationTargets`: `traceparent` unless the request has one, and `baggage` with the
     * device and session added once to the members the request already has.
     *
     * @param string    $url
     * @param Span|null $span    the client span of that request, when there is one
     * @param mixed     $headers the headers the request already has, in any shape `scopeFromRequest()` takes
     *
     * @return array<string, string>
     */
    public function outgoingHeaders(mixed $url, ?Span $span = null, mixed $headers = []): array
    {
        return $this->guarded(function () use ($url, $span, $headers): array {
            if (!Propagation::isTarget(Input::text($url) ?? '', $this->o->tracePropagationTargets)) {
                return [];
            }
            $scope = $this->scopes->current();
            $given = Propagation::headers($headers);
            $out = isset($given['traceparent']) ? [] : ['traceparent' => $span?->traceparent() ?? $this->traceparent($scope)];
            $baggage = $this->baggage($scope, $given['baggage'] ?? '');
            if ($baggage !== null) {
                $out['baggage'] = $baggage;
            }

            return $out;
        }, []);
    }

    /**
     * `<meta name="traceparent">` and `<meta name="baggage">` for a page rendered in this unit of
     * work, so the browser SDK continues its trace and adopts its device and session. Empty outside one.
     */
    public function traceMeta(): string
    {
        return $this->guarded(function (): string {
            $scope = $this->scopes->current();
            $root = $scope->root();
            if ($root === null || $root->isEnded()) {
                return '';
            }
            $meta = array_filter(['traceparent' => $this->traceparent($scope), 'baggage' => $this->baggage($scope, '')], static fn (?string $v): bool => $v !== null);

            return implode("\n", array_map(static fn (string $name, string $content): string => '<meta name="'.$name.'" content="'.htmlspecialchars($content, \ENT_QUOTES | \ENT_SUBSTITUTE | \ENT_HTML5).'">', array_keys($meta), $meta));
        }, '');
    }

    // Units of work ---------------------------------------------------------------------------------

    /**
     * Start a fresh scope for an incoming request: its `traceparent` continues the trace, and its
     * `baggage`, or the `tsl_did` and `tsl_ses` cookies, name the visitor's device and session. Accepts
     * `$_SERVER`, `getallheaders()`, a PSR-7 request or its `getHeaders()`, or `['headers' => …]`.
     * Ids are validated, and are correlation, never authentication.
     *
     * @param array<array-key, mixed>|object|null $request
     */
    public function scopeFromRequest(mixed $request = null): Scope
    {
        return $this->guarded(function () use ($request): Scope {
            $map = Input::map($request);
            $headers = Propagation::headers(\is_array($map['headers'] ?? null) ? $map['headers'] : ($request ?? $_SERVER));
            $scope = $this->enterScope();
            $parent = Propagation::traceparent($headers['traceparent'] ?? null);
            if ($parent !== null) {
                $scope->setTrace(new Trace($parent['trace'], $parent['sampled'], $parent['span']));
            }
            $baggage = Propagation::baggage($headers['baggage'] ?? null);
            $cookies = Propagation::cookies($headers['cookie'] ?? null);
            $scope->setDeviceId(self::firstId($baggage['tasalio.device_id'] ?? null, $cookies['tsl_did'] ?? null));
            $scope->setSessionId(self::firstId($baggage['tasalio.session_id'] ?? null, isset($cookies['tsl_ses']) ? explode('.', $cookies['tsl_ses'], 2)[0] : null));

            return $scope;
        }, $this->root);
    }

    /**
     * What framework adapters call when a request starts: a fresh scope from the request, the
     * request block for errors, and the request's `SERVER` span. End it with endRequest().
     *
     * @param array<string, mixed> $request `method`, `path`, `route`, `headers`, `host`
     */
    public function startRequest(mixed $request = []): Span
    {
        $map = Input::map($request) ?? [];
        $scope = $this->scopeFromRequest(['headers' => \is_array($map['headers'] ?? null) ? $map['headers'] : []]);

        return $this->guarded(function () use ($map, $scope): Span {
            $method = strtoupper(Input::text($map['method'] ?? null) ?? 'GET');
            $path = Input::text($map['path'] ?? null) ?? '/';
            $headers = Propagation::headers($map['headers'] ?? []);
            $scope->setRequest(['method' => $method, 'url' => $path, 'headers' => $headers]);
            // An uptime check every minute would be 1,440 traces a day. Its errors are still captured.
            if (Privacy::isBot($headers['user-agent'] ?? '')) {
                $scope->trace()->sampled = false;
            }
            $span = $this->openSpan($method, ['kind' => Span::SERVER, 'attributes' => array_filter([
                'http.request.method' => $method,
                'url.path' => Privacy::path($path),
                'server.address' => Input::text($map['host'] ?? null),
            ], static fn (?string $v): bool => $v !== null && $v !== '')]);
            $scope->setRoot($span);
            $route = Input::text($map['route'] ?? null);
            if ($route !== null) {
                $this->setRoute($route);
            }

            return $span;
        }) ?? Span::none();
    }

    /**
     * The request's route template, `/users/{id}`, once the framework has matched it: it names the
     * request span and goes on errors and events as `$route`.
     *
     * @param string $route
     */
    public function setRoute(mixed $route): void
    {
        $this->guarded(function () use ($route): void {
            $route = Input::text($route);
            if ($route === null || $route === '') {
                return;
            }
            $scope = $this->scopes->current();
            $scope->setRoute($route);
            $span = $scope->root();
            if ($span !== null && $span->kind === Span::SERVER) {
                $method = $span->attributes()['http.request.method'] ?? '';
                $span->setName(trim((\is_string($method) ? $method : '').' '.$route))->setAttributes(['http.route' => $route, 'url.path' => $route]);
            }
        });
    }

    /**
     * The request is done: its status, and the end of its span. A 5xx is an error; a 4xx is not.
     * A request that matched no route and answered 404 is not traced.
     *
     * @param int $status
     */
    public function endRequest(mixed $status = 200): void
    {
        $this->guarded(function () use ($status): void {
            $scope = $this->scopes->current();
            $span = $scope->root();
            if ($span === null || $span->kind !== Span::SERVER || $span->isEnded()) {
                return;
            }
            $status = \is_int($status) ? $status : (int) (Input::text($status) ?? 0);
            $span->setAttribute('http.response.status_code', $status);
            if ($status >= 500) {
                $span->setError('HTTP '.$status);
            }
            if ($status === 404 && $scope->route() === null) {
                return;
            }
            $span->end();
        });
    }

    /**
     * What a queued job carries so its worker continues this trace and identity: put it in the
     * job's own metadata and pass it to startUnit() there.
     *
     * @return array<string, string>
     */
    public function carry(): array
    {
        return $this->guarded(function (): array {
            $scope = $this->scopes->current();

            return array_filter([
                'traceparent' => $this->traceparent($scope),
                'user_id' => $this->userOf($scope),
                'device_id' => $scope->deviceId(),
                'session_id' => $scope->sessionId(),
            ], static fn (?string $v): bool => $v !== null);
        }, []);
    }

    /**
     * A job, a command, a scheduled task: a fresh scope (continuing what carry() gave the job, if
     * anything) and its span, which you end. `kind` is CONSUMER for a job, INTERNAL otherwise.
     * Started inside a running unit (a sync job in a request), it nests: once its span ends, the
     * outer unit's scope is current again.
     *
     * @param string               $name
     * @param array<string, mixed> $options `kind`, `attributes`, and `carried`: what carry() gave the job
     */
    public function startUnit(mixed $name, mixed $options = []): Span
    {
        $options = Input::map($options) ?? [];
        $carried = Input::map($options['carried'] ?? null) ?? [];
        $text = static fn (string $key): ?string => Input::text($carried[$key] ?? null);
        $this->nesting = $this->scope()->root()?->isEnded() === false;
        $scope = $this->scopeFromRequest(['headers' => ['traceparent' => $text('traceparent') ?? '']]);
        $this->nesting = false;

        return $this->guarded(function () use ($name, $options, $text, $scope): Span {
            $scope->setUserId($text('user_id'));
            $scope->setDeviceId($text('device_id'));
            $scope->setSessionId($text('session_id'));
            $span = $this->openSpan($name, ['kind' => $options['kind'] ?? Span::CONSUMER, 'attributes' => $options['attributes'] ?? []]);
            $scope->setRoot($span);

            return $span;
        }) ?? Span::none();
    }

    // Heartbeats ------------------------------------------------------------------------------------

    /**
     * One check-in for a heartbeat. Queued, never sent in-line: it goes with the next flush, so the
     * job it reports on never waits for it.
     *
     * @param string                                                                                                                $handle  the heartbeat's handle, or a 32-hex ping token
     * @param 'start'|'ok'|'fail'|int                                                                                               $status  an exit code is `ok` for 0, else `fail`
     * @param array{runId?: string, durationMs?: int|float, output?: string, eventId?: string|null, monitor?: array<string, mixed>} $options `monitor` creates or updates the heartbeat: `name`, `schedule` or `interval_seconds`, `timezone`, `grace`
     */
    public function checkIn(mixed $handle, mixed $status = 'ok', mixed $options = []): void
    {
        $this->guarded(function () use ($handle, $status, $options): void {
            if (!$this->ready('checkIn')) {
                return;
            }
            if (!$this->o->heartbeats) {
                $this->logger->debug('heartbeats is off, as it is in a development or test environment unless set; no check-in was sent');

                return;
            }
            $id = Input::text($handle) ?? '';
            $token = preg_match('/^[0-9a-f]{32}$/', $id) === 1;
            if (!$token && preg_match('/^[a-z0-9_-]{1,64}$/', $id) !== 1) {
                $this->logger->warn('checkIn() needs a handle of lowercase letters, digits, _ and -, up to 64; '.Input::describe($handle).' was ignored');

                return;
            }
            if (!$this->pings->knows($id)) {
                return;
            }
            if (!$token && !$this->o->secretKey) {
                $this->logger->warn('a check-in by handle needs the secret key (tsl_sk_…); nothing was sent');

                return;
            }
            // An exit code is never clamped or wrapped: -1 must not become success, nor 256 become 0.
            $code = \is_int($status) && $status >= 1 && $status <= 255 ? $status : null;
            $state = match (true) {
                $status === 0, $status === 'ok', $status === null => 'ok',
                $status === 'start' => 'start',
                default => 'fail',
            };
            if (\is_string($status) && !\in_array($status, ['start', 'ok', 'fail'], true)) {
                $this->logger->warn('checkIn(): '.Input::describe($status).' is not start, ok, fail or an exit code; sent as fail');
            }
            $options = Input::map($options) ?? [];
            $runId = Input::text($options['runId'] ?? null);
            $runId = $runId !== null && preg_match('/^[A-Za-z0-9-]{1,36}$/', $runId) === 1 ? $runId : null;
            $output = Input::text($options['output'] ?? null) ?? '';
            // The tail is kept, where the line that failed is. Redacted with room to spare, then cut on a character.
            $wide = Heartbeats::MAX_OUTPUT_BYTES + Redactor::SLACK_BYTES;
            $output = $output === '' ? '' : Bytes::tail($this->normalizer->string(Bytes::tail($output, $wide), $wide), Heartbeats::MAX_OUTPUT_BYTES);

            if ($token) {
                $this->pings->token($id, $state === 'ok' ? '' : (string) ($code ?? $state), $runId, $output);
            } else {
                $duration = $options['durationMs'] ?? null;
                $monitor = Input::map($options['monitor'] ?? null);
                $trace = $this->traceIds($this->scopes->current());
                $this->pings->handle($id, array_filter([
                    'handle' => $id,
                    'status' => $state,
                    'runId' => $runId,
                    'durationMs' => (\is_int($duration) || \is_float($duration)) && $duration >= 0 && is_finite($duration) ? (int) round($duration) : null,
                    'exitCode' => $code,
                    'output' => $output === '' ? null : $output,
                    'environment' => $this->o->environment,
                    'release' => $this->o->release ?: null,
                    'traceId' => $trace['trace_id'],
                    'spanId' => $trace['span_id'],
                    'eventId' => Input::text($options['eventId'] ?? null),
                    'monitor' => $monitor === null || $monitor === [] ? null : $this->normalizer->normalize($monitor),
                ], static fn (mixed $v): bool => $v !== null));
            }
            $this->afterCapture();
        });
    }

    /**
     * The names a framework holds as secret (Laravel's `$dontFlash`, Symfony's form-login
     * `password_parameter`), added to `redactedKeys` with the meaning they have there: the exact name.
     *
     * @internal
     *
     * @param array<array-key, mixed> $names
     */
    public function redactKeys(array $names): void
    {
        $this->redactor->addKeys(array_map(static fn (string $name): string => '/^'.preg_quote($name, '/').'$/', array_values(array_filter($names, static fn (mixed $n): bool => \is_string($n) && $n !== ''))));
    }

    /**
     * The handle a scheduler hook checks a job in as: its name, lowercased, each run of other characters
     * one `-`. Null, with one warning, for a job that runs more often than a heartbeat's shortest schedule.
     *
     * @internal
     */
    public function handleFor(string $name, bool $subMinute = false): ?string
    {
        if ($subMinute) {
            if (!isset($this->skipped[$name]) && $this->o->heartbeats) {
                $this->skipped[$name] = true;
                $this->logger->warn("the scheduled task {$name} runs more often than once a minute, the shortest schedule a heartbeat has; it is not checked in");
            }

            return null;
        }

        return substr((string) preg_replace('/[^a-z0-9_-]+/', '-', strtolower($name)), 0, 64);
    }

    /**
     * Send `start`, run $work, then `ok`, or `fail` with the error's type and message when it throws.
     * What it throws is captured once, tagged with the handle and the run, and goes on through.
     * Returns what $work returns.
     *
     * @template T
     *
     * @param string                                $handle
     * @param callable(): T                         $work
     * @param array{monitor?: array<string, mixed>} $options `monitor` rides on the start
     *
     * @return T|null
     */
    public function withHeartbeat(mixed $handle, mixed $work, mixed $options = []): mixed
    {
        if (!\is_callable($work)) {
            $this->logger->warn('withHeartbeat() needs a callable; '.Input::describe($work).' was not run');

            return null;
        }
        $run = Ids::uuidv7();
        $started = hrtime(true);
        $elapsed = static fn (): float => (hrtime(true) - $started) / 1e6;
        $monitor = Input::map(\is_array($options) ? ($options['monitor'] ?? null) : null);
        $id = Input::text($handle) ?? '';
        // A token is a credential and never a span name or a tag.
        $named = preg_match('/^[0-9a-f]{32}$/', $id) !== 1;
        $this->checkIn($handle, 'start', ['runId' => $run] + ($monitor === null ? [] : ['monitor' => $monitor]));
        $this->openRuns[$run] = $id;
        $unit = $this->startUnit($named ? $id : 'heartbeat', ['kind' => Span::INTERNAL]);
        try {
            $result = $work();
        } catch (\Throwable $error) {
            $eventId = $this->captureException($error, ['tags' => ($named ? ['heartbeat.handle' => $id] : []) + ['heartbeat.run_id' => $run]]);
            $unit->setError(ExceptionBuilder::message($error));
            $this->checkIn($handle, 'fail', ['runId' => $run, 'durationMs' => $elapsed(), 'output' => ExceptionBuilder::type($error).': '.ExceptionBuilder::message($error), 'eventId' => $eventId ?: null]);
            throw $error;
        } finally {
            unset($this->openRuns[$run]);
            $unit->end();
        }
        $this->checkIn($handle, 'ok', ['runId' => $run, 'durationMs' => $elapsed()]);

        return $result;
    }

    /**
     * For a worker that runs for good: `ok` now, and again every `intervalMs` (60,000; at least
     * 30,000) while the worker keeps running. The same handle gives the same heartbeat.
     *
     * @param string                  $handle
     * @param array{intervalMs?: int} $options
     */
    public function startHeartbeat(mixed $handle, mixed $options = []): Heartbeat
    {
        return $this->guarded(function () use ($handle, $options): Heartbeat {
            $this->forked();
            $id = Input::text($handle) ?? '';
            $beat = $this->beats[$id] ?? null;
            if ($beat !== null && !$beat->isStopped()) {
                return $beat;
            }
            $interval = \is_array($options) && (\is_int($options['intervalMs'] ?? null) || \is_float($options['intervalMs'] ?? null)) ? (float) $options['intervalMs'] : 60_000.0;
            $beat = $this->beats[$id] = new Heartbeat(max(30.0, $interval / 1000), $this->o->clock->now(), fn () => $this->guarded($this->beat(...)));
            $this->beat();

            return $beat;
        }) ?? new Heartbeat(60.0, \INF, static function (): void {});
    }

    /** Send the pings of started heartbeats that are due. */
    private function beat(): void
    {
        if ($this->beats === [] || $this->closed) {
            return;
        }
        $now = $this->o->clock->now();
        foreach ($this->beats as $handle => $beat) {
            if ($beat->due($now)) {
                $this->checkIn($handle, 'ok');
            }
        }
    }

    // Scopes ----------------------------------------------------------------------------------------

    /** The current scope. */
    public function scope(): Scope
    {
        return $this->guarded(fn (): Scope => $this->scopes->current(), $this->root);
    }

    /**
     * Run $work in a child of the current scope: it starts as a copy, and what changes inside stays
     * inside. Returns what $work returns, and lets what it throws through, unreported. Given something
     * that is not callable, it logs that and returns null.
     *
     * @template T
     *
     * @param callable(Scope): T $work
     *
     * @return T|null
     */
    public function withScope(mixed $work): mixed
    {
        if (!\is_callable($work)) {
            $this->logger->warn('withScope() needs a callable; '.Input::describe($work).' was not run');

            return null;
        }

        return $this->scopes->run($this->scopes->current()->fork(), $work);
    }

    /**
     * Start a fresh scope and make it current for the rest of this request or job: the process scope's
     * tags, context and registered properties, a new trace, and never a user, device, session, request
     * or breadcrumbs from earlier work.
     */
    public function enterScope(): Scope
    {
        return $this->guarded(function (): Scope {
            $fresh = $this->root->detached();
            $this->scopes->enter($fresh, $this->nesting);
            $this->nesting = false;

            return $fresh;
        }, $this->root);
    }

    /**
     * @internal who the current scope is about, as log and span attributes
     *
     * @return array<non-empty-string, string>
     */
    public function identity(): array
    {
        $scope = $this->scopes->current();

        return $scope->identity($this->userOf($scope));
    }

    /**
     * @internal what `tasalio:test` reads to say whether anything is sent, and why not
     */
    public function options(): Options
    {
        return $this->o;
    }

    /**
     * @internal runs $send with no sample rate applied: `tasalio:test` checks the setup, not the rates
     */
    public function unsampled(callable $send): void
    {
        $this->unsampled = true;
        try {
            $send();
        } finally {
            $this->unsampled = false;
        }
    }

    /**
     * Report uncaught exceptions, PHP warnings and fatal errors, for this client and every other client
     * that asks. Opt-in (or `captureErrors`), because installing a handler changes what the process
     * does: the handlers that were there before still run, and a crash still ends the script with the
     * output and exit code PHP gives it without the SDK.
     */
    public function registerHandlers(): void
    {
        $this->guarded(function (): void {
            if ($this->handlersInstalled || $this->closed || $this->o->inert !== null) {
                return;
            }
            $this->handlersInstalled = true;
            Handlers::register($this, static function (object $client, string $kind, array $details): void {
                if ($client instanceof self) {
                    $client->handle($kind, $details);
                }
            }, $this->o->previousHandlerLevels, $this->logger);
        });
    }

    /**
     * @internal what framework hooks run their own work in: a failure is logged, never thrown into the app
     *
     * @template T
     *
     * @param callable(): T $work
     * @param T             $fallback
     *
     * @return T
     */
    public function guard(callable $work, mixed $fallback = null): mixed
    {
        return $this->guarded($work, $fallback);
    }

    // Lifecycle -------------------------------------------------------------------------------------

    /** A client dropped while the process goes on, like one made per request in a worker, sends what it holds. */
    public function __destruct()
    {
        if (!$this->o->autoFlush || $this->shutdownFlushed) {
            return;
        }
        $this->guarded(fn () => $this->flushBeforeEnd('the client was released'));
    }

    /**
     * Send what is queued, in `shutdownTimeoutMs` at most. True only when everything queued when the
     * call started was accepted by the server; false while any of it is held, retrying, or was refused,
     * or when the time ran out. What was not sent stays queued. Safe to call again later.
     *
     * What only the SDK's own backoff holds is tried again at once; a wait the server asked for, a
     * monthly cap, and a host that answered with someone else's page still hold.
     *
     * @param int|null $timeoutMs
     */
    public function flush(mixed $timeoutMs = null): bool
    {
        return $this->flushing($timeoutMs, true);
    }

    /**
     * Send what is queued, as the SDK does by itself at the end of a request, a job or a worker's loop:
     * unlike {@see flush()}, what the local backoff holds stays held, so a host that is down costs no
     * request a timeout of its own.
     *
     * @internal for framework integrations
     */
    public function sendQueued(): bool
    {
        return $this->flushing(null, false);
    }

    private function flushing(mixed $timeoutMs, bool $lift): bool
    {
        return $this->guarded(function () use ($timeoutMs, $lift): bool {
            if ($this->o->inert !== null) {
                return true;
            }
            if ($this->closed) {
                return $this->closeResult ?? false;
            }
            if ($this->handlersInstalled) {
                Handlers::reportSurvived(error_get_last());
            }
            $this->forked();
            $this->lastFlush = $this->o->clock->now();

            return $this->send($this->deadline($timeoutMs), $lift);
        }, false);
    }

    /**
     * Send the check-ins that are waiting now, within `requestTimeoutMs`, and nothing else.
     *
     * @internal for scheduler hooks, which run beside the task and not inside it
     */
    public function sendCheckIns(): void
    {
        $this->guarded(function (): void {
            if ($this->o->inert === null && !$this->closed) {
                $this->pings->flush($this->o->clock->now() + $this->o->requestTimeoutMs / 1000);
            }
        });
    }

    /**
     * Run a `before*` hook. What a hook captures is queued as it is, past the hooks, and sends nothing:
     * a hook that tracks would otherwise call itself for ever.
     *
     * @param list<callable> $hooks
     *
     * @return array{value: mixed, threw: \Throwable|null}
     */
    private function hooked(array $hooks, mixed $value): array
    {
        if ($this->inHook || $hooks === []) {
            return ['value' => $value, 'threw' => null];
        }
        $this->inHook = true;
        try {
            return Hooks::run($hooks, $value);
        } finally {
            $this->inHook = false;
        }
    }

    /** Records first, errors ahead of the rest, then the check-ins in the order they were made. */
    private function send(float $deadline, bool $lift = false): bool
    {
        // Called from a hook, the logger or the transport, the SDK never re-enters its own sender.
        if ($this->inHook || $this->logger->isEmitting() || $this->dispatcher->isSending()) {
            return false;
        }

        return Shutdown::sending(function () use ($deadline, $lift): bool {
            $this->beat();
            $records = $this->dispatcher->flush($deadline, $lift);

            return $this->pings->flush($deadline) && $records;
        });
    }

    /**
     * Refuse new work at once, spend at most `shutdownTimeoutMs` delivering what is queued, and stop.
     * Every call gets the first call's answer. What could not be delivered is counted as lost.
     *
     * @param int|null $timeoutMs
     */
    public function close(mixed $timeoutMs = null): bool
    {
        if ($this->closeResult !== null) {
            return $this->closeResult;
        }
        $this->closed = true;
        if ($this->o->inert !== null) {
            return $this->closeResult = true;
        }

        return $this->closeResult = $this->guarded(function () use ($timeoutMs): bool {
            try {
                return $this->send($this->deadline($timeoutMs)) && $this->dispatcher->pending() === 0;
            } finally {
                $left = $this->dispatcher->pending();
                if ($left > 0) {
                    $this->dispatcher->abandon('send_error');
                    $this->logger->warn("close(): {$left} record(s) could not be delivered and are lost");
                    // The counts of what was lost go out with one last report, when there is time.
                    $this->dispatcher->flush($this->deadline(100));
                }
                $this->dispatcher->stop();
            }
        }, false);
    }

    // Internals -------------------------------------------------------------------------------------

    /**
     * What a process-wide handler saw.
     *
     * @param array<string, mixed> $details
     */
    private function handle(string $kind, array $details): void
    {
        $this->guarded(function () use ($kind, $details): void {
            $this->forked();
            if ($this->closed || $this->o->inert !== null || $this->dispatcher->isStopped()) {
                return;
            }

            if ($kind === 'exception' && $details['error'] instanceof \Throwable) {
                $this->captureException($details['error'], ['mechanism' => 'uncaught', 'handled' => false]);
                // The script ends here; the shutdown flush may never get its turn.
                $this->send($this->deadline());

                return;
            }

            $type = \is_int($details['type'] ?? null) ? $details['type'] : 0;
            $message = \is_string($details['message'] ?? null) ? $details['message'] : '';
            $file = \is_string($details['file'] ?? null) ? $details['file'] : '';
            $line = \is_int($details['line'] ?? null) ? $details['line'] : 0;

            if ($kind === 'error') {
                if (($type & Handlers::REPORTED) === 0) {
                    // Notices and deprecations: context for the next error, not errors of their own.
                    $this->addBreadcrumb(['category' => 'php', 'message' => $message, 'level' => 'warning', 'data' => ['type' => Handlers::typeName($type), 'file' => $file, 'line' => $line]]);

                    return;
                }
                $trace = \is_array($details['trace'] ?? null) ? array_values(array_filter($details['trace'], \is_array(...))) : [];
                /** @var list<array<string, mixed>> $trace */
                $level = ($type & (\E_USER_ERROR | \E_RECOVERABLE_ERROR)) !== 0 ? 'error' : 'warning';
                $this->emit(ExceptionBuilder::fromMessage($message, $this->exceptions->frames($trace, $file, $line), Handlers::typeName($type)), false, 'onerror', true, [], $level);

                return;
            }

            if ($kind === 'fatal') {
                // No stack survives a fatal error; the location is all PHP keeps, so the frame is synthetic.
                $this->emit(ExceptionBuilder::fromMessage($message, $this->exceptions->frames([], $file, $line), Handlers::typeName($type)), true, 'uncaught', false, [], 'fatal');
                $this->send($this->deadline());
            }
        });
    }

    private function record(mixed $level, mixed $message, mixed $attributes, mixed $options): void
    {
        if (!$this->ready('log')) {
            return;
        }
        $attributes = $this->arrayArgument('log', 'attributes', $attributes);
        // A map as the message is its attributes, and an error is its type and message: never a language's own rendering of either.
        if ($message instanceof \Throwable) {
            $attributes += ['exception' => $message];
            $text = explode("\0", $message::class, 2)[0].': '.ExceptionBuilder::message($message);
        } elseif (\is_array($message)) {
            $attributes += Input::map($message) ?? [];
            $text = $this->logRecords->json($message);
        } else {
            $text = Input::text($message);
        }
        if ($text === null) {
            $this->logger->warn('log() needs text; '.Input::describe($message).' was ignored');

            return;
        }
        $severity = strtolower(Bytes::truncate(Input::text($level) ?? '', 32));
        if (!isset(LogRecord::SEVERITY[$severity])) {
            $this->logger->warn('log(): '.Input::describe($level).' is not a log level; sent as info');
            $severity = 'info';
        }
        $options = $this->arrayArgument('log', 'options', $options);

        $exception = $attributes['exception'] ?? null;
        // Laravel logs an exception under its own message.
        if ($exception instanceof \Throwable && $text === $exception->getMessage()) {
            $text = ExceptionBuilder::message($exception);
        }
        // A logged wrapper around a failure already reported (Messenger's HandlerFailedException) is that failure again.
        if ($exception instanceof \Throwable && LogRecord::SEVERITY[$severity] >= LogRecord::SEVERITY['error'] && !isset($this->reported[$exception->getPrevious() ?? $exception]) && !isset($this->seen[$exception])) {
            $this->captureException($exception, ['mechanism' => 'logger']);
        }
        if (!$this->o->logs || !$this->o->secretKey || $this->dispatcher->otlpStopped() || $this->o->logLevel === null || LogRecord::SEVERITY[$severity] < $this->o->logLevel) {
            return;
        }
        // Before anything is built: a storm of lines must cost next to nothing.
        if ($this->logValve?->take() === false) {
            $this->drop('ratelimit', 'log');
            $this->logger->warn("more than {$this->o->maxLogsPerSecond} log lines a second; dropping until the valve refills");

            return;
        }
        $channel = Bytes::truncate(Input::text($options['channel'] ?? null) ?? '', LogRecord::MAX_KEY_BYTES);
        $time = $options['timestamp'] ?? null;
        $scope = $this->scopes->current();
        $record = $this->logRecords->build($severity, $text, $attributes, $this->identity(), $this->traceIds($scope), $time instanceof \DateTimeInterface ? $time : null);

        $hooked = $this->hooked($this->o->beforeSendLog, $record);
        if ($hooked['value'] === null || !\is_array($hooked['value']) || !$this->dispatcher->push($this->dispatcher->logs, 'log', $this->logRecords->finish($hooked['value']), $channel === '' ? Version::LIB : $channel)) {
            $this->drop($hooked['value'] === null ? 'before_send' : 'invalid', 'log');

            return;
        }
        $this->afterCapture();
    }

    private function spanEnded(Span $span): void
    {
        $this->guarded(function () use ($span): void {
            if ($span->recording) {
                $this->finishSpan($span);
            }
            $this->scopes->leave($span);
        });
    }

    private function finishSpan(Span $span): void
    {
        $this->guarded(function () use ($span): void {
            $this->forked();
            if ($this->closed || $this->dispatcher->otlpStopped()) {
                return;
            }
            $attributes = [];
            foreach ($this->logRecords->values($span->attributes()) + $this->identity() as $key => $value) {
                $attributes[] = ['key' => $key, 'value' => LogRecord::attribute($value)];
            }
            $status = $span->isError() ? ['code' => 2, 'message' => Bytes::truncate($span->errorMessage(), 2048)] : ['code' => 0];
            $record = array_filter([
                'traceId' => $span->traceId,
                'spanId' => $span->spanId,
                'parentSpanId' => $span->parentSpanId,
                'name' => $span->name(),
                'kind' => $span->kind,
                'startTimeUnixNano' => LogRecord::fromSeconds($span->start),
                'endTimeUnixNano' => LogRecord::fromSeconds($span->endTime() ?? microtime(true)),
                'attributes' => $attributes,
                'status' => $status,
            ], static fn (mixed $v): bool => $v !== null);

            $hooked = $this->hooked($this->o->beforeSendSpan, $record);
            if ($hooked['value'] === null || !\is_array($hooked['value']) || !$this->dispatcher->push($this->dispatcher->spans, 'span', $this->logRecords->finish($hooked['value'], span: true))) {
                $this->drop($hooked['value'] === null ? 'before_send' : 'invalid', 'span');

                return;
            }
            $this->afterCapture();
        });
    }

    private function flushAtShutdown(): void
    {
        $this->shutdownFlushed = true;
        $this->flushBeforeEnd('the process ended');
    }

    private function flushBeforeEnd(string $when): void
    {
        if ($this->closed || $this->o->inert !== null) {
            return;
        }
        $this->forked();
        // A withHeartbeat() run the process ended inside of: its work never finished.
        foreach ($this->openRuns as $run => $handle) {
            $this->checkIn($handle, 'fail', ['runId' => $run, 'output' => "the process ended during the run ({$when})"]);
        }
        $this->openRuns = [];
        $this->send($this->deadline());
        $left = $this->dispatcher->pending() + $this->pings->count();
        if ($left > 0) {
            $this->logger->warn("{$left} record(s) were not delivered before {$when}");
        }
    }

    /**
     * @param list<WireException>  $exceptions
     * @param array<string, mixed> $hint
     */
    private function emit(array $exceptions, bool $synthetic, string $mechanism, bool $handled, array $hint, string $level): string
    {
        if (!$this->o->errors) {
            $this->logger->debug('errors is off; nothing was sent');

            return '';
        }
        $first = $exceptions[0] ?? null;
        if ($first === null) {
            return '';
        }
        $message = $first['value'];
        if (InboundFilter::isSuppressed($message, array_map(static fn (array $f): string => $f['file'], $first['stack'])) || $this->ignored($first['type'], $message)) {
            $this->drop('event_processor', 'error');
            $this->logger->debug('dropped as known noise or by ignoreErrors', ['message' => $message]);

            return '';
        }

        $scope = $this->scopes->current();
        $explicit = self::override($hint, 'userId');
        // An unusable explicit user is not replaced by the scope's: the error still goes, with no identity.
        $anonymous = $explicit === false;
        if ($anonymous) {
            $this->logger->warn('an explicit userId is not a usable id; the error is sent with no identity rather than as someone else');
        }
        $userId = $anonymous ? null : ($explicit ?? $this->userOf($scope));
        $deviceId = $anonymous ? null : $scope->deviceId();
        $sessionId = $anonymous ? null : $scope->sessionId();

        // A repeat is the same error for the same actor. Two people hitting one bug are two occurrences.
        if ($this->o->dedupe && $this->dedupe->isDuplicate(ExceptionBuilder::key($exceptions).'|'.($userId ?? '').'|'.($deviceId ?? ''))) {
            $this->drop('deduplicated', 'error');
            $this->logger->debug('a repeat of an error sent moments ago; counted, not sent', ['message' => $message]);

            return '';
        }
        if (!$this->errorValve->take(ExceptionBuilder::key($exceptions))) {
            $this->drop('ratelimit', 'error');
            $this->logger->warn("more than {$this->o->maxErrorsPerMinute} of one error in a minute; dropping it until the valve refills", ['message' => $message]);

            return '';
        }
        if (!$this->unsampled && $this->o->errorSampleRate < 1 && random_int(0, (1 << 53) - 1) / (1 << 53) >= $this->o->errorSampleRate) {
            $this->drop('sample_rate', 'error');

            return '';
        }

        $timestamp = $this->timestampFor($hint['timestamp'] ?? null, $message, 'error');
        if ($timestamp === null) {
            return '';
        }
        $id = $this->eventId($hint) ?? Ids::hexId();
        $trace = $this->traceIds($scope);
        $context = array_replace($this->context, $scope->context(), \is_array($hint['context'] ?? null) ? $hint['context'] : []);
        if ($scope->route() !== null) {
            $context['$route'] = $scope->route();
        }
        $event = [
            'event_id' => $id,
            'timestamp' => $timestamp,
            'level' => match ($level) {
                'warn' => 'warning',
                'debug', 'trace' => 'info',
                default => \in_array($level, Limits::LEVELS, true) ? $level : 'error',
            },
            'exceptions' => $exceptions,
            'mechanism' => ['type' => $mechanism, 'handled' => $handled, 'synthetic' => $synthetic],
            'environment' => $this->o->environment,
            'context' => $this->normalizer->normalize($context, null, true),
            'trace_id' => $trace['trace_id'],
        ];
        $event += array_filter(['span_id' => $trace['span_id'], 'user_id' => $userId, 'device_id' => $deviceId, 'session_id' => $sessionId, 'release' => $this->o->release ?: null], static fn (?string $v): bool => $v !== null);
        $tags = $this->normalizer->tags(array_replace($scope->tags(), \is_array($hint['tags'] ?? null) ? $hint['tags'] : []), fn (string $key) => $this->logger->warn("tag \"{$key}\" dropped: at most ".Limits::MAX_TAGS.' tags'), true);
        if ($tags !== []) {
            $event['tags'] = $tags;
        }
        $crumbs = $scope->breadcrumbs();
        if ($crumbs !== []) {
            $event['breadcrumbs'] = $crumbs;
        }
        $request = $this->requestBlock($scope->request(), $scope->route());
        if ($request !== null) {
            $event['request'] = $request;
        }
        if (\is_array($hint['fingerprint'] ?? null) && $hint['fingerprint'] !== []) {
            $event['fingerprint'] = array_map(
                static fn (mixed $part): string => Bytes::truncate(\is_scalar($part) ? (string) $part : '', Limits::MAX_FINGERPRINT_PART_BYTES),
                \array_slice(array_values($hint['fingerprint']), 0, Limits::MAX_FINGERPRINT_PARTS),
            );
        }

        $hooked = $this->hooked($this->o->beforeSend, $event);
        if ($hooked['value'] === null) {
            $this->drop('before_send', 'error');
            if ($hooked['threw'] !== null) {
                $this->logger->warn('beforeSend threw; the error was dropped', ['error' => $hooked['threw']->getMessage()]);
            }

            return '';
        }
        if (!$this->dispatcher->push($this->dispatcher->errors, 'error', $this->finishError($hooked['value']))) {
            $this->drop('before_send', 'error');
            $this->logger->warn('an error was dropped: beforeSend returned something that cannot be sent (a resource, NAN or INF, or not an array)');

            return '';
        }
        if (!$handled) {
            $this->scopes->current()->root()?->setError($message);
        }
        $this->afterCapture();

        return $id;
    }

    /** `ignoreErrors`: a substring of the type or message, or a `/pattern/` matched against `Type: message`. */
    private function ignored(string $type, string $message): bool
    {
        foreach ($this->o->ignoreErrors as $pattern) {
            if ($pattern === '') {
                continue;
            }
            $isPattern = \strlen($pattern) > 2 && $pattern[0] === '/' && preg_match('/^\/.*\/[a-z]*$/s', $pattern) === 1;
            if ($isPattern ? @preg_match($pattern, $type.': '.$message) === 1 : str_contains($type.': '.$message, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /** The scope's user, else who the framework says is signed in right now, linked to the device as identify() would. */
    private function userOf(Scope $scope): ?string
    {
        $id = $scope->userId();
        if ($id !== null || $this->o->userResolver === null) {
            return $id;
        }
        try {
            $id = Ids::validUserId(($this->o->userResolver)());
        } catch (\Throwable) {
            return null;
        }
        $device = $scope->deviceId();
        if ($id !== null && $device !== null && ($this->linked[$device] ?? null) !== $id && !$this->closed && $this->o->inert === null) {
            // Every link is forgotten at 1000 devices: a repeated identify costs one record, and the server keeps the first link.
            if (\count($this->linked) >= 1000) {
                $this->linked = [];
            }
            $this->linked[$device] = $id;
            $this->dispatcher->push($this->dispatcher->events, 'identify', ['user_id' => $id, 'device_id' => $device]);
        }

        return $id;
    }

    /** $given with the device and session added as members it lacks, or null when there is nothing to add. */
    private function baggage(Scope $scope, string $given): ?string
    {
        $ours = array_diff_key(array_filter(['tasalio.device_id' => $scope->deviceId(), 'tasalio.session_id' => $scope->sessionId()], static fn (?string $v): bool => $v !== null), Propagation::baggage($given));
        if ($ours === []) {
            return null;
        }

        return implode(',', [...array_filter([trim($given)], static fn (string $v): bool => $v !== ''), ...array_map(static fn (string $k, string $v): string => $k.'='.rawurlencode($v), array_keys($ours), $ours)]);
    }

    /** The first usable id, else the first one given, which the scope then refuses with a warning. */
    private static function firstId(?string ...$given): ?string
    {
        $given = array_values(array_filter($given, static fn (?string $id): bool => $id !== null));
        foreach ($given as $id) {
            if (Ids::pickId($id) !== null) {
                return $id;
            }
        }

        return $given[0] ?? null;
    }

    /**
     * The trace errors and logs link to: an active OpenTelemetry span's, else this unit of work's.
     *
     * @return array{trace_id: string, span_id: string|null, flags: int|null}
     */
    private function traceIds(Scope $scope): array
    {
        $trace = $scope->trace();

        return TraceContext::openTelemetry() ?? ['trace_id' => $trace->id, 'span_id' => $scope->spanId(), 'flags' => $trace->sampled === null ? null : (int) $trace->sampled];
    }

    private function traceparent(Scope $scope): string
    {
        $trace = $scope->trace();
        $trace->sampled ??= Sampling::sampled($trace->id, $this->o->tracesSampleRate);

        return '00-'.$trace->id.'-'.($scope->spanId() ?? $trace->remoteParent ?? Ids::spanId()).'-'.($trace->sampled ? '01' : '00');
    }

    /**
     * @param array<string, mixed>|null $request
     *
     * @return array<string, mixed>|null
     */
    private function requestBlock(?array $request, ?string $route): ?array
    {
        if ($request === null) {
            return null;
        }
        $out = [];
        if (\is_string($request['method'] ?? null)) {
            $out['method'] = strtoupper($request['method']);
        }
        if (\is_string($request['url'] ?? null)) {
            $out['url'] = Bytes::truncate($route ?? Privacy::url($request['url']), 1024);
        }
        if (\is_array($request['headers'] ?? null)) {
            $headers = [];
            foreach (Privacy::headers($request['headers'], $this->o->sendDefaultPii, $this->normalizer, $this->o->requestHeaders) as $name => $value) {
                if (\count($headers) >= 50) {
                    break;
                }
                $headers[Bytes::truncate($name, 128)] = Bytes::truncate($value, 1024);
            }
            if ($headers !== []) {
                $out['headers'] = $headers;
            }
        }

        return $out === [] ? null : $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function baseContext(): array
    {
        return array_filter([
            '$lib' => Version::LIB,
            '$lib_version' => Version::VERSION,
            '$spec' => Version::SPEC,
            '$environment' => $this->o->environment,
            '$release' => $this->o->release,
            '$runtime' => 'php',
            '$runtime_version' => \PHP_VERSION,
            '$server_name' => $this->o->serverName,
        ], static fn (string $v): bool => $v !== '');
    }

    private function newDispatcher(): Dispatcher
    {
        $onError = $this->o->onError;

        return new Dispatcher(
            $this->o,
            $this->logger,
            self::PENDING_ERRORS,
            $onError === null ? null : static function () use ($onError): void {
                $onError(new \RuntimeException('tasalio: the monthly cap was reached; sending is paused'));
            },
            $this->resource,
            // A worker or a script remembers its own holds. A web request has only what the last one left.
            \PHP_SAPI === 'cli' || \PHP_SAPI === 'phpdbg' || $this->o->inert !== null ? null : new SharedHold($this->o->host, $this->o->key),
        );
    }

    /** A child of `pcntl_fork()` starts with an empty queue of its own; the parent sends what it held. */
    private function forked(): void
    {
        $pid = (int) getmypid();
        if ($pid !== $this->pid) {
            $this->pid = $pid;
            $this->dispatcher = $this->newDispatcher();
            $this->pings = new Heartbeats($this->o, $this->logger);
            $this->beats = [];
        }
    }

    private function ready(string $method): bool
    {
        // Before anything is queued: a forked child's first capture belongs in its own queue.
        $this->forked();
        if ($this->closed) {
            $this->logger->warn("{$method}() after close() does nothing");

            return false;
        }
        if ($this->o->inert !== null) {
            $this->logger->debug("{$method}(): inert ({$this->o->inert})");

            return false;
        }
        if ($this->dispatcher->isStopped()) {
            // Already said once, loudly, when the server refused the key or redirected.
            $this->logger->debug("{$method}(): sending has stopped");

            return false;
        }
        // No timer: a started heartbeat that is due pings when the client is next used.
        $this->beat();

        return true;
    }

    /**
     * @param (callable(string): void) $work
     */
    private function withUser(string $method, callable $work): void
    {
        $this->guarded(function () use ($method, $work): void {
            $id = $this->userOf($this->scopes->current());
            if ($id === null) {
                $this->logger->warn("{$method}() was called with no user on the scope; call identify() first, so nothing was sent");

                return;
            }
            $work($id);
        });
    }

    /** Count a record the SDK did not send. The count goes out with the next request. */
    private function drop(string $reason, string $category): void
    {
        $this->dispatcher->reports->record($reason, $category);
    }

    /**
     * Captures never wait on the network, and a web request never sends before its response: the
     * framework's terminate step or the shutdown flush does. A CLI script or worker sends inline once
     * `flushAt` records or `flushIntervalMs` have built up, bounded by `shutdownTimeoutMs`.
     */
    private function afterCapture(): void
    {
        if ((\PHP_SAPI !== 'cli' && \PHP_SAPI !== 'phpdbg') || $this->scopes->current()->root()?->kind === Span::SERVER) {
            return;
        }
        $due = $this->dispatcher->events->count() >= $this->o->flushAt
            || $this->dispatcher->errors->count() >= $this->o->flushAt
            || $this->dispatcher->otlpDue()
            || ($this->o->clock->now() - $this->lastFlush) * 1000 >= $this->o->flushIntervalMs;
        if ($due) {
            $this->lastFlush = $this->o->clock->now();
            $this->send($this->deadline());
        }
    }

    private function deadline(mixed $timeoutMs = null): float
    {
        $ms = \is_int($timeoutMs) && $timeoutMs > 0 ? $timeoutMs : $this->o->shutdownTimeoutMs;

        return $this->o->clock->now() + $ms / 1000;
    }

    /**
     * An argument documented as an array. Null is "not given"; anything else that is not an array is
     * said once and treated as empty, so the call still does what the rest of it asked.
     *
     * @return array<string, mixed>
     */
    private function arrayArgument(string $method, string $name, mixed $value): array
    {
        $map = Input::map($value);
        if ($map === null && $value !== null) {
            $this->logger->warn("{$method}(): {$name} must be an array; ".Input::describe($value).' was ignored');
        }

        return $map ?? [];
    }

    private function timestampFor(mixed $value, string $name, string $category = 'event'): ?string
    {
        $now = microtime(true);
        if ($value === null) {
            return Clock::iso($now);
        }
        $at = match (true) {
            $value instanceof \DateTimeInterface => (float) $value->format('U.u'),
            \is_int($value), \is_float($value) => $value / 1000,
            \is_string($value) => ($parsed = strtotime($value)) === false ? null : (float) $parsed,
            default => null,
        };
        if ($at === null || !is_finite($at)) {
            $this->logger->warn("\"{$name}\" has an unreadable timestamp; using now");

            return Clock::iso($now);
        }
        if ($at < $now - Limits::TIMESTAMP_PAST_SECONDS || $at > $now + Limits::TIMESTAMP_FUTURE_SECONDS) {
            $this->logger->warn("\"{$name}\" was dropped: its timestamp is outside the window the server accepts (7 days back, 1 hour ahead)");
            $this->drop('invalid', $category);

            return null;
        }

        return Clock::iso($at);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     */
    private function capProperties(string $name, array $payload, array $context): array
    {
        return Normalizer::capCombined($payload, $context, Limits::MAX_PROPERTIES_PER_EVENT, fn (string $key) => $this->logger->warn(
            "property \"{$key}\" on \"{$name}\" was dropped: an event carries at most ".Limits::MAX_PROPERTIES_PER_EVENT.' properties and context together',
        ));
    }

    /**
     * @return \Closure(string, string): void
     */
    private function propertyWarning(string $name): \Closure
    {
        return fn (string $key, string $reason) => $this->logger->warn("property \"{$key}\" on \"{$name}\" was ".match ($reason) {
            'truncated' => 'truncated',
            'depth' => 'flattened past depth '.Limits::MAX_DEPTH,
            default => 'dropped: too many properties',
        });
    }

    /**
     * The caller's own id for a record, sent as given so a retry of theirs de-duplicates.
     *
     * @param array<array-key, mixed> $options
     */
    private function eventId(array $options): ?string
    {
        $id = $options['eventId'] ?? null;
        if ($id === null) {
            return null;
        }
        if (\is_string($id) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) === 1) {
            return $id;
        }
        $this->logger->warn('eventId must be a UUID; '.Input::describe($id).' was ignored and one was generated');

        return null;
    }

    /** What `beforeTrack` returned, which may be anything: redacted, and cut to the limits the server enforces. */
    private function renormalizeEvent(string $name, mixed $event): mixed
    {
        if (!\is_array($event)) {
            return $event;
        }
        $context = \is_array($event['context'] ?? null) ? $this->normalizer->normalize($event['context']) : [];
        if (\is_array($event['context'] ?? null)) {
            $event['context'] = $context;
        }
        if (\is_array($event['payload'] ?? null)) {
            $event['payload'] = $this->capProperties($name, $this->normalizer->normalize($event['payload'], $this->propertyWarning($name)), $context);
        }

        return $event;
    }

    /**
     * An error as `beforeSend` left it: every string redacted, then cut. The message, the raw stack,
     * source lines, context, tags, breadcrumbs and the request all pass through here, hook or no hook.
     */
    private function finishError(mixed $event): mixed
    {
        if (!\is_array($event)) {
            return $event;
        }
        $n = $this->normalizer;
        $line = static fn (mixed $text): string => $n->string(\is_string($text) ? $text : '', ExceptionBuilder::MAX_LINE_BYTES);
        $frame = static function (mixed $frame) use ($line): mixed {
            if (!\is_array($frame) || !isset($frame['context_line'])) {
                return $frame;
            }
            $frame['context_line'] = $line($frame['context_line']);
            foreach (['pre_context', 'post_context'] as $side) {
                if (\is_array($frame[$side] ?? null)) {
                    $frame[$side] = array_map($line, array_values($frame[$side]));
                }
            }

            return $frame;
        };
        if (\is_array($event['exceptions'] ?? null)) {
            $event['exceptions'] = array_map(static function (mixed $exception) use ($n, $frame): mixed {
                if (!\is_array($exception)) {
                    return $exception;
                }
                if (\is_string($exception['value'] ?? null)) {
                    $exception['value'] = $n->string($exception['value'], Limits::MAX_MESSAGE_BYTES);
                }
                if (\is_string($exception['stack_raw'] ?? null)) {
                    $exception['stack_raw'] = $n->string($exception['stack_raw'], Limits::MAX_STACK_RAW_BYTES);
                }
                if (\is_array($exception['stack'] ?? null)) {
                    $exception['stack'] = array_map($frame, $exception['stack']);
                }

                return $exception;
            }, $event['exceptions']);
        }
        if (\is_array($event['context'] ?? null)) {
            $event['context'] = $n->normalize($event['context']);
        }
        if (\is_array($event['tags'] ?? null)) {
            $event['tags'] = $n->tags($event['tags']);
        }
        if (\is_array($event['breadcrumbs'] ?? null)) {
            $event['breadcrumbs'] = array_values(array_filter(array_map(static fn (mixed $crumb): ?array => Breadcrumbs::shape($crumb, $n), $event['breadcrumbs'])));
        }
        $request = $event['request'] ?? null;
        if (\is_array($request)) {
            if (\is_string($request['url'] ?? null)) {
                $request['url'] = $n->string($request['url'], 1024);
            }
            if (\is_array($request['headers'] ?? null)) {
                $request['headers'] = array_map(static fn (mixed $value): mixed => \is_string($value) ? $n->string($value, 1024) : $value, $request['headers']);
            }
            $event['request'] = $request;
        }

        return $event;
    }

    /**
     * Not given (null), given and usable (the id), or given and unusable (false): three different things.
     *
     * @param array<array-key, mixed>         $options
     * @param 'userId'|'deviceId'|'sessionId' $key
     */
    private static function override(array $options, string $key): string|false|null
    {
        if (!isset($options[$key])) {
            return null;
        }

        return ($key === 'userId' ? Ids::validUserId($options[$key]) : Ids::pickId($options[$key])) ?? false;
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     * @param T             $fallback
     *
     * @return T
     */
    private function guarded(callable $work, mixed $fallback = null): mixed
    {
        try {
            return $work();
        } catch (\Throwable $error) {
            $this->logger->error('internal failure', ['error' => $error->getMessage()]);
            try {
                if ($this->o->onError !== null) {
                    ($this->o->onError)($error);
                }
            } catch (\Throwable) {
                // The application's handler threw. Nothing more can be done about that here.
            }

            return $fallback;
        }
    }
}
