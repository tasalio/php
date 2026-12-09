<?php

declare(strict_types=1);

namespace Tasalio\Internal;

use Tasalio\Client;
use Tasalio\Scope;

/**
 * What `tasalio:test` does in Laravel and Symfony: one of each signal, each flushed on its own, so
 * the answer says which got through.
 *
 * @internal
 */
final class SelfTest
{
    /**
     * @return list<array{signal: string, ok: bool|null, detail: string}> `ok` is null for a signal the app switched off
     */
    public static function run(Client $client): array
    {
        $o = $client->options();
        if ($o->inert !== null) {
            $why = match ($o->inert) {
                'enabled is false' => 'Tasalio is switched off (enabled is false)',
                'no key' => 'the key is missing, set TASALIO_KEY',
                default => $o->inert,
            };

            return [['signal' => 'setup', 'ok' => false, 'detail' => "nothing was sent: {$why}"]];
        }
        $steps = [
            'error' => ['errors', $o->errors, static fn () => $client->captureException(new \RuntimeException('This is a test error from tasalio:test'))],
            'event' => ['events', $o->events, static fn () => $client->track('tasalio_test')],
            'log' => ['logs', $o->logs, static fn () => $client->logger()->info('This is a test log line from tasalio:test')],
            'span' => ['traces', $o->traces, static fn () => $client->withScope(static function (Scope $scope) use ($client): void {
                // Sampled whatever tracesSampleRate is: the test is of the setup, not of the rate.
                $trace = Trace::fresh();
                $trace->sampled = true;
                $scope->setTrace($trace);
                $client->startSpan('tasalio:test', static fn () => null);
            })],
        ];
        $out = [];
        foreach ($steps as $signal => [$option, $on, $send]) {
            if (!$on) {
                $out[] = ['signal' => $signal, 'ok' => null, 'detail' => "the {$option} option is false"];
            } elseif (!$o->secretKey && ($signal === 'log' || $signal === 'span')) {
                $out[] = ['signal' => $signal, 'ok' => false, 'detail' => 'not sent: logs and spans need the secret key (tsl_sk_…)'];
            } else {
                $send();
                $ok = $client->flush();
                $out[] = ['signal' => $signal, 'ok' => $ok, 'detail' => $ok ? 'accepted' : 'not accepted; run with TASALIO_DEBUG=1 to see why'];
            }
        }

        return $out;
    }
}
