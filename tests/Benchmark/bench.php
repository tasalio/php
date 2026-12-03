<?php

declare(strict_types=1);

/*
 * The overhead numbers in the README: `php tests/Benchmark/bench.php`. Sending goes to a transport
 * that answers 202 at once, so what is measured is the SDK's own work, not the network.
 */

use Tasalio\Client;
use Tasalio\Transport\Response;
use Tasalio\Transport\Transport;

require __DIR__.'/../../vendor/autoload.php';

$accept = new class implements Transport {
    public function send(string $url, array $headers, string $body, int $timeoutMs): Response
    {
        return new Response(202, [], '{"received":1,"rejected":0,"errors":[]}');
    }
};
$options = ['key' => 'tsl_sk_bench', 'transport' => $accept, 'autoFlush' => false, 'logger' => static function (): void {}];

$request = static function (?Client $client): void {
    $client?->startRequest(['method' => 'GET', 'path' => '/orders/7', 'headers' => ['traceparent' => '00-'.str_repeat('a', 32).'-'.str_repeat('b', 16).'-01']]);
    $client?->setRoute('/orders/{id}');
    $client?->track('order_viewed', ['id' => 7, 'plan' => 'pro']);
    $client?->logger()->info('order {id} shown', ['id' => 7]);
    for ($i = 0; $i < 5; ++$i) {
        $client?->openSpan('SELECT', ['kind' => 3])->end();
    }
    $client?->endRequest(200);
    $client?->flush();
};
$time = static function (callable $work, int $runs): float {
    $work();
    $started = hrtime(true);
    for ($i = 0; $i < $runs; ++$i) {
        $work();
    }

    return (hrtime(true) - $started) / $runs / 1000;
};

$client = new Client($options);
$without = $time(static fn () => $request(null), 2000);
$with = $time(static fn () => $request($client), 2000);
printf("Per request (an event, a log line, 6 spans, sent after): %.0f µs\n", $with - $without);

$client = new Client($options + ['maxQueueSize' => 1000, 'flushAt' => 1000]);
$memory = memory_get_usage();
$client->startRequest();
for ($i = 0; $i < 1000; ++$i) {
    $client->track('queued', ['i' => $i, 'text' => str_repeat('x', 200)]);
    $client->logger()->info('queued line {i}', ['i' => $i, 'text' => str_repeat('x', 200)]);
    $client->openSpan('span')->end();
}
printf("Memory held at the queue cap (1,000 events, logs and spans of ~250 B each): %.1f MB\n", (memory_get_usage() - $memory) / 1048576);

$started = hrtime(true);
$client->flush();
printf("CPU to encode, gzip and hand over those 3,000 records: %.0f ms\n", (hrtime(true) - $started) / 1e6);
