<?php

declare(strict_types=1);

namespace Tasalio\Internal;

use Tasalio\Transport\CurlTransport;
use Tasalio\Transport\Transport;

/**
 * The client's options, resolved once: defaults applied, numbers clamped, unknown keys and bad
 * values reported. Names and defaults are the spec's (section 1).
 *
 * @internal
 */
final class Options
{
    public const DEFAULT_HOST = 'https://in.tasalio.com';

    /** Where the release is found when none is given, in order (spec section 23). */
    private const RELEASE_ENV = [
        'TASALIO_RELEASE', 'VERCEL_GIT_COMMIT_SHA', 'CF_PAGES_COMMIT_SHA', 'RENDER_GIT_COMMIT', 'RAILWAY_GIT_COMMIT_SHA',
        'HEROKU_SLUG_COMMIT', 'GITHUB_PR_HEAD_SHA', 'GITHUB_SHA', 'CI_COMMIT_SHA', 'FORGE_DEPLOY_COMMIT', 'VAPOR_COMMIT_HASH',
        'LARAVEL_CLOUD_DEPLOY_UUID', 'SOURCE_VERSION', 'GIT_COMMIT', 'AWS_LAMBDA_FUNCTION_VERSION',
    ];

    private const KNOWN = [
        'key', 'writeKey', 'host', 'enabled', 'debug', 'release', 'environment', 'service', 'errors', 'events', 'logs', 'traces',
        'errorSampleRate', 'eventSampleRate', 'tracesSampleRate', 'flushAt', 'flushIntervalMs', 'maxQueueSize', 'requestTimeoutMs',
        'shutdownTimeoutMs', 'sendDefaultPii', 'redactedKeys', 'ignoreErrors', 'beforeSend', 'beforeTrack', 'beforeBreadcrumb',
        'beforeSendLog', 'beforeSendSpan', 'tracePropagationTargets', 'logger',
        'serverName', 'initialScope', 'gzip', 'autoFlush', 'maxBreadcrumbs', 'maxErrorsPerMinute', 'maxEventsPerMinute', 'dedupe',
        'attachStacktrace', 'projectRoot', 'contextLines', 'onError', 'transport', 'captureErrors', 'previousHandlerLevels',
        'userResolver', 'shouldCapture',
    ];

    /**
     * @param array{userId: string|null, deviceId: string|null, sessionId: string|null, tags: array<string, string>, context: array<string, mixed>} $initialScope
     * @param list<string>                                                                                                                          $ignoreErrors
     * @param list<string>                                                                                                                          $redactedKeys
     * @param list<string>                                                                                                                          $tracePropagationTargets
     * @param list<callable>                                                                                                                        $beforeSend
     * @param list<callable>                                                                                                                        $beforeTrack
     * @param list<callable>                                                                                                                        $beforeBreadcrumb
     * @param list<callable>                                                                                                                        $beforeSendLog
     * @param list<callable>                                                                                                                        $beforeSendSpan
     * @param string|null                                                                                                                           $inert                   why the client will not send, when it will not
     */
    private function __construct(
        public readonly string $key,
        public readonly bool $secretKey,
        public readonly string $host,
        public readonly bool $events,
        public readonly bool $errors,
        public readonly bool $logs,
        public readonly bool $traces,
        public readonly string $release,
        public readonly string $environment,
        public readonly string $service,
        public readonly string $serverName,
        public readonly array $initialScope,
        public readonly int $flushAt,
        public readonly int $flushIntervalMs,
        public readonly int $maxQueueSize,
        public readonly int $requestTimeoutMs,
        public readonly int $shutdownTimeoutMs,
        public readonly bool $gzip,
        public readonly bool $autoFlush,
        public readonly bool $captureErrors,
        public readonly ?int $previousHandlerLevels,
        public readonly int $maxBreadcrumbs,
        public readonly float $eventSampleRate,
        public readonly float $errorSampleRate,
        public readonly float $tracesSampleRate,
        public readonly int $maxErrorsPerMinute,
        public readonly int $maxEventsPerMinute,
        public readonly bool $dedupe,
        public readonly array $ignoreErrors,
        public readonly bool $sendDefaultPii,
        public readonly array $redactedKeys,
        public readonly array $tracePropagationTargets,
        public readonly bool $attachStacktrace,
        public readonly string $projectRoot,
        public readonly int $contextLines,
        public readonly array $beforeSend,
        public readonly array $beforeTrack,
        public readonly array $beforeBreadcrumb,
        public readonly array $beforeSendLog,
        public readonly array $beforeSendSpan,
        public readonly ?\Closure $onError,
        public readonly ?\Closure $userResolver,
        public readonly ?\Closure $shouldCapture,
        public readonly Transport $transport,
        public readonly ?string $inert,
    ) {
    }

