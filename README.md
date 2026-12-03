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
| `requestTimeoutMs`, `shutdownTimeoutMs` | | `10000`, `2000` |
| `sendDefaultPii` | | `false` |
| `redactedKeys`, `ignoreErrors` | | none |
| `beforeSend`, `beforeTrack`, `beforeBreadcrumb`, `beforeSendLog`, `beforeSendSpan` | | none |
| `userResolver` | | set by the Laravel and Symfony integrations |
| `debug`, `logger` | `TASALIO_DEBUG` | off; a PSR-3 logger or a callable |

OpenTelemetry users can add `Tasalio\OpenTelemetry\IdentitySpanProcessor` and `IdentityLogRecordProcessor` to their providers, to put the user, device and session on what they already export.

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
