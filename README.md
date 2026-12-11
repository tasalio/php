<!-- tasalio:header -->
<p align="center">
  <a href="https://tasalio.com" target="_blank">
    <picture>
      <source srcset="https://raw.githubusercontent.com/tasalio/spec/main/readme/assets/logo-white.svg" media="(prefers-color-scheme: dark)" />
      <img src="https://raw.githubusercontent.com/tasalio/spec/main/readme/assets/logo.svg" alt="Tasalio" width="260" />
    </picture>
  </a>
</p>
<p align="center">Your whole product, run from your coding agent.</p>
<p align="center">
  <a href="https://github.com/tasalio/php/actions/workflows/ci.yml"><img src="https://github.com/tasalio/php/actions/workflows/ci.yml/badge.svg" alt="CI" /></a>
  <a href="https://github.com/tasalio/php/blob/main/LICENSE"><img src="https://img.shields.io/badge/license-MIT-0E9F5B" alt="MIT licence" /></a>
</p>

# What's Tasalio?

Tasalio is error tracking, session replay, logs, traces, product and web analytics, and uptime checks in one place, built for your coding agent to read and act on. Claude Code, Cursor or Codex connects to the [Tasalio MCP server](https://tasalio.com/docs/mcp), reads the errors, sessions, logs, traces and events of the same users, and writes the fix. After the release, Tasalio checks whether the error came back. Hosted in Gravelines, France.

<p align="center">
  <img src="https://raw.githubusercontent.com/tasalio/spec/main/readme/assets/errors.png" width="270" alt="An error with the line that broke" />
  <img src="https://raw.githubusercontent.com/tasalio/spec/main/readme/assets/logs.png" width="270" alt="Logs" />
  <img src="https://raw.githubusercontent.com/tasalio/spec/main/readme/assets/traces.png" width="270" alt="Traces" />
  <img src="https://raw.githubusercontent.com/tasalio/spec/main/readme/assets/web-analytics.png" width="270" alt="Web analytics" />
  <img src="https://raw.githubusercontent.com/tasalio/spec/main/readme/assets/overview.png" width="270" alt="A project at a glance" />
</p>

## Official Tasalio SDKs

- [JavaScript](https://github.com/tasalio/js): browser, React, Vue, Angular, Node.js, Next.js, Nuxt, SvelteKit, Astro, TanStack Start, React Router, Bun, Deno, Cloudflare Workers
- [React Native and Expo](https://github.com/tasalio/js/tree/main/packages/react-native): iOS, Android and the web
- [PHP](https://github.com/tasalio/php): Laravel, Symfony, plain PHP
- [Python](https://github.com/tasalio/python): Django, FastAPI, Flask, Celery
- [Ruby](https://github.com/tasalio/ruby): Rails, Sidekiq, Sinatra
- [Go](https://github.com/tasalio/go): net/http, Chi, Gin, Echo, Fiber
- [Rust](https://github.com/tasalio/rust): Axum, Actix, tower, tracing
- [Flutter](https://github.com/tasalio/flutter): iOS, Android, web and desktop
- [CLI and bundler plugins](https://github.com/tasalio/cli): Vite, webpack, Rollup, esbuild, Rspack, Turbopack, Metro
- [Coding agents](https://github.com/tasalio/agent): Claude Code, Cursor, Codex

# Official Tasalio SDK for PHP, Laravel and Symfony
<!-- /tasalio:header -->

Tasalio for PHP, Laravel and Symfony: errors, product events, logs, traces and heartbeats, tied to the signed-in user and the visitor's browser session.

```bash
composer require tasalio/php
```

PHP 8.2 or later. No runtime dependencies beyond `ext-curl` and `ext-json`.

The **secret key** (`tsl_sk_…`) sends everything. A public key (`tsl_pk_…`) sends errors and events only; logs and spans need the secret key, and the SDK says so once.

## Laravel (12, 13)

```bash
php artisan tasalio:install --key=tsl_sk_…
php artisan tasalio:test
```

`tasalio:install` writes `TASALIO_KEY` to `.env` and adds the `tasalio` channel to `LOG_STACK`. The service provider is discovered on its own. Out of the box:

- Exceptions Laravel reports go to Tasalio, with the request, the route and the signed-in user (session, Sanctum or Passport), read when the error happens.
- Every request, queued job, command and scheduled task is a span; queries, `Http::` calls, mail and notifications are spans inside it, never with an address. A job that fails or times out ends as a failed span. A job continues the trace and identity of the request that queued it, through Laravel's Context.
- `Log::…` lines go out with the user and the trace when `tasalio` is in the log stack. `Log::error('…', ['exception' => $e])` is also reported as an error, once.
- Livewire updates are named after their component and method.
- `->tasalioMonitor()` on a scheduled task checks each run in to a heartbeat named after the task (or `->tasalioMonitor('nightly-reports')`), created from the task's own schedule and time zone. A failed run sends its exit code and the end of its output. `TASALIO_HEARTBEATS=all` checks in every scheduled task, each named after itself.
- `$dontFlash` names on the exception handler are redacted keys.
- Laravel Boost picks up the guideline and skill in `resources/boost`.

```php
use Tasalio\Laravel\Tasalio;

Tasalio::track('invoice_sent', ['amount' => $invoice->total]);
Tasalio::captureException($e);
Tasalio::startSpan('price cart', fn () => $pricing->total($cart));
```

Configuration lives in `config/tasalio.php` (`php artisan vendor:publish --tag=tasalio-config`). Each integration can be turned off there. Nothing is sent in the `testing` environment unless `TASALIO_ENABLED=true`.

## Symfony (6.4, 7.4, 8)

```php
// config/bundles.php
Tasalio\Symfony\TasalioBundle::class => ['all' => true],
```

```yaml
# config/packages/tasalio.yaml
tasalio:
    key: '%env(default::TASALIO_KEY)%'
```

`php bin/console tasalio:test` checks the setup. Out of the box:

- Kernel and console exceptions are reported (4xx HTTP exceptions are not), with the user from the security token, read when the error happens.
- Every request, command and Messenger message is a span; `HttpClient` calls, DBAL 3 and 4 queries and mail sent now (not queued) are spans inside it, never with an address. A message carries the trace and identity of whoever dispatched it on a `TasalioStamp`.
- Monolog sends to Tasalio through the `tasalio.monolog_handler` service, added to Monolog's handlers on its own (`log_level: false` turns that off).
- `heartbeats: { App\Message\SendReports: nightly-reports }` checks each Scheduler run of that message in to that heartbeat, created from the trigger's schedule. `~` names it after the class. `TASALIO_HEARTBEATS=all` checks in every Scheduler message, by its class name.
- The form login's `password_parameter` is a redacted key.

```php
public function __construct(private Tasalio\Client $tasalio) {}
```

The recipe in `recipe/` is the Flex recipe for `symfony/recipes-contrib`.

## Plain PHP

```php
$tasalio = new Tasalio\Client(['key' => getenv('TASALIO_KEY')]);
$tasalio->registerHandlers();                 // uncaught exceptions and fatal errors

$tasalio->scopeFromRequest($_SERVER);         // continue the browser's device, session and trace
$tasalio->identify($user->id, ['plan' => 'pro']);
$tasalio->track('order_created', ['total' => 42]);
$tasalio->logger()->info('cart loaded', ['items' => 3]);
$tasalio->withHeartbeat('nightly-sync', fn () => sync(), ['monitor' => ['schedule' => '0 3 * * *']]);
```

Nothing is sent while a web request runs: what was captured goes out after the response, from the framework's terminate step or at shutdown after `fastcgi_finish_request()`. CLI scripts and workers send once `flushAt` records or `flushIntervalMs` have built up. `flush()` sends now, and tries again at once what the SDK's own backoff holds back, though never inside a wait the server asked for; `close()` sends and stops. Both are bounded by `shutdownTimeoutMs`.

A server-rendered page continues its request's trace in the browser: put `<?= $tasalio->traceMeta() ?>` in its `<head>`, or `@tasalioMeta` in Blade, or `{{ tasalio_meta() }}` in Twig.

Sign-out: call `$tasalio->reset()` so the next events are not the previous user's. Each request and job already starts with a fresh scope.

### Heartbeats

`checkIn('nightly-sync', 'start' | 'ok' | 'fail' | $exitCode, ['runId' => …, 'output' => …, 'monitor' => […]])` checks a job in by its heartbeat's handle; `monitor` (`schedule` or `interval_seconds`, `timezone`, `grace`, `name`) creates or updates the heartbeat. `withHeartbeat()` sends the start, runs the job and sends how it ended. `startHeartbeat('worker')` is for a process that runs for good: it checks in now and every minute while the client is used, and `tick()` ties that to your loop. Check-ins need the secret key, are queued and sent with the next flush in the order they were made, and never make the job wait or throw into it. Nothing is checked in from `development`, `dev`, `local`, `test` or `testing` unless `heartbeats` is `true`. Scheduler hooks check in the tasks you name; `heartbeats: 'all'` checks in every scheduled task. A 32-character token from before handles still works.

Consent belongs to the browser SDK, which never sets its cookies without it. On the server, `enabled: false` or `events: false` turns sending off.

## Worker runtimes, FPM and serverless

- **Octane (Swoole, RoadRunner, FrankenPHP), FrankenPHP worker mode, Symfony Runtime workers, Messenger and queue workers**: the Laravel and Symfony integrations start a fresh scope for every request, job, message, task and tick, send what each captured once it ends, and never read a user from an earlier one. A sync job or `Artisan::call` inside a request nests: the request carries on with its own scope after it. Swoole coroutines that serve several requests at once in one worker share one scope; run Octane with one request per worker at a time.
- **Plain PHP in a worker loop**: per request, `$span = $tasalio->startRequest(['method' => …, 'path' => …, 'headers' => getallheaders()])`, then `$tasalio->endRequest($status)` and `$tasalio->flush()` after the response is out.
- **PHP-FPM** sends after `fastcgi_finish_request()`, so the visitor never waits. FPM's `clear_env = yes` (the default) hides the process environment, `HTTPS_PROXY` and the release variables included: set them in `.env`, the framework config or the pool's `env[…]` lines.
- **Forks** (`pcntl_fork`, Laravel's fork concurrency driver): the child starts with an empty queue and its own connection; the parent keeps what it held.
- **Lambda, Bref, Vapor**: Laravel and Symfony send at the end of each invocation. A plain handler calls `$tasalio->flush()` before it returns; it is bounded by `shutdownTimeoutMs`.
- **Behind a proxy or a corporate CA**: `TASALIO_PROXY` (Laravel also reads `HTTPS_PROXY` from `.env`) and `caBundle`. PHP on Windows has no CA bundle of its own; the SDK uses the Windows certificate store.

- **Stopping**: a CLI process flushes on `SIGTERM` and `SIGINT`, then lets the signal end it as it would have. An app with its own handler keeps it; `handleSignals: false` turns this off.

If ingest is down, slow, failing or answering garbage, your app's responses are unchanged: captures and check-ins never wait on the network, sending happens after the response and is bounded, and a host that did not answer or said to wait is not asked again for a while. Web requests share that wait, through APCu when it is on and otherwise a small file in the temp directory holding only times, so a rate limit one request was given holds the next ones too.

## Overhead

Measured with `php tests/Benchmark/bench.php` (PHP 8.5, sending to a stub that answers at once), against the budgets every Tasalio SDK has. CI runs it on every push and fails when a counter is over its budget, and on a pull request also when one grows by 10% or a timing doubles.

| | Measured | Budget |
| --- | --- | --- |
| `track()` | 6 µs | 10 µs |
| `captureException()`, the first of its kind | 23 µs | 100 µs |
| `captureException()`, a repeat | 3 µs | 5 µs |
| A request's middleware: start, route, end | 13 µs p50, 30 µs p99 | 20 µs, 100 µs |
| Sending, per record | 3 µs | 5 µs |
| 1,000 queued records of 1 KiB | 1.1 MiB | 2 MiB |
| Requests per 1,000 events in a worker | 10 | |
| Connections opened for them | 1 | 1 |
| Memory held while `track()` runs | 7.6 KiB | 8 KiB |
| Memory held while a request's middleware runs | 14 KiB | 16 KiB |

A record is encoded when it is queued, so nothing of the app's is held after the call: a queued event keeps 0.5 KiB.

Queries and HTTP calls are not turned into spans when the request is not sampled, and a crawler's or an uptime check's request is not traced at all.

## Options

| Option | Env | Default |
| --- | --- | --- |
| `key` | `TASALIO_KEY` | none: the client does nothing and says so once |
| `host` | `TASALIO_HOST` | `https://in.tasalio.com` |
| `enabled` | `TASALIO_ENABLED` | `true` |
| `release` | `TASALIO_RELEASE` | from the platform (Vercel, Render, Railway, Heroku, GitHub Actions, GitLab, Forge, Vapor, Cloud) |
| `environment` | `TASALIO_ENVIRONMENT` | `production`; Laravel: `APP_ENV`; Symfony: the kernel environment |
| `service` | `TASALIO_SERVICE`, `OTEL_SERVICE_NAME` | the Composer package name |
| `errors`, `events`, `logs`, `traces` | | `true` |
| `errorSampleRate`, `eventSampleRate` | | `1.0` |
| `tracesSampleRate` | `TASALIO_TRACES_SAMPLE_RATE` | `1.0` |
| `tracePropagationTargets` | | none: outgoing requests carry no headers |
| `flushAt`, `flushIntervalMs`, `maxBatchSize` | | `100`, `5000`, `1000` records a request; halved after a timeout or a reset |
| `maxQueueSize`, `maxQueueBytes` | | `10000` records a queue (errors `200`), `16777216` bytes over all; the oldest spans go first, then logs, events, errors |
| `requestTimeoutMs`, `shutdownTimeoutMs` | | `10000` for one request, all of it; `2000` for a whole flush. Connecting gets 2 s at most |
| `handleSignals` | `TASALIO_HANDLE_SIGNALS` | `true`: flush on `SIGTERM` and `SIGINT` in CLI processes |
| `proxy` | `TASALIO_PROXY` | none: cURL reads `https_proxy` from the process |
| `caBundle` | | none: the system's CAs (on Windows, its certificate store) |
| `sendDefaultPii` | | `false` |
| `redactedKeys` | | none: words (`card pin`) or `/patterns/`, added to the built-in list |
| `redactValues`, `redactEnvValues` | | none, `true`: strings to filter wherever they appear, and the values of environment variables named like secrets |
| `requestHeaders` | | none: header names to send besides the safe ones |
| `ignoreErrors` | | none |
| `logLevel`, `maxLogsPerSecond` | `TASALIO_LOG_LEVEL`, `TASALIO_MAX_LOGS_PER_SECOND` | `info` (`off` sends none), `1000` |
| `heartbeats` | `TASALIO_HEARTBEATS` | `true`; `false` in `development`, `dev`, `local`, `test` and `testing`. `'all'` also checks in every scheduled task |
| `beforeSend`, `beforeTrack`, `beforeBreadcrumb`, `beforeSendLog`, `beforeSendSpan` | | none |
| `userResolver` | | set by the Laravel and Symfony integrations |
| `debug`, `logger` | `TASALIO_DEBUG` | off; a PSR-3 logger or a callable |
| `initialScope` | | tags, context and an identity for the process scope |
| `captureErrors`, `previousHandlerLevels` | | `false`; `registerHandlers()` on construction |
| `shouldCapture`, `onError` | | none: a filter on throwables, and a callback for the SDK's own failures |
| `maxBreadcrumbs`, `maxErrorsPerMinute`, `maxEventsPerMinute` | | `100`, `100`, `6000` |
| `dedupe`, `attachStacktrace`, `sourceContextLines` | | `true`, `false`, `5` |
| `gzip`, `autoFlush`, `transport` | | `true`, `true`, cURL |
| `serverName`, `projectRoot` | | none, so no host name is sent; the Composer project |

`debug: true` (or `TASALIO_DEBUG=1`) logs every drop, hold, retry and response code, through `logger` when you give one. In Laravel, `config/tasalio.php` takes the same options in snake_case, and any other under `options`; in Symfony, `tasalio.yaml` does.

`tasalio:test` sends an error, an event, a log line and a span, and prints `ok`, `fail` or `off` for each. It exits 1 when one was refused or not sent, or when Tasalio is switched off or has no key, and says which. A signal you switched off (`logs: false`) is `off` and does not fail it.

OpenTelemetry users can add `Tasalio\OpenTelemetry\IdentitySpanProcessor` and `IdentityLogRecordProcessor` to their providers, to put the user, device and session on what they already export.

## Support and stability

- PHP versions still in upstream security support, from 8.2; Laravel 12 and 13; Symfony 6.4, 7.4 and 8; Monolog 2.9 and 3. CI runs the oldest and newest of each, and Windows.
- Semantic versioning. The public API is what this README documents and `tests/api.json` lists; anything marked `@internal`, and everything in `Tasalio\Internal`, may change in any release. Until 1.0, a breaking change comes only in a minor release, and is listed in the changelog.

## For coding agents

Add to your `AGENTS.md`:

```markdown
Tasalio (tasalio/php) records errors, events, logs and traces. Track user actions with
`Tasalio::track('snake_case_past_tense', [...])` (Laravel) or `Tasalio\Client::track()` (Symfony).
Do not catch exceptions just to report them: the framework integration reports what is unhandled.
Run `tasalio:test` to check the setup.
```

## Licence

MIT

<!-- tasalio:footer -->
# Resources

- [Documentation](https://tasalio.com/docs)
- [Connect your coding agent](https://tasalio.com/docs/mcp)
- [The wire format](https://tasalio.com/api.md)
- [How every Tasalio SDK behaves](https://github.com/tasalio/spec)
- [Changelog](https://github.com/tasalio/php/blob/main/CHANGELOG.md)
- [Bug tracker](https://github.com/tasalio/php/issues)
<!-- /tasalio:footer -->