    /**
     * @param array<string, mixed>                    $options
     * @param (callable(string): (string|false))|null $env     reads an environment variable
     */
    public static function resolve(array $options, Logger $logger, ?callable $env = null): self
    {
        $env ??= static fn (string $name): string|false => self::string(self::call('getenv', $name)) ?? false;
        $read = static function (string $name) use ($env): string {
            $value = $env($name);

            return \is_string($value) ? trim($value) : '';
        };

        foreach (array_keys($options) as $key) {
            if (!\in_array($key, self::KNOWN, true)) {
                $logger->warn("unknown option \"{$key}\" was ignored");
            }
        }

        $clampInt = static function (string $name, int $min, int $max, int $fallback) use ($options, $logger): int {
            $value = $options[$name] ?? null;
            if ($value === null) {
                return $fallback;
            }
            if (!\is_int($value) && !(\is_float($value) && is_finite($value))) {
                $logger->warn("{$name} must be a number; using {$fallback}");

                return $fallback;
            }
            $value = (int) round($value);
            if ($value < $min || $value > $max) {
                $clamped = min($max, max($min, $value));
                $logger->warn("{$name} {$value} is outside {$min} to {$max}; using {$clamped}");

                return $clamped;
            }

            return $value;
        };
        $clampRate = static function (string $name, string $envName = '') use ($options, $logger, $read): float {
            $value = $options[$name] ?? null;
            if ($value === null && $envName !== '' && is_numeric($read($envName))) {
                $value = (float) $read($envName);
            }
            if ($value === null) {
                return 1.0;
            }
            if (!\is_int($value) && !\is_float($value)) {
                $logger->warn("{$name} must be a number between 0 and 1; using 1");

                return 1.0;
            }

            return (float) min(1, max(0, $value));
        };
        $bool = static function (string $name, bool $fallback, string $envName = '') use ($options, $read): bool {
            if (\is_bool($options[$name] ?? null)) {
                return $options[$name];
            }
            $fromEnv = $envName === '' ? '' : strtolower($read($envName));

            return match ($fromEnv) {
                'true', '1', 'yes', 'on' => true,
                'false', '0', 'no', 'off' => false,
                default => $fallback,
            };
        };
        $text = static fn (string $name, string $envName = ''): string => \is_string($options[$name] ?? null) && trim($options[$name]) !== ''
            ? trim($options[$name])
            : ($envName === '' ? '' : $read($envName));
        $strings = static function (string $name) use ($options, $logger): array {
            $value = $options[$name] ?? null;
            if ($value === null) {
                return [];
            }
            if (!\is_array($value)) {
                $logger->warn("{$name} must be a list of strings; ignored");

                return [];
            }

            return array_values(array_map(static fn (bool|float|int|string $v): string => (string) $v, array_filter($value, \is_scalar(...))));
        };
        $hooks = static fn (string $name): array => Hooks::listOf($options[$name] ?? null, static function (int $index) use ($name, $logger): void {
            $logger->warn("{$name}[{$index}] is not callable and was dropped");
        });
        $closure = static function (string $name) use ($options, $logger): ?\Closure {
            $value = $options[$name] ?? null;
            if ($value !== null && !\is_callable($value)) {
                $logger->warn("{$name} must be callable; ignored");
            }

            return \is_callable($value) ? \Closure::fromCallable($value) : null;
        };

        $enabled = $bool('enabled', true, 'TASALIO_ENABLED');
        $key = $text('key');
        if ($key === '') {
            $key = $text('writeKey', 'TASALIO_KEY');
        }
        $public = str_starts_with($key, 'tsl_pk_');
        if ($key !== '' && !$public && !str_starts_with($key, 'tsl_sk_')) {
            $logger->warn('the key does not look like a Tasalio key (tsl_sk_… or tsl_pk_…)');
        }

        $inert = $enabled ? null : 'enabled is false';
        // Switched off on purpose needs no key. Meant to send without one is a deployment mistake,
        // said once, as an error, where someone is looking, and never thrown.
        $keyless = $key === '' && $enabled;
        if ($keyless) {
            $logger->error('no key: pass ["key" => ...] or set TASALIO_KEY. Nothing will be sent');
            $inert = 'no key';
        }
        $logs = $bool('logs', true);
        $traces = $bool('traces', true);
        if ($inert === null && $public && ($logs || $traces)) {
            $logger->warn('logs and traces need the secret key (tsl_sk_…); with a public key only errors and events are sent');
        }

        $flushAt = $clampInt('flushAt', 1, 1000, 100);
        $maxQueueSize = $clampInt('maxQueueSize', 1, 100_000, 1000);
        if ($maxQueueSize < $flushAt) {
            $logger->warn("maxQueueSize {$maxQueueSize} is below flushAt {$flushAt}; raised to match");
            $maxQueueSize = $flushAt;
        }

        $host = rtrim($text('host', 'TASALIO_HOST'), '/');
        if ($host === '') {
            $host = self::DEFAULT_HOST;
        } elseif (preg_match('#^https?://#i', $host) !== 1) {
            $logger->warn("host \"{$host}\" is not an http(s) URL; using ".self::DEFAULT_HOST);
            $host = self::DEFAULT_HOST;
        }

        $release = $text('release');
        foreach (self::RELEASE_ENV as $name) {
            $release = $release !== '' ? $release : ($name === 'GITHUB_PR_HEAD_SHA' ? self::pullRequestHead($read) : $read($name));
        }

        $transport = $options['transport'] ?? null;
        if ($transport !== null && !$transport instanceof Transport) {
            $logger->warn('transport must implement '.Transport::class.'; using cURL');
            $transport = null;
        }
        if ($transport === null && !\function_exists('curl_init')) {
            $logger->error('ext-curl is not loaded, so nothing can be sent; install it or pass a transport');
            $inert ??= 'ext-curl is not loaded';
        }

        $previousHandlerLevels = $options['previousHandlerLevels'] ?? null;
        if ($previousHandlerLevels !== null && !\is_int($previousHandlerLevels)) {
            $logger->warn('previousHandlerLevels must be an error level mask such as E_ALL; ignored');
            $previousHandlerLevels = null;
        }

        $resolved = new self(
            key: $key,
            secretKey: !$public,
            host: $host,
            events: $bool('events', true),
            errors: $bool('errors', true),
            logs: $logs && !$public,
            traces: $traces && !$public,
            release: $release,
            environment: $text('environment', 'TASALIO_ENVIRONMENT') ?: 'production',
            service: self::service($text('service', 'TASALIO_SERVICE'), $read('OTEL_SERVICE_NAME')),
            serverName: $text('serverName') ?: (self::string(self::call('gethostname')) ?? ''),
            initialScope: self::initialScope($options['initialScope'] ?? null, $logger),
            flushAt: $flushAt,
            flushIntervalMs: $clampInt('flushIntervalMs', 100, 3_600_000, 5_000),
            maxQueueSize: $maxQueueSize,
            requestTimeoutMs: $clampInt('requestTimeoutMs', 100, 60_000, 10_000),
            shutdownTimeoutMs: $clampInt('shutdownTimeoutMs', 100, 60_000, 2_000),
            gzip: $bool('gzip', true),
            autoFlush: $bool('autoFlush', true),
            captureErrors: $bool('captureErrors', false),
            previousHandlerLevels: $previousHandlerLevels,
            maxBreadcrumbs: $clampInt('maxBreadcrumbs', 0, Limits::MAX_BREADCRUMBS, Limits::MAX_BREADCRUMBS),
            eventSampleRate: $clampRate('eventSampleRate'),
            errorSampleRate: $clampRate('errorSampleRate'),
            tracesSampleRate: $clampRate('tracesSampleRate', 'TASALIO_TRACES_SAMPLE_RATE'),
            maxErrorsPerMinute: $clampInt('maxErrorsPerMinute', 1, 10_000, 100),
            maxEventsPerMinute: $clampInt('maxEventsPerMinute', 1, 600_000, 6000),
            dedupe: $bool('dedupe', true),
            ignoreErrors: $strings('ignoreErrors'),
            sendDefaultPii: $bool('sendDefaultPii', false),
            redactedKeys: $strings('redactedKeys'),
            tracePropagationTargets: $strings('tracePropagationTargets'),
            attachStacktrace: $bool('attachStacktrace', false),
            projectRoot: $text('projectRoot') !== '' ? rtrim($text('projectRoot'), '/\\') : self::projectRoot(),
            contextLines: $clampInt('contextLines', 0, 20, 5),
            beforeSend: $hooks('beforeSend'),
            beforeTrack: $hooks('beforeTrack'),
            beforeBreadcrumb: $hooks('beforeBreadcrumb'),
            beforeSendLog: $hooks('beforeSendLog'),
            beforeSendSpan: $hooks('beforeSendSpan'),
            onError: $closure('onError'),
            userResolver: $closure('userResolver'),
            shouldCapture: $closure('shouldCapture'),
            transport: $transport ?? new CurlTransport(),
            inert: $inert,
        );

        // Switched off on purpose is a decision, not a problem: only debug output mentions it.
        if ($inert !== null && !$keyless) {
            $logger->debug("inert: {$inert}");
        }

        return $resolved;
    }

