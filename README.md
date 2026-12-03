<!-- tasalio:header -->
<p align="center">
  <a href="https://tasalio.com" target="_blank">
    <picture>
      <source srcset=".github/readme/logo-white.svg" media="(prefers-color-scheme: dark)" />
      <img src=".github/readme/logo.svg" alt="Tasalio" width="260" />
    </picture>
  </a>
</p>
<p align="center">Your whole product, run from your coding agent.</p>
<p align="center">
  <a href="https://github.com/tasalio/php/actions/workflows/ci.yml"><img src="https://github.com/tasalio/php/actions/workflows/ci.yml/badge.svg" alt="CI" /></a>
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-MIT-0E9F5B" alt="MIT licence" /></a>
</p>

# What's Tasalio?

Tasalio is error tracking, session replay, logs, traces, product and web analytics, and uptime checks in one place, built for your coding agent to read and act on. Claude Code, Cursor or Codex connects to the [Tasalio MCP server](https://tasalio.com/docs/mcp), reads the errors, sessions, logs, traces and events of the same users, and writes the fix. After the release, Tasalio checks whether the error came back. Hosted in Helsinki, Finland.

<p align="center">
  <img src=".github/readme/errors.png" width="270" alt="An error with the line that broke" />
  <img src=".github/readme/logs.png" width="270" alt="Logs" />
  <img src=".github/readme/traces.png" width="270" alt="Traces" />
  <img src=".github/readme/web-analytics.png" width="270" alt="Web analytics" />
  <img src=".github/readme/overview.png" width="270" alt="A project at a glance" />
</p>

## Official Tasalio SDKs

<p align="center">
  <a href="https://github.com/tasalio/js"><img src=".github/readme/sdk-pills/javascript.svg" height="40" alt="JavaScript" /></a>
  <a href="https://github.com/tasalio/js"><img src=".github/readme/sdk-pills/next-js.svg" height="40" alt="Next.js" /></a>
  <a href="https://github.com/tasalio/js"><img src=".github/readme/sdk-pills/node-js.svg" height="40" alt="Node.js" /></a>
  <a href="https://github.com/tasalio/js"><img src=".github/readme/sdk-pills/tanstack-start.svg" height="40" alt="TanStack Start" /></a>
  <a href="https://github.com/tasalio/js"><img src=".github/readme/sdk-pills/react-native.svg" height="40" alt="React Native" /></a>
  <a href="https://github.com/tasalio/js"><img src=".github/readme/sdk-pills/nuxt.svg" height="40" alt="Nuxt" /></a>
  <a href="https://github.com/tasalio/js"><img src=".github/readme/sdk-pills/sveltekit.svg" height="40" alt="SvelteKit" /></a>
  <a href="https://github.com/tasalio/js"><img src=".github/readme/sdk-pills/astro.svg" height="40" alt="Astro" /></a>
  <a href="https://github.com/tasalio/js"><img src=".github/readme/sdk-pills/angular.svg" height="40" alt="Angular" /></a>
  <a href="https://github.com/tasalio/js"><img src=".github/readme/sdk-pills/react-router.svg" height="40" alt="React Router" /></a>
  <a href="https://github.com/tasalio/php"><img src=".github/readme/sdk-pills/php.svg" height="40" alt="PHP" /></a>
  <a href="https://github.com/tasalio/php"><img src=".github/readme/sdk-pills/laravel.svg" height="40" alt="Laravel" /></a>
  <a href="https://github.com/tasalio/php"><img src=".github/readme/sdk-pills/symfony.svg" height="40" alt="Symfony" /></a>
  <a href="https://github.com/tasalio/python"><img src=".github/readme/sdk-pills/python.svg" height="40" alt="Python" /></a>
  <a href="https://github.com/tasalio/python"><img src=".github/readme/sdk-pills/django.svg" height="40" alt="Django" /></a>
  <a href="https://github.com/tasalio/python"><img src=".github/readme/sdk-pills/fastapi.svg" height="40" alt="FastAPI" /></a>
  <a href="https://github.com/tasalio/ruby"><img src=".github/readme/sdk-pills/ruby.svg" height="40" alt="Ruby" /></a>
  <a href="https://github.com/tasalio/ruby"><img src=".github/readme/sdk-pills/rails.svg" height="40" alt="Rails" /></a>
  <a href="https://github.com/tasalio/go"><img src=".github/readme/sdk-pills/go.svg" height="40" alt="Go" /></a>
  <a href="https://github.com/tasalio/rust"><img src=".github/readme/sdk-pills/rust.svg" height="40" alt="Rust" /></a>
  <a href="https://github.com/tasalio/flutter"><img src=".github/readme/sdk-pills/flutter.svg" height="40" alt="Flutter" /></a>
  <a href="https://github.com/tasalio/cli"><img src=".github/readme/sdk-pills/cli.svg" height="40" alt="CLI" /></a>
  <a href="https://github.com/tasalio/agent"><img src=".github/readme/sdk-pills/coding-agents.svg" height="40" alt="Coding agents" /></a>
</p>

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
- Every request, queued job, command and scheduled task is a span; queries and `Http::` calls are spans inside it. A job continues the trace and identity of the request that queued it, through Laravel's Context.
- `Log::…` lines go out with the user and the trace when `tasalio` is in the log stack. `Log::error('…', ['exception' => $e])` is also reported as an error, once.
- Livewire updates are named after their component and method.
- `->tasalioMonitor('<token>')` on a scheduled task reports each run to a heartbeat monitor.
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
- Every request, command and Messenger message is a span; `HttpClient` calls and DBAL 4 queries are spans inside it. A message carries the trace and identity of whoever dispatched it on a `TasalioStamp`.
- Monolog sends to Tasalio through the `tasalio.monolog_handler` service, added to Monolog's handlers on its own (`log_level: false` turns that off).
- `heartbeats: { App\Message\SendReports: '<token>' }` reports each Scheduler run of that message to a heartbeat monitor.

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
$tasalio->withHeartbeat('<token>', fn () => sync());
```

Nothing is sent while a web request runs: what was captured goes out after the response, from the framework's terminate step or at shutdown after `fastcgi_finish_request()`. CLI scripts and workers send once `flushAt` records or `flushIntervalMs` have built up. `flush()` sends now; `close()` sends and stops. Both are bounded by `shutdownTimeoutMs`.

Sign-out: call `$tasalio->reset()` so the next events are not the previous user's. Each request and job already starts with a fresh scope.

Consent belongs to the browser SDK, which never sets its cookies without it. On the server, `enabled: false` or `events: false` turns sending off.

## Worker runtimes, FPM and serverless

- **Octane (Swoole, RoadRunner, FrankenPHP), FrankenPHP worker mode, Symfony Runtime workers, Messenger and queue workers**: the Laravel and Symfony integrations start a fresh scope for every request, job, message, task and tick, send what each captured once it ends, and never read a user from an earlier one. A sync job or `Artisan::call` inside a request nests: the request carries on with its own scope after it.
- **Plain PHP in a worker loop**: per request, `$span = $tasalio->startRequest(['method' => …, 'path' => …, 'headers' => getallheaders()])`, then `$tasalio->endRequest($status)` and `$tasalio->flush()` after the response is out.
- **PHP-FPM** sends after `fastcgi_finish_request()`, so the visitor never waits. FPM's `clear_env = yes` (the default) hides the process environment, `HTTPS_PROXY` and the release variables included: set them in `.env`, the framework config or the pool's `env[…]` lines.
- **Forks** (`pcntl_fork`, Laravel's fork concurrency driver): the child starts with an empty queue and its own connection; the parent keeps what it held.
- **Lambda, Bref, Vapor**: Laravel and Symfony send at the end of each invocation. A plain handler calls `$tasalio->flush()` before it returns; it is bounded by `shutdownTimeoutMs`.
- **Behind a proxy or a corporate CA**: `TASALIO_PROXY` (Laravel also reads `HTTPS_PROXY` from `.env`) and `caBundle`. PHP on Windows has no CA bundle of its own; the SDK uses the Windows certificate store.

If ingest is down, slow, failing or answering garbage, your app's responses are unchanged: captures never wait on the network, sending happens after the response and is bounded, a host that did not answer is not asked again for a while, and heartbeat pings stop waiting on it for a minute.

## Overhead

Measured with `php tests/Benchmark/bench.php` (PHP 8.5, sending to a stub that answers at once):

| | |
| --- | --- |
| Per request: an event, a log line and six spans, sent after the response | 141 µs |
| Memory held with 1,000 events, 1,000 log lines and 1,000 spans queued (the cap) | 1.9 MB |
| CPU to encode, gzip and hand over those 3,000 records | 8 ms |

Queries and HTTP calls are not turned into spans when the request is not sampled.

## Options

| Option | Env | Default |
| --- | --- | --- |
| `key` | `TASALIO_KEY` | none: the client does nothing and says so once |
| `host` | `TASALIO_HOST` | `https://in.tasalio.com` |
| `enabled` | `TASALIO_ENABLED` | `true` |
| `release` | `TASALIO_RELEASE` | from the platform (Vercel, Render, Railway, Heroku, GitHub Actions, GitLab, Forge, Vapor, Cloud) |
| `environment` | `TASALIO_ENVIRONMENT` | `production` |
| `service` | `TASALIO_SERVICE`, `OTEL_SERVICE_NAME` | the Composer package name |
| `errors`, `events`, `logs`, `traces` | | `true` |
| `errorSampleRate`, `eventSampleRate` | | `1.0` |
| `tracesSampleRate` | `TASALIO_TRACES_SAMPLE_RATE` | `1.0` |
| `tracePropagationTargets` | | none: outgoing requests carry no headers |
| `flushAt`, `flushIntervalMs`, `maxQueueSize` | | `100`, `5000`, `1000` |
| `requestTimeoutMs`, `shutdownTimeoutMs` | | `10000`, `2000`; connecting gets 2 s at most, a heartbeat ping 5 s |
| `proxy` | `TASALIO_PROXY` | none: cURL reads `https_proxy` from the process |
| `caBundle` | | none: the system's CAs (on Windows, its certificate store) |
| `sendDefaultPii` | | `false` |
| `redactedKeys`, `ignoreErrors` | | none |
| `beforeSend`, `beforeTrack`, `beforeBreadcrumb`, `beforeSendLog`, `beforeSendSpan` | | none |
| `userResolver` | | set by the Laravel and Symfony integrations |
| `debug`, `logger` | `TASALIO_DEBUG` | off; a PSR-3 logger or a callable |
| `initialScope` | | tags, context and an identity for the process scope |
| `captureErrors`, `previousHandlerLevels` | | `false`; `registerHandlers()` on construction |
| `shouldCapture`, `onError` | | none: a filter on throwables, and a callback for the SDK's own failures |
| `maxBreadcrumbs`, `maxErrorsPerMinute`, `maxEventsPerMinute` | | `100`, `100`, `6000` |
| `dedupe`, `attachStacktrace`, `contextLines` | | `true`, `false`, `5` |
| `gzip`, `autoFlush`, `transport` | | `true`, `true`, cURL |
| `serverName`, `projectRoot` | | the host name; the Composer project |

`debug: true` (or `TASALIO_DEBUG=1`) logs every drop, hold, retry and response code, through `logger` when you give one. In Laravel, `config/tasalio.php` takes the same options in snake_case, and any other under `options`; in Symfony, `tasalio.yaml` does.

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
- [Changelog](CHANGELOG.md)
- [Bug tracker](https://github.com/tasalio/php/issues)
<!-- /tasalio:footer -->
