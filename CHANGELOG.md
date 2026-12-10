# Changelog

## 0.5.1 (unreleased)

### Fixed

- A span's `url.full` and `http.url` are reduced as URLs and its `url.path` and `http.target` as paths after `beforeSendSpan` (spec 1.5.1, section 19.5): token-like segments, the query and the fragment never leave, whoever set the attribute. `url.query` passes the value patterns.
- Laravel: `php artisan tasalio:install --key=…` no longer says there is no key and nothing will be sent just before it writes the key; the client is off while the command runs.

## 0.5.0

Implements SDK spec 1.5.0.

### Behaviour

- Breaking: `checkIn()`, `withHeartbeat()` and Laravel's `->tasalioMonitor()` take a heartbeat's handle (`nightly-sync`) and post to `/v1/check-ins` with the secret key. A `monitor` option (`schedule` or `interval_seconds`, `timezone`, `grace`, `name`) creates or updates the heartbeat. A 32-character token is still pinged as before. An exit code is a status: `0` is `ok`, `1` to `255` is `fail` with the code.
- Check-ins are queued and sent with the next flush, in the order they were made, since PHP has no timer; a scheduler hook sends its start at once: one that meets a network error, a timeout, `408` or a `5xx` is tried 3 times before the next goes, at most 100 wait, and a handle the server does not know is not checked in again. `output` keeps its last 10,000 bytes, redacted.
- No check-in is sent from the `development`, `dev`, `local`, `test` and `testing` environments unless `heartbeats` (`TASALIO_HEARTBEATS`) is `true`. `heartbeats` set to `'all'` (`TASALIO_HEARTBEATS=all`) checks in every scheduled task besides the ones given a handle, and still sends nothing in those environments.
- `startHeartbeat($handle)` for a worker that runs for good, with `tick()` and `stop()`. A ping that is due goes when the client is next used.
- Laravel: only tasks given `->tasalioMonitor()` check in, or every task with `heartbeats` set to `'all'`. It names the heartbeat after the task and sends the task's cron expression and time zone on the start, the exit code and the end of a captured output on a failure. A task that runs more often than once a minute is not checked in.
- Symfony: `heartbeats` maps a Scheduler message to a handle (`~` for the class name) and sends the trigger's schedule, a cron expression as `schedule` and an interval as `interval_seconds`. With the client's `heartbeats` set to `'all'`, every Scheduler message checks in, by its class name.
- Redaction runs after `beforeSend`, `beforeTrack`, `beforeSendLog` and `beforeSendSpan` and before anything is cut, so a hook cannot put a secret back and a cut cannot hide one from a pattern. It covers exception messages, the raw stack, source lines, breadcrumbs, tags, context, log bodies, span names and attributes at any depth.
- Values are redacted by shape wherever they appear: private keys, the password in a URL, secrets in a query string or assigned to a name, JWTs, API keys of well-known formats, `Authorization` values, card numbers that pass a Luhn check and IBANs that pass theirs.
- New options: `redactValues` (strings to filter wherever they appear; the key is always one), `redactEnvValues` (on: the values of environment variables named like secrets), `requestHeaders` (header names to send besides the safe ones). `redactedKeys` takes `/patterns/` as well as words.
- Laravel's `$dontFlash` names and Symfony's form-login `password_parameter` are redacted keys, matched as the exact names they are.
- Queues: logs and spans each have their own, `maxQueueSize` is 10,000 records a queue, and `maxQueueBytes` (16 MiB) bounds them together; past it the oldest spans go first, then logs, events and errors. `maxBatchSize` (1,000) halves after a request that timed out or was reset, and is back once the server answers.
- `logLevel` (`TASALIO_LOG_LEVEL`, `info`) is the lowest level sent, and `maxLogsPerSecond` (1,000) drops what a runaway loop logs past it, counted in the client report.
- A rate limit or an outage one web request met holds the requests that follow, through APCu when it is on and otherwise a file in the temp directory that holds only times. A CLI worker holds it in memory.
- `408` is retried like `503`, and either one without `Retry-After` waits at least 10 s. `flush()` tries again at once what only this local backoff holds; a wait the server set, a monthly cap and an HTML answer still hold, and the framework integrations' own sends lift nothing. A `Retry-After` is honoured for an hour at most. An HTML answer, whatever its status, is a proxy or a portal and not ingest: nothing is dropped or switched off for it. A redirect stops sending whatever its body.
- A CLI process flushes on `SIGTERM` and `SIGINT`, then lets the signal end it; an app's own handler is left alone. `handleSignals: false` turns it off.
- `track()` takes `eventId` and `captureException()` takes it in its hint, so a retry of yours is one record. Requests carry `sent_at`.
- A request from a crawler, a headless browser or an uptime check is not traced. Its errors still are.
- A database span's statement is cut to 16 KiB and then masked: `"…"` on MySQL, `X'…'`, `0x…`, `E'…'` and `$tag$…$tag$` as well as `'…'` and numbers.
- `release` is read from more platforms and CI systems, in a fixed order (`KAMAL_VERSION` after `SOURCE_VERSION`), and a variable left as an unexpanded template is passed over. `AWS_LAMBDA_FUNCTION_VERSION` is no longer read.
- Log lines given an exception or an array as their message keep it as attributes; a resource has `process.pid`.

