<?php

declare(strict_types=1);

namespace Tasalio\Internal;

use Tasalio\Client;
use Tasalio\Span;

/**
 * What `tasalio:test` does in Laravel and Symfony: one of each signal, each flushed on its own, so
 * the answer says which got through.
 *
 * @internal
 */
final class SelfTest
{
    /**
     * @return list<array{signal: string, ok: bool, detail: string}>
     */
    public static function run(Client $client): array
    {
        $o = $client->options();
        if ($o->inert !== null) {
            return [['signal' => 'setup', 'ok' => false, 'detail' => "nothing is sent: {$o->inert}".($o->inert === 'no key' ? ', set TASALIO_KEY' : '')]];
        }
        $steps = [
            'error' => static fn () => $client->captureException(new \RuntimeException('This is a test error from tasalio:test')),
            'event' => static fn () => $client->track('tasalio_test'),
            'log' => static fn () => $client->logger()->info('This is a test log line from tasalio:test'),
            'span' => static fn () => $client->startUnit('tasalio:test', ['kind' => Span::INTERNAL])->end(),
        ];
        $out = [];
        foreach ($steps as $signal => $send) {
            if (!$o->secretKey && ($signal === 'log' || $signal === 'span')) {
                $out[] = ['signal' => $signal, 'ok' => false, 'detail' => 'not sent: logs and spans need the secret key (tsl_sk_…)'];
                continue;
            }
            $send();
            $ok = $client->flush();
            $out[] = ['signal' => $signal, 'ok' => $ok, 'detail' => $ok ? 'accepted' : 'not accepted; run with TASALIO_DEBUG=1 to see why'];
        }

        return $out;
    }
}
