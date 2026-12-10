## Tasalio

Tasalio (`tasalio/php`) records errors, product events, logs, traces and heartbeats, tied to the signed-in user. It is set up by its service provider; there is nothing to register.

- Product events: `Tasalio::track('order_created', ['total' => $order->total]);`. Snake_case names, never starting with `$`.
- Handled exceptions you still want to see: `Tasalio::captureException($e);`. Unhandled ones are reported by Laravel's exception handler already.
- Logs go through Laravel's logger when the `tasalio` channel is in `LOG_STACK`.
- A scheduled task checks in to a heartbeat with `->tasalioMonitor()`: named after the task, created from its schedule.
- Outgoing HTTP calls to your own services carry the trace when their host is in `config('tasalio.trace_propagation_targets')`.
- Check the setup with `php artisan tasalio:test`.