    /**
     * The options of a client that does nothing, built from constants alone: what the constructor
     * falls back to when the real options could not be resolved, so it has no way to fail itself.
     */
    public static function inert(string $reason): self
    {
        return new self(
            key: '',
            secretKey: false,
            host: self::DEFAULT_HOST,
            events: false,
            errors: false,
            logs: false,
            traces: false,
            release: '',
            environment: 'production',
            service: 'php',
            serverName: '',
            initialScope: ['userId' => null, 'deviceId' => null, 'sessionId' => null, 'tags' => [], 'context' => []],
            flushAt: 100,
            flushIntervalMs: 5_000,
            maxQueueSize: 1000,
            requestTimeoutMs: 10_000,
            shutdownTimeoutMs: 2_000,
            gzip: false,
            autoFlush: false,
            captureErrors: false,
            previousHandlerLevels: null,
            maxBreadcrumbs: Limits::MAX_BREADCRUMBS,
            eventSampleRate: 1.0,
            errorSampleRate: 1.0,
            tracesSampleRate: 1.0,
            maxErrorsPerMinute: 100,
            maxEventsPerMinute: 6000,
            dedupe: true,
            ignoreErrors: [],
            sendDefaultPii: false,
            redactedKeys: [],
            tracePropagationTargets: [],
            attachStacktrace: false,
            projectRoot: '',
            contextLines: 0,
            beforeSend: [],
            beforeTrack: [],
            beforeBreadcrumb: [],
            beforeSendLog: [],
            beforeSendSpan: [],
            onError: null,
            userResolver: null,
            shouldCapture: null,
            transport: new CurlTransport(),
            inert: $reason,
        );
    }

