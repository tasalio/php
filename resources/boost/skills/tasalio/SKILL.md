---
name: tasalio
description: Add Tasalio product events, error capture, logs, traces or heartbeat monitors to a Laravel app. Use when instrumenting a feature, tracking a user action, reporting a handled exception, or monitoring a scheduled task.
---

# Tasalio in Laravel

The package `tasalio/php` is auto-discovered. Its config is `config/tasalio.php` (publish with `php artisan vendor:publish --tag=tasalio-config`) and its key is `TASALIO_KEY` in `.env`: the secret key `tsl_sk_…` sends everything.

## Track what users do

```php
use Tasalio\Laravel\Tasalio;

Tasalio::track('invoice_sent', ['invoice_id' => $invoice->id, 'amount' => $invoice->total]);
```

- Name events in snake_case, past tense, after what the user did. Never start a name with `$`.
- Properties are flat scalars. Do not send personal data (emails, names) unless the project allows it.
- The signed-in user is attached on its own. For work done on someone's behalf elsewhere, pass `['userId' => $user->id]` as the third argument.
- User traits: `Tasalio::identify($user->id, ['plan' => $user->plan]);`.

## Errors

Unhandled exceptions are reported through Laravel's exception handler, with the request, route and user. Report one you handle yourself:

```php
try {
    $gateway->charge($order);
} catch (PaymentFailed $e) {
    Tasalio::captureException($e, ['tags' => ['gateway' => 'stripe']]);
}
```

An exception with a `context()` method has that context attached.

## Logs

Add `tasalio` to `LOG_STACK` (`php artisan tasalio:install --key=…` does it). Each line carries the user, the request's trace and its attributes. `Log::error('…', ['exception' => $e])` is also reported as an error, once.

## Traces

Requests, jobs, commands, scheduled tasks, queries and `Http::` calls are traced already. Wrap your own work in a span:

```php
$total = Tasalio::startSpan('price cart', fn () => $pricing->total($cart));
```

## Heartbeats

```php
Schedule::command('reports:send')->daily()->tasalioMonitor();
```

The heartbeat is named after the task (`reports-send`) and created from its schedule; pass a handle to name it yourself. Elsewhere: `Tasalio::withHeartbeat('nightly-sync', fn () => $this->sync());`.

## Check

`php artisan tasalio:test` sends one of each signal and says which arrived.
