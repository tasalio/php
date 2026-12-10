# Changelog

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