    /**
     * An identity here applies to the root scope only. A fresh scope and reset() never bring it back.
     *
     * @return array{userId: string|null, deviceId: string|null, sessionId: string|null, tags: array<string, string>, context: array<string, mixed>}
     */
    private static function initialScope(mixed $value, Logger $logger): array
    {
        $scope = \is_array($value) ? $value : [];
        $id = static function (string $name, callable $validate) use ($scope, $logger): ?string {
            if (!isset($scope[$name])) {
                return null;
            }
            $valid = $validate($scope[$name]);
            if ($valid === null) {
                $logger->warn("initialScope.{$name} is not a usable id and was ignored");
            }

            return \is_string($valid) ? $valid : null;
        };
        $tags = [];
        foreach (Input::map($scope['tags'] ?? null) ?? [] as $key => $tag) {
            if (\is_scalar($tag)) {
                $tags[$key] = (string) $tag;
            }
        }

        return [
            'userId' => $id('userId', Ids::validUserId(...)),
            'deviceId' => $id('deviceId', Ids::pickId(...)),
            'sessionId' => $id('sessionId', Ids::pickId(...)),
            'tags' => $tags,
            'context' => Input::map($scope['context'] ?? null) ?? [],
        ];
    }

    /** The Composer project the SDK is installed in, or the working directory. */
    /**
     * On a GitHub Actions pull request, `GITHUB_SHA` is a merge commit nobody deployed.
     *
     * @param callable(string): string $read
     */
    private static function pullRequestHead(callable $read): string
    {
        if (!str_starts_with($read('GITHUB_EVENT_NAME'), 'pull_request') || !is_file($read('GITHUB_EVENT_PATH'))) {
            return '';
        }
        $event = json_decode((string) @file_get_contents($read('GITHUB_EVENT_PATH')), true);
        $sha = \is_array($event) && \is_array($event['pull_request'] ?? null) && \is_array($event['pull_request']['head'] ?? null) ? ($event['pull_request']['head']['sha'] ?? '') : '';

        return \is_string($sha) ? $sha : '';
    }

    private static function projectRoot(): string
    {
        try {
            if (class_exists(\Composer\InstalledVersions::class)) {
                $real = self::string(self::call('realpath', \Composer\InstalledVersions::getRootPackage()['install_path']));
                if ($real !== null) {
                    return $real;
                }
            }
        } catch (\Throwable) {
            // Composer's own data is missing or not what it should be; the working directory will do.
        }

        return self::string(self::call('getcwd')) ?? '';
    }

    /** What the application calls itself, else its Composer package, else `php`. */
    private static function service(string ...$names): string
    {
        foreach ($names as $name) {
            if ($name !== '') {
                return $name;
            }
        }
        try {
            if (class_exists(\Composer\InstalledVersions::class)) {
                $name = \Composer\InstalledVersions::getRootPackage()['name'];

                return $name === '__root__' || $name === '' ? 'php' : $name;
            }
        } catch (\Throwable) {
            // Composer's own data is missing or not what it should be.
        }

        return 'php';
    }

    /**
     * A function the host may have switched off. One named in `disable_functions` does not exist in
     * PHP 8, and calling it is an Error rather than a warning, so it is looked for first. `@`,
     * because several of these warn under `open_basedir`.
     */
    private static function call(string $function, mixed ...$args): mixed
    {
        if (!\function_exists($function)) {
            return null;
        }
        try {
            return @$function(...$args);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function string(mixed $value): ?string
    {
        return \is_string($value) ? $value : null;
    }
}
