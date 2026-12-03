# Changelog

## 0.3.0 (unreleased)

First release as Tasalio, implementing SDK spec 1.0.0.

### Behaviour

- One key for every endpoint: `key` (or `TASALIO_KEY`). The secret key sends logs and spans too; a public key sends errors and events, and warns once. `writeKey` is still read; `otlpKey` and `TASALIO_OTLP_KEY` are gone.
- Traces: request, job, command and scheduled task spans sent as OTLP to `/v1/traces`, `startSpan()`, `openSpan()`, sampling by `tracesSampleRate`, at most 1000 spans a trace. Every unit of work has a trace id, even with tracing off, and its errors and logs carry it.
- Identity comes from `baggage` (`tasalio.device_id`, `tasalio.session_id`) and the `tsl_did` and `tsl_ses` cookies; outgoing requests to `tracePropagationTargets` carry `traceparent` and `baggage`.
- Heartbeats: `checkIn()` and `withHeartbeat()`.
- Logs: `logger()`, lowercase `severityText`, `user.id`, `device.id` and `session.id` attributes; an error-level line with an exception is also reported as an error with mechanism `logger`, once.
- Nothing is sent during a web request: after the response instead (terminate, or shutdown after `fastcgi_finish_request()`).
- `$route` and `$spec` go with events and errors; an exception's `context()` goes with its error.
- Events whose names start with `$` are refused. `page()` is removed.
- Redacted values read `[Filtered]`. No `User-Agent` header is sent.

### Added

- Laravel integration (12, 13) and Symfony bundle (6.4, 7.4, 8) in this package.
