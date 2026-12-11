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

    /** Where the release is found when none is given, in order (spec section 23): the host, then CI, then the generic names. */
    private const RELEASE_ENV = [
        'TASALIO_RELEASE',
        'VERCEL_GIT_COMMIT_SHA', 'CF_PAGES_COMMIT_SHA', 'RENDER_GIT_COMMIT', 'RAILWAY_GIT_COMMIT_SHA', 'HEROKU_SLUG_COMMIT', 'HEROKU_BUILD_COMMIT',
        'SOURCE_VERSION', 'KAMAL_VERSION', 'FORGE_DEPLOY_COMMIT', 'LARAVEL_CLOUD_DEPLOY_UUID', 'VAPOR_COMMIT_HASH',
        'GITHUB_PR_HEAD_SHA', 'GITHUB_SHA', 'CI_MERGE_REQUEST_SOURCE_BRANCH_SHA', 'CI_COMMIT_SHA', 'BITBUCKET_COMMIT', 'CIRCLE_SHA1',
        'BUILD_SOURCEVERSION', 'CODEBUILD_RESOLVED_SOURCE_VERSION', 'AWS_COMMIT_ID', 'BUILDKITE_COMMIT', 'DRONE_COMMIT_SHA', 'SEMAPHORE_GIT_SHA',
        'CIRRUS_CHANGE_IN_REPO', 'CM_COMMIT', 'GIT_CLONE_COMMIT_HASH', 'TRAVIS_PULL_REQUEST_SHA', 'COMMIT_REF',
        'GIT_COMMIT', 'BUILD_VCS_NUMBER',
    ];

    /** Environments a heartbeat does not check in from unless `heartbeats` says so. */
    private const LOCAL_ENVIRONMENTS = ['development', 'dev', 'local', 'test', 'testing'];

    private const KNOWN = [
        'key', 'host', 'enabled', 'debug', 'release', 'environment', 'service', 'errors', 'events', 'logs', 'traces',
        'errorSampleRate', 'eventSampleRate', 'tracesSampleRate', 'flushAt', 'flushIntervalMs', 'maxQueueSize', 'maxQueueBytes', 'maxBatchSize',
        'requestTimeoutMs', 'shutdownTimeoutMs', 'handleSignals', 'sendDefaultPii', 'redactedKeys', 'redactValues', 'redactEnvValues',
        'requestHeaders', 'sourceContextLines', 'logLevel', 'maxLogsPerSecond', 'heartbeats', 'ignoreErrors', 'beforeSend', 'beforeTrack',
        'beforeBreadcrumb', 'beforeSendLog', 'beforeSendSpan', 'tracePropagationTargets', 'logger',
        'serverName', 'initialScope', 'gzip', 'autoFlush', 'maxBreadcrumbs', 'maxErrorsPerMinute', 'maxEventsPerMinute', 'dedupe',
        'attachStacktrace', 'projectRoot', 'contextLines', 'onError', 'transport', 'captureErrors', 'previousHandlerLevels',
        'userResolver', 'shouldCapture', 'proxy', 'caBundle', 'clock',
    ];

    /**
     * @param array{userId: string|null, deviceId: string|null, sessionId: string|null, tags: array<string, string>, context: array<string, mixed>} $initialScope
     * @param list<string>                                                                                                                          $ignoreErrors
     * @param list<string>                                                                                                                          $redactedKeys
     * @param list<string>                                                                                                                          $redactValues            the app's literals, its secret environment values and the key itself
     * @param list<string>                                                                                                                          $requestHeaders          lowercased
     * @param int|null                                                                                                                              $logLevel                the lowest severity number sent, or null for none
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
        public readonly int $maxQueueBytes,
        public readonly int $maxBatchSize,
        public readonly int $requestTimeoutMs,
        public readonly int $shutdownTimeoutMs,
        public readonly bool $handleSignals,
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
        public readonly array $redactValues,
        public readonly array $requestHeaders,
        public readonly ?int $logLevel,
        public readonly int $maxLogsPerSecond,
        public readonly bool $heartbeats,
        /** `heartbeats: 'all'`: scheduler hooks check in every scheduled job, not only the ones given a handle */
        public readonly bool $everyScheduledJob,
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
        public readonly Clock $clock,
        public readonly ?string $inert,
    ) {
    }

    /**
     * @param array<string, mixed>                    $options
     * @param (callable(string): (string|false))|null $env         reads an environment variable
     * @param array<array-key, mixed>|null            $environment every environment variable, for `redactEnvValues`
     */
    public static function resolve(array $options, Logger $logger, ?callable $env = null, ?array $environment = null): self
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

        $clampInt = static function (string $name, int $min, int $max, int $fallback, string $envName = '') use ($options, $logger, $read): int {
            $value = $options[$name] ?? null;
            if ($value === null && $envName !== '' && is_numeric($read($envName))) {
                $value = (float) $read($envName);
            }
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
        $key = $text('key', 'TASALIO_KEY');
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
        $maxQueueSize = $clampInt('maxQueueSize', 1, 100_000, 10_000);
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
            if ($release !== '') {
                break;
            }
            $found = $name === 'GITHUB_PR_HEAD_SHA' ? self::pullRequestHead($read) : $read($name);
            // A template nothing expanded, `$NAME` or `${NAME}`, or the variable's own name, is not a release.
            $release = preg_match('/^\$\{?\w+\}?$/', $found) === 1 || $found === $name ? '' : $found;
        }

        $environmentName = $text('environment', 'TASALIO_ENVIRONMENT') ?: 'production';
        $deployed = !\in_array(strtolower($environmentName), self::LOCAL_ENVIRONMENTS, true);
        $heartbeats = $options['heartbeats'] ?? null;
        $everyScheduledJob = strtolower(trim(\is_string($heartbeats) ? $heartbeats : ($heartbeats === null ? $read('TASALIO_HEARTBEATS') : ''))) === 'all';
        $redactedKeys = [];
        foreach ($strings('redactedKeys') as $entry) {
            if (preg_match('/^\/.*\/[a-zA-Z]*$/s', $entry) === 1 && !Redactor::isPattern($entry)) {
                $logger->warn('a redactedKeys pattern does not compile and was ignored');
                continue;
            }
            $redactedKeys[] = $entry;
        }
        $redactValues = [...$strings('redactValues'), $key];
        if ($bool('redactEnvValues', true)) {
            $environment ??= (\is_array($all = self::call('getenv')) ? $all : []) + $_ENV;
            array_push($redactValues, ...(new Redactor($redactedKeys))->secretsOf($environment));
        }
        $logLevel = strtolower($text('logLevel', 'TASALIO_LOG_LEVEL')) ?: 'info';
        if ($logLevel !== 'off' && !isset(LogRecord::SEVERITY[$logLevel])) {
            $logger->warn('logLevel must be a log level or "off"; using info');
            $logLevel = 'info';
        }
        $clock = $options['clock'] ?? null;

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
            logs: $logs,
            traces: $traces,
            release: $release,
            environment: $environmentName,
            service: self::service($text('service', 'TASALIO_SERVICE'), $read('OTEL_SERVICE_NAME')),
            serverName: $text('serverName'),
            initialScope: self::initialScope($options['initialScope'] ?? null, $logger),
            flushAt: $flushAt,
            flushIntervalMs: $clampInt('flushIntervalMs', 100, 3_600_000, 5_000),
            maxQueueSize: $maxQueueSize,
            maxQueueBytes: $clampInt('maxQueueBytes', 1024, 1 << 30, 16 * 1024 * 1024),
            maxBatchSize: $clampInt('maxBatchSize', 1, Limits::MAX_BATCH_ITEMS, Limits::MAX_BATCH_ITEMS),
            requestTimeoutMs: $clampInt('requestTimeoutMs', 100, 60_000, 10_000),
            shutdownTimeoutMs: $clampInt('shutdownTimeoutMs', 100, 60_000, 2_000),
            handleSignals: $bool('handleSignals', true, 'TASALIO_HANDLE_SIGNALS'),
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
            redactedKeys: $redactedKeys,
            redactValues: array_values(array_unique($redactValues)),
            requestHeaders: array_map(strtolower(...), $strings('requestHeaders')),
            logLevel: $logLevel === 'off' ? null : LogRecord::SEVERITY[$logLevel],
            maxLogsPerSecond: $clampInt('maxLogsPerSecond', 0, 1_000_000, 1000, 'TASALIO_MAX_LOGS_PER_SECOND'),
            // `all` keeps the default, so development still sends nothing: only an explicit true overrides it.
            heartbeats: $everyScheduledJob ? $deployed : $bool('heartbeats', $deployed, 'TASALIO_HEARTBEATS'),
            everyScheduledJob: $everyScheduledJob,
            tracePropagationTargets: array_values(array_filter(array_map(trim(...), $strings('tracePropagationTargets')), static fn (string $t): bool => $t !== '')),
            attachStacktrace: $bool('attachStacktrace', false),
            projectRoot: $text('projectRoot') !== '' ? rtrim($text('projectRoot'), '/\\') : self::projectRoot(),
            contextLines: $clampInt(isset($options['sourceContextLines']) ? 'sourceContextLines' : 'contextLines', 0, 20, 5),
            beforeSend: $hooks('beforeSend'),
            beforeTrack: $hooks('beforeTrack'),
            beforeBreadcrumb: $hooks('beforeBreadcrumb'),
            beforeSendLog: $hooks('beforeSendLog'),
            beforeSendSpan: $hooks('beforeSendSpan'),
            onError: $closure('onError'),
            userResolver: $closure('userResolver'),
            shouldCapture: $closure('shouldCapture'),
            transport: $transport ?? new CurlTransport($text('proxy', 'TASALIO_PROXY') ?: null, $text('caBundle') ?: null),
            clock: $clock instanceof Clock ? $clock : new Clock(),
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
            maxQueueSize: 10_000,
            maxQueueBytes: 16 * 1024 * 1024,
            maxBatchSize: Limits::MAX_BATCH_ITEMS,
            requestTimeoutMs: 10_000,
            shutdownTimeoutMs: 2_000,
            handleSignals: false,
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
            redactValues: [],
            requestHeaders: [],
            logLevel: null,
            maxLogsPerSecond: 0,
            heartbeats: false,
            everyScheduledJob: false,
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
            clock: new Clock(),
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
