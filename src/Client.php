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
use Tasalio\Internal\Propagation;
use Tasalio\Internal\Sampling;
use Tasalio\Internal\ScopeStore;
use Tasalio\Internal\Scrub;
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
    private const QUEUE_BYTES = 32 * 1024 * 1024;
    private const ERROR_QUEUE_BYTES = 8 * 1024 * 1024;
    private const MAX_CHECK_IN_BODY_BYTES = 10_000;
    /** A ping holds up the task it reports on, so it waits less than a batch does. */
    private const CHECK_IN_TIMEOUT_MS = 5000;

    /** Headers attached to an error without `sendDefaultPii`. Never cookies or credentials. */
    private const SAFE_HEADERS = ['user-agent', 'referer', 'accept', 'accept-language', 'content-type', 'content-length', 'host', 'x-request-id', 'x-forwarded-proto'];
    private const NEVER_HEADERS = ['cookie', 'set-cookie', 'authorization', 'proxy-authorization', 'x-api-key', 'x-tasalio-key'];

    private readonly Options $o;
    private readonly Logger $logger;
    private readonly Scope $root;
    private readonly ScopeStore $scopes;
    private Dispatcher $dispatcher;
    private readonly Dedupe $dedupe;
    private readonly Valve $errorValve;
    private readonly Valve $eventValve;
    private readonly KeyedValve $typeValve;
    private readonly Normalizer $normalizer;
    private readonly ExceptionBuilder $exceptions;
    private readonly LogRecord $logRecords;
    /** @var \WeakMap<\Throwable, true> one failure seen by two handlers is reported once */
    private \WeakMap $reported;
    /** @var array<string, mixed> */
    private readonly array $context;
    private readonly string $resource;
    private bool $closed = false;
    private ?bool $closeResult = null;
    private bool $handlersInstalled = false;
    private bool $shutdownFlushed = false;
    private bool $logging = false;
    private float $lastFlush;
    private int $pid;
    private float $pingsDownUntil = 0.0;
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

        $this->normalizer = new Normalizer(redactedKeys: $this->o->redactedKeys);
        $this->exceptions = new ExceptionBuilder($this->o->projectRoot, false, $this->o->contextLines);
        $this->logRecords = new LogRecord(Limits::MAX_DEPTH, $this->o->redactedKeys);
        $this->context = $this->baseContext();
        $this->resource = LogRecord::resource($this->o);

        // The configured identity is the root's and nobody else's: fresh scopes and reset() never bring it back.
        $this->root = new Scope($this->o->maxBreadcrumbs, $this->o->initialScope['tags'], $this->o->initialScope['context'], $this->logger, $this->normalizer);
        $this->root->setUserId($this->o->initialScope['userId']);
        $this->root->setDeviceId($this->o->initialScope['deviceId']);
        $this->root->setSessionId($this->o->initialScope['sessionId']);
        $this->scopes = new ScopeStore($this->root);

        $this->dedupe = new Dedupe();
        $this->errorValve = new Valve($this->o->maxErrorsPerMinute);
        $this->eventValve = new Valve($this->o->maxEventsPerMinute);
        $this->typeValve = new KeyedValve(max(1, intdiv($this->o->maxErrorsPerMinute, 2)));
        $this->dispatcher = $this->newDispatcher();
        $this->lastFlush = microtime(true);
        $this->pid = (int) getmypid();

        if ($this->o->inert === null && $this->o->autoFlush) {
            $this->guarded(fn () => Shutdown::register($this, static function (object $client): void {
                if ($client instanceof self) {
                    $client->flushAtShutdown();
                }
            }));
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
                'userId' => self::override($options, 'userId', Ids::validUserId(...)),
                'deviceId' => self::override($options, 'deviceId', Ids::pickId(...)),
                'sessionId' => self::override($options, 'sessionId', Ids::pickId(...)),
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

            $context = $this->normalizer->normalize($scope->route() === null ? $this->context : $this->context + ['$route' => $scope->route()]);
            $payload = $this->normalizer->normalize(
                array_replace($scope->properties(), $properties),
                fn (string $key, string $reason) => $this->logger->warn("property \"{$key}\" on \"{$name}\" was ".match ($reason) {
                    'truncated' => 'truncated',
                    'depth' => 'flattened past depth '.Limits::MAX_DEPTH,
                    default => 'dropped: too many properties',
                }),
            );
            $event = [
                'name' => $name,
                'event_id' => Ids::uuidv7(),
                'timestamp' => $timestamp,
                'payload' => $this->capProperties($name, $payload, $context),
                'context' => $context,
            ];
            $event += array_filter(['user_id' => $userId, 'device_id' => $deviceId, 'session_id' => $sessionId], static fn (?string $v): bool => $v !== null);

            $hooked = Hooks::run($this->o->beforeTrack, $event);
            if ($hooked['value'] === null) {
                $this->drop('before_send', 'event');
                if ($hooked['threw'] !== null) {
                    $this->logger->warn('beforeTrack threw; the event was dropped', ['error' => $hooked['threw']->getMessage()]);
                }

                return;
            }
            $final = $this->o->beforeTrack !== [] ? $this->renormalizeEvent($name, $hooked['value']) : $hooked['value'];
            if (!$this->dispatcher->events->push('event', $final)) {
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
                $this->drop('invalid', 'identify');
                $this->logger->warn('identify('.Input::describe($userId).') was ignored: not a usable user id');

                return;
            }
            $set = $this->arrayArgument('identify', 'set', $set);
            $setOnce = $this->arrayArgument('identify', 'setOnce', $setOnce);
            $options = $this->arrayArgument('identify', 'options', $options);
            $device = self::override($options, 'deviceId', Ids::pickId(...));
            if ($device === false) {
                $this->drop('invalid', 'identify');
                $this->logger->warn("identify(\"{$id}\") was ignored: its deviceId is not a usable id");

                return;
            }
            $parsed = Traits::parse(['$set' => $set, '$set_once' => $setOnce, '$unset' => $options['unset'] ?? null]);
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
            $this->dispatcher->events->push('identify', $entry);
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
     * @param \Throwable                                                                                                                                                                    $error
     * @param array{level?: string, tags?: array<string, string>, context?: array<string, mixed>, fingerprint?: list<string>, handled?: bool, userId?: string|int|null, mechanism?: string} $hint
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
            $this->reported[$error] = true;
            $own = method_exists($error, 'context') ? $error->context() : null;
            if (\is_array($own) && $own !== []) {
                $hint['context'] = array_replace($own, \is_array($hint['context'] ?? null) ? $hint['context'] : []);
            }
            $mechanism = \is_string($hint['mechanism'] ?? null) && \in_array($hint['mechanism'], Limits::MECHANISMS, true) ? $hint['mechanism'] : 'manual';

            return $this->emit($this->exceptions->fromThrowable($error), false, $mechanism, ($hint['handled'] ?? true) !== false, $hint, \is_string($hint['level'] ?? null) ? $hint['level'] : 'error');
        }, '');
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
            $hooked = Hooks::run($this->o->beforeBreadcrumb, $shaped);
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
            $span->setError($error->getMessage());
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
            $span = new Span($trace->id, Ids::spanId(), $scope->spanId() ?? $trace->remoteParent, Bytes::truncate(Input::text($name) ?? 'span', 255), $kind, $trace->sampled, $recording, $start, $this->spanEnded(...));

            foreach (Input::map($options['attributes'] ?? null) ?? [] as $key => $value) {
                if (\is_scalar($value)) {
                    $span->setAttribute($key, $value);
                }
            }

            return $span;
        }) ?? Span::none();
    }

    /**
     * The headers an outgoing request to $url carries: `traceparent` and `baggage` with the device
     * and session, when the URL is one of `tracePropagationTargets`, and nothing otherwise.
     *
     * @param string    $url
     * @param Span|null $span the client span of that request, when there is one
     *
     * @return array<string, string>
     */
    public function outgoingHeaders(mixed $url, ?Span $span = null): array
    {
        return $this->guarded(function () use ($url, $span): array {
            if (!Propagation::isTarget(Input::text($url) ?? '', $this->o->tracePropagationTargets)) {
                return [];
            }
            $scope = $this->scopes->current();
            $headers = ['traceparent' => $span?->traceparent() ?? $this->traceparent($scope)];
            $baggage = array_filter(['tasalio.device_id' => $scope->deviceId(), 'tasalio.session_id' => $scope->sessionId()], static fn (?string $v): bool => $v !== null);
            if ($baggage !== []) {
                $headers['baggage'] = implode(',', array_map(static fn (string $k, string $v): string => $k.'='.rawurlencode($v), array_keys($baggage), $baggage));
            }

            return $headers;
        }, []);
    }

    // Units of work ---------------------------------------------------------------------------------

    /**
     * Start a fresh scope for an incoming request: its `traceparent` continues the trace, and its
     * `baggage`, or the `tsl_did` and `tsl_ses` cookies, name the visitor's device and session. Accepts
     * `$_SERVER`, `getallheaders()`, a PSR-7 request or its `getHeaders()`, or `['headers' => …]`.
     * Ids are validated, and are correlation, never authentication.
     *
     * @param array<string, mixed>|object|null $request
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
            $device = $baggage['tasalio.device_id'] ?? $headers['x-tasalio-device-id'] ?? $cookies['tsl_did'] ?? null;
            $session = $baggage['tasalio.session_id'] ?? $headers['x-tasalio-session-id'] ?? (isset($cookies['tsl_ses']) ? explode('.', $cookies['tsl_ses'], 2)[0] : null);
            $scope->setDeviceId($device);
            $scope->setSessionId($session);

            return $scope;
        }, $this->root);
    }

    /**
     * What framework adapters call when a request starts: a fresh scope from the request, the
     * request block for errors, and the request's `SERVER` span. End it with endRequest().
     *
     * @param array<string, mixed> $request `method`, `path`, `url`, `route`, `headers`, `host`
     */
    public function startRequest(mixed $request = []): Span
    {
        $map = Input::map($request) ?? [];
        $scope = $this->scopeFromRequest(['headers' => \is_array($map['headers'] ?? null) ? $map['headers'] : []]);

        return $this->guarded(function () use ($map, $scope): Span {
            $method = strtoupper(Input::text($map['method'] ?? null) ?? 'GET');
            $path = Input::text($map['path'] ?? null) ?? '/';
            $scope->setRequest(['method' => $method, 'url' => Input::text($map['url'] ?? null) ?? $path, 'headers' => Propagation::headers($map['headers'] ?? [])]);
            $span = $this->openSpan($method, ['kind' => Span::SERVER, 'attributes' => array_filter([
                'http.request.method' => $method,
                'url.path' => $path,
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
                $span->setName(trim((\is_string($method) ? $method : '').' '.$route))->setAttribute('http.route', $route);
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
     * Report a run of a heartbeat monitor: `start`, `ok`, `fail` or an exit code (0 is success).
     * Bounded by 5 s (or a lower `requestTimeoutMs`), never throws, and a failed ping is logged.
     * When the host gave no answer, pings in the next minute are skipped rather than waited on.
     *
     * @param string                               $token   the monitor's secret token
     * @param string|int                           $status
     * @param array{runId?: string, body?: string} $options `runId` pairs a start with its finish
     */
    public function checkIn(mixed $token, mixed $status = 'ok', mixed $options = []): void
    {
        $this->guarded(function () use ($token, $status, $options): void {
            if ($this->closed || $this->o->inert !== null) {
                return;
            }
            $token = Input::text($token) ?? '';
            $signal = match (true) {
                $status === 'ok' || $status === null => '',
                $status === 'start' || $status === 'fail' => $status,
                \is_int($status) && $status >= 0 && $status <= 255 => (string) $status,
                default => null,
            };
            if (preg_match('/^[A-Za-z0-9_-]{1,128}$/', $token) !== 1 || $signal === null) {
                $this->logger->warn('checkIn() needs a token and start, ok, fail or an exit code from 0 to 255; nothing was sent');

                return;
            }
            $options = Input::map($options) ?? [];
            $runId = Input::text($options['runId'] ?? null);
            $url = $this->o->host.'/v1/check-ins/'.$token.($signal === '' ? '' : '/'.$signal);
            if ($runId !== null && preg_match('/^[A-Za-z0-9-]{1,36}$/', $runId) === 1) {
                $url .= '?rid='.$runId;
            }
            if (microtime(true) < $this->pingsDownUntil) {
                $this->logger->warn('a heartbeat ping was skipped: the host did not answer the last one, and a scheduled task does not wait on it again for a minute');

                return;
            }
            $body = Bytes::truncate(Input::text($options['body'] ?? null) ?? '', self::MAX_CHECK_IN_BODY_BYTES);
            try {
                $response = $this->o->transport->send($url, ['Content-Type' => 'text/plain', 'User-Agent' => Version::LIB.'/'.Version::VERSION], $body, min(self::CHECK_IN_TIMEOUT_MS, $this->o->requestTimeoutMs));
            } catch (\Throwable) {
                $response = Response::none();
            }
            if ($response->status === 0) {
                $this->pingsDownUntil = microtime(true) + 60;
            }
            if ($response->status < 200 || $response->status >= 300) {
                $this->logger->warn('a heartbeat ping was not accepted ('.($response->status === 0 ? 'no answer' : 'HTTP '.$response->status).')');
            }
        });
    }

    /**
     * Send `start`, run $work, then `ok`, or `fail` with the error's message when it throws, which
     * goes on through. Returns what $work returns.
     *
     * @template T
     *
     * @param string        $token
     * @param callable(): T $work
     *
     * @return T|null
     */
    public function withHeartbeat(mixed $token, mixed $work): mixed
    {
        if (!\is_callable($work)) {
            $this->logger->warn('withHeartbeat() needs a callable; '.Input::describe($work).' was not run');

            return null;
        }
        $run = Ids::uuidv7();
        $this->checkIn($token, 'start', ['runId' => $run]);
        try {
            $result = $work();
        } catch (\Throwable $error) {
            $this->checkIn($token, 'fail', ['runId' => $run, 'body' => $error->getMessage()]);
            throw $error;
        }
        $this->checkIn($token, 'ok', ['runId' => $run]);

        return $result;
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
     * @param int|null $timeoutMs
     */
    public function flush(mixed $timeoutMs = null): bool
    {
        return $this->guarded(function () use ($timeoutMs): bool {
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
            $this->lastFlush = microtime(true);

            return $this->dispatcher->flush($this->deadline($timeoutMs));
        }, false);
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
                return $this->dispatcher->flush($this->deadline($timeoutMs)) && $this->dispatcher->pending() === 0;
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
            if ($this->closed || $this->o->inert !== null || $this->dispatcher->isStopped()) {
                return;
            }

            if ($kind === 'exception' && $details['error'] instanceof \Throwable) {
                $this->captureException($details['error'], ['mechanism' => 'uncaught', 'handled' => false]);
                // The script ends here; the shutdown flush may never get its turn.
                $this->dispatcher->flush($this->deadline());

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
                $this->dispatcher->flush($this->deadline());
            }
        });
    }

    private function record(mixed $level, mixed $message, mixed $attributes, mixed $options): void
    {
        if (!$this->ready('log')) {
            return;
        }
        $text = Input::text($message);
        if ($text === null) {
            $this->logger->warn('log() needs text; '.Input::describe($message).' was ignored');

            return;
        }
        $severity = strtolower(Bytes::truncate(Input::text($level) ?? '', 32));
        if (!isset(LogRecord::SEVERITY[$severity])) {
            $this->logger->warn('log(): '.Input::describe($level).' is not a log level; sent as info');
            $severity = 'info';
        }
        $attributes = $this->arrayArgument('log', 'attributes', $attributes);
        $options = $this->arrayArgument('log', 'options', $options);

        $exception = $attributes['exception'] ?? null;
        // A logged wrapper around a failure already reported (Messenger's HandlerFailedException) is that failure again.
        if ($exception instanceof \Throwable && LogRecord::SEVERITY[$severity] >= LogRecord::SEVERITY['error'] && !isset($this->reported[$exception->getPrevious() ?? $exception])) {
            $this->captureException($exception, ['mechanism' => 'logger']);
        }
        if (!$this->o->logs || !$this->o->secretKey || $this->dispatcher->otlpStopped()) {
            return;
        }
        if ($this->dispatcher->logsFull()) {
            $this->logger->warn('the log queue is full; the oldest lines are dropped until the server takes some');
        }
        $channel = Bytes::truncate(Input::text($options['channel'] ?? null) ?? '', LogRecord::MAX_KEY_BYTES);
        $time = $options['timestamp'] ?? null;
        $scope = $this->scopes->current();
        $record = $this->logRecords->build($severity, $text, $attributes, $this->identity(), $this->traceIds($scope), $time instanceof \DateTimeInterface ? $time : null);

        $hooked = Hooks::run($this->o->beforeSendLog, $record);
        if ($hooked['value'] === null || !$this->dispatcher->logs->push('log', $hooked['value'], $channel === '' ? Version::LIB : $channel)) {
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
            foreach ($span->attributes() + $this->identity() as $key => $value) {
                $attributes[] = ['key' => $key, 'value' => LogRecord::attribute($key, $value)];
            }
            $status = $span->isError() ? ['code' => 2, 'message' => Bytes::truncate(Scrub::capped($span->errorMessage(), 1024), 1024)] : ['code' => 0];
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

            $hooked = Hooks::run($this->o->beforeSendSpan, $record);
            if ($hooked['value'] === null || !$this->dispatcher->spans->push('span', $hooked['value'])) {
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
        $this->dispatcher->flush($this->deadline());
        $left = $this->dispatcher->pending();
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
        $explicit = self::override($hint, 'userId', Ids::validUserId(...));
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
        if (!$this->errorValve->take() || !$this->typeValve->take($first['type'])) {
            $this->drop('ratelimit', 'error');
            $this->logger->warn("more than {$this->o->maxErrorsPerMinute} errors in a minute; dropping until the valve refills");

            return '';
        }
        if (!$this->unsampled && $this->o->errorSampleRate < 1 && random_int(0, (1 << 53) - 1) / (1 << 53) >= $this->o->errorSampleRate) {
            $this->drop('sample_rate', 'error');

            return '';
        }

        $id = Ids::hexId();
        $trace = $this->traceIds($scope);
        $context = array_replace($this->context, $scope->context(), \is_array($hint['context'] ?? null) ? $hint['context'] : []);
        if ($scope->route() !== null) {
            $context['$route'] = $scope->route();
        }
        $event = [
            'event_id' => $id,
            'timestamp' => Clock::iso(),
            'level' => \in_array($level, Limits::LEVELS, true) ? $level : 'error',
            'exceptions' => $exceptions,
            'mechanism' => ['type' => $mechanism, 'handled' => $handled, 'synthetic' => $synthetic],
            'environment' => $this->o->environment,
            'context' => $this->normalizer->normalize($context),
            'trace_id' => $trace['trace_id'],
        ];
        $event += array_filter(['span_id' => $trace['span_id'], 'user_id' => $userId, 'device_id' => $deviceId, 'session_id' => $sessionId, 'release' => $this->o->release ?: null], static fn (?string $v): bool => $v !== null);
        $tags = Normalizer::tags(array_replace($scope->tags(), \is_array($hint['tags'] ?? null) ? $hint['tags'] : []), fn (string $key) => $this->logger->warn("tag \"{$key}\" dropped: at most ".Limits::MAX_TAGS.' tags'));
        if ($tags !== []) {
            $event['tags'] = $tags;
        }
        $crumbs = $scope->breadcrumbs();
        if ($crumbs !== []) {
            $event['breadcrumbs'] = $crumbs;
        }
        $request = $this->requestBlock($scope->request());
        if ($request !== null) {
            $event['request'] = $request;
        }
        if (\is_array($hint['fingerprint'] ?? null) && $hint['fingerprint'] !== []) {
            $event['fingerprint'] = array_map(
                static fn (mixed $part): string => Bytes::truncate(\is_scalar($part) ? (string) $part : '', Limits::MAX_FINGERPRINT_PART_BYTES),
                \array_slice(array_values($hint['fingerprint']), 0, Limits::MAX_FINGERPRINT_PARTS),
            );
        }

        $hooked = Hooks::run($this->o->beforeSend, $event);
        if ($hooked['value'] === null) {
            $this->drop('before_send', 'error');
            if ($hooked['threw'] !== null) {
                $this->logger->warn('beforeSend threw; the error was dropped', ['error' => $hooked['threw']->getMessage()]);
            }

            return '';
        }
        $final = $this->o->beforeSend !== [] ? $this->renormalizeError($hooked['value']) : $hooked['value'];
        if (!$this->dispatcher->errors->push('error', $final)) {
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
            $this->dispatcher->events->push('identify', ['user_id' => $id, 'device_id' => $device]);
        }

        return $id;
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
    private function requestBlock(?array $request): ?array
    {
        if ($request === null) {
            return null;
        }
        $out = [];
        if (\is_string($request['method'] ?? null)) {
            $out['method'] = strtoupper($request['method']);
        }
        if (\is_string($request['url'] ?? null)) {
            $url = $this->o->sendDefaultPii ? $request['url'] : explode('?', $request['url'], 2)[0];
            $out['url'] = Bytes::truncate($url, 1024);
            if ($this->o->sendDefaultPii && \is_string($request['query'] ?? null)) {
                $out['query'] = Bytes::truncate($request['query'], 1024);
            }
        }
        if (\is_array($request['headers'] ?? null)) {
            $headers = [];
            foreach ($request['headers'] as $key => $value) {
                $name = strtolower((string) $key);
                $value = Input::header($value);
                if (\in_array($name, self::NEVER_HEADERS, true) || $value === null) {
                    continue;
                }
                if (!$this->o->sendDefaultPii && !\in_array($name, self::SAFE_HEADERS, true)) {
                    continue;
                }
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
            transport: $this->o->transport,
            logger: $this->logger,
            host: $this->o->host,
            key: $this->o->key,
            maxQueueSize: $this->o->maxQueueSize,
            maxPendingErrors: self::PENDING_ERRORS,
            maxQueueBytes: self::QUEUE_BYTES,
            maxPendingErrorBytes: self::ERROR_QUEUE_BYTES,
            gzip: $this->o->gzip,
            requestTimeoutMs: $this->o->requestTimeoutMs,
            onBilling: $onError === null ? null : static function () use ($onError): void {
                $onError(new \RuntimeException('tasalio: the monthly cap was reached; sending is paused'));
            },
            resource: $this->resource,
        );
    }

    /** A child of `pcntl_fork()` starts with an empty queue of its own; the parent sends what it held. */
    private function forked(): void
    {
        $pid = (int) getmypid();
        if ($pid !== $this->pid) {
            $this->pid = $pid;
            $this->dispatcher = $this->newDispatcher();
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
            || (microtime(true) - $this->lastFlush) * 1000 >= $this->o->flushIntervalMs;
        if ($due) {
            $this->lastFlush = microtime(true);
            $this->dispatcher->flush($this->deadline());
        }
    }

    private function deadline(mixed $timeoutMs = null): float
    {
        $ms = \is_int($timeoutMs) && $timeoutMs > 0 ? $timeoutMs : $this->o->shutdownTimeoutMs;

        return microtime(true) + $ms / 1000;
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

    private function timestampFor(mixed $value, string $name): ?string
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
            $this->drop('invalid', 'event');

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

    /** A hook may have added anything. Its output meets the same limits the SDK's own did. */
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
            $event['payload'] = $this->capProperties($name, $this->normalizer->normalize($event['payload']), $context);
        }

        return $event;
    }

    private function renormalizeError(mixed $event): mixed
    {
        if (!\is_array($event)) {
            return $event;
        }
        if (\is_array($event['context'] ?? null)) {
            $event['context'] = $this->normalizer->normalize($event['context']);
        }
        if (\is_array($event['tags'] ?? null)) {
            $event['tags'] = Normalizer::tags($event['tags']);
        }

        return $event;
    }

    /**
     * Not given (null), given and usable (the id), or given and unusable (false): three different things.
     *
     * @param array<array-key, mixed>        $options
     * @param callable(mixed): (string|null) $validate
     */
    private static function override(array $options, string $key, callable $validate): string|false|null
    {
        if (!isset($options[$key])) {
            return null;
        }

        return $validate($options[$key]) ?? false;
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