### Fixed

- A `before*` hook that tracks, captures or flushes on the same client no longer calls itself: what it captures is queued, and its `flush()` returns `false`.
- A tag whose value is an object is left out instead of read with `__toString()`.
- Rate limits, holds and durations follow a monotonic clock, so a wall clock set back cannot park the queue or send a negative duration.

## 0.4.1

### Fixed

- `redactedKeys` and the built-in key list now filter traits and span attributes, and `redactedKeys` filters tags. Properties, context, breadcrumb data and log attributes already were. A span's or log line's own `user.id`, `device.id` and `session.id` are kept, not `[Filtered]`.
- The host name (`host.name`, `$server_name`) is sent only when the app sets `serverName`; it no longer defaults to `gethostname()`.
- Normalising properties, context, breadcrumb data and log attributes never runs the app's code: an object other than a `stdClass`, a date, an enum or a throwable is sent as its class name, without calling `jsonSerialize()`, `__toString()` or property hooks. An Eloquent model's `$appends` no longer run queries when it is passed as a value.
- Laravel: a `->tasalioMonitor()` task with `->runInBackground()` closes the run it started. The run id reaches `schedule:finish` through the environment it inherits, so its `ok` or `fail` carries the same `?rid=` as the `start`.

## 0.4.0

Implements SDK spec 1.4.0.

### Behaviour

- Breaking: the key is sent as `Authorization: Bearer <key>` instead of `X-Tasalio-Key`. Heartbeat pings still carry no key.
- An error's request headers are only `accept`, `accept-language`, `content-length`, `content-type`, `host`, `referer` and `user-agent`. `x-request-id`, `x-forwarded-proto` and every other header are left out. With `sendDefaultPii` every header is sent, but one whose name holds `auth`, `token`, `secret`, `key`, `signature`, `cookie` or another sensitive term, or matches `redactedKeys`, reads `[Filtered]`.
- An error's request URL and a request span's `url.path` are the route template, `/orders/{id}`, or else the path with ids, emails and tokens as `*` and no query. The query is no longer sent with `sendDefaultPii`.
- `referer` and the `url.full` of Laravel and Symfony HTTP client spans lose their userinfo, query and fragment, with the path reduced the same way.
- `startRequest()` no longer takes `url`.

## 0.3.0

First public release. Implements SDK spec 1.0.0.

### Behaviour

- One key for every endpoint: `key` (or `TASALIO_KEY`). The secret key sends logs and spans too; a public key sends errors and events, and warns once.
- Traces: request, job, command and scheduled task spans sent as OTLP to `/v1/traces`, `startSpan()`, `openSpan()`, sampling by `tracesSampleRate`, at most 1000 spans a trace. Every unit of work has a trace id, even with tracing off, and its errors and logs carry it.
- Identity comes from `baggage` (`tasalio.device_id`, `tasalio.session_id`) and the `tsl_did` and `tsl_ses` cookies; outgoing requests to `tracePropagationTargets` carry `traceparent` and `baggage`.
- Heartbeats: `checkIn()` and `withHeartbeat()`.
- Logs: `logger()`, lowercase `severityText`, `user.id`, `device.id` and `session.id` attributes; an error-level line with an exception is also reported as an error with mechanism `logger`, once.
- Nothing is sent during a web request: after the response instead (terminate, or shutdown after `fastcgi_finish_request()`).
- `$route` and `$spec` go with events and errors; an exception's `context()` goes with its error.
- Events whose names start with `$` are refused.
- Redacted values read `[Filtered]`. Requests send `User-Agent: tasalio-php/<version>`.

- Sending: HTTP/1.1, 2 s to connect within `requestTimeoutMs`, a kept connection the server closed retried once on a new one, `proxy` (`TASALIO_PROXY`) and `caBundle` options, the Windows certificate store when PHP has no CA bundle, and connections kept across PHP-FPM requests on PHP 8.5.
- Heartbeat pings wait 5 s at most, and are skipped for a minute after one got no answer.
- A forked child sends on its own connection, from its first capture.
- A unit of work started inside another (a sync job in a request, `Artisan::call` in a job) nests, and the outer one gets its scope back.
- Laravel: one client per process, built in `register()`; the user comes from the auth guard only during a request; failed jobs and scheduled tasks follow the handler's `dontReport`; sending happens after the terminating callbacks and `defer()`; Octane tasks and ticks get a fresh scope; queue workers send between jobs and when stopping.
- Symfony: `kernel.reset` ends and sends what is still open; a Messenger failure is reported unhandled on every attempt, retried or not, before the line Messenger logs about it, which is not reported again; the Monolog handler skips the `event` channel.
- Queries and HTTP calls are not made into spans when the request is not sampled.
- Every framework hook runs in the client's guard: a failure there is logged, never thrown into the app.

### Added

- Laravel integration (12, 13) and Symfony bundle (6.4, 7.4, 8) in this package.
