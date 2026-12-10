<?php

declare(strict_types=1);

/*
 * What the SDK costs, against the budgets of the spec's performance section. Sending goes to a
 * transport that answers 202 at once, so what is measured is the SDK's own work, not the network.
 *
 *     php tests/Benchmark/bench.php                      the README's table
 *     php tests/Benchmark/bench.php --json               the same numbers, for --against
 *     php tests/Benchmark/bench.php --against=base.json  exit 1 when a counter is over the base's
 *                                                        by 10%, or a timing is twice the base's
 *     --autoload=<path>                                  measure another checkout's vendor/autoload.php
 *
 * PHP counts no allocations, so "held while it runs" is the most memory a call held above where it
 * began: what it queued, and what it used on the way. A record is encoded as it is queued, so no
 * object of the app's is held after the call, and PHP's budgets for the two are 8 and 16 KiB.
 *
 * A counter over its budget fails every run. A timing is only gated against the base: a shared
 * runner is no stopwatch.
 */

use Tasalio\Client;
use Tasalio\Transport\Response;
use Tasalio\Transport\Transport;

$flags = [];
foreach (array_slice(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], 1) as $flag) {
    [$name, $value] = explode('=', is_string($flag) ? $flag : '', 2) + [1 => ''];
    $flags[$name] = $value;
}
require ($flags['--autoload'] ?? '') ?: __DIR__.'/../../vendor/autoload.php';

$accept = new class implements Transport {
    public int $requests = 0;

    public function send(string $url, array $headers, string $body, int $timeoutMs): Response
    {
        ++$this->requests;

        return new Response(202, [], '{"received":1,"rejected":0,"errors":[]}');
    }
};
$options = ['key' => 'tsl_sk_bench', 'environment' => 'production', 'transport' => $accept, 'autoFlush' => false, 'logger' => static function (): void {},
    'flushAt' => 1000, 'flushIntervalMs' => 600_000, 'maxErrorsPerMinute' => 1_000_000, 'maxEventsPerMinute' => 1_000_000];

/**
 * A call's time in µs, at the median and the 99th percentile, and the most memory it held above
 * where it began, in bytes, at the median.
 *
 * @return array{p50: float, p99: float, bytes: int}
 */
$measure = static function (callable $work, int $runs, ?callable $between = null): array {
    $work(0);
    $times = $bytes = [];
    for ($i = 1; $i <= $runs; ++$i) {
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $started = hrtime(true);
        $work($i);
        $times[] = (hrtime(true) - $started) / 1000;
        $bytes[] = memory_get_peak_usage() - $before;
        if ($between !== null) {
            $between();
        }
    }
    sort($times);
    sort($bytes);
    $middle = intdiv($runs - 1, 2);

    return ['p50' => $times[$middle], 'p99' => $times[(int) floor(($runs - 1) * 0.99)], 'bytes' => $bytes[$middle]];
};

$client = new Client($options);
$client->startRequest(['method' => 'GET', 'path' => '/orders/7']);
$track = $measure(static fn () => $client->track('order_viewed', ['id' => 7, 'plan' => 'pro', 'total' => 42.5]), 900);
$client->flush();

$errors = $repeats = [];
for ($i = 0; $i <= 900; ++$i) {
    $errors[] = new RuntimeException("the order {$i} could not be saved");
    $repeats[] = new RuntimeException('the order could not be saved');
}
$first = $measure(static fn (int $i) => $client->captureException($errors[$i]), 900)['p50'];
$repeated = $measure(static fn (int $i) => $client->captureException($repeats[$i]), 900)['p50'];
$client->flush();

$headers = ['user-agent' => 'Mozilla/5.0 (Macintosh) Safari/605', 'traceparent' => '00-'.str_repeat('a', 32).'-'.str_repeat('b', 16).'-01'];
$request = $measure(static function () use ($client, $headers): void {
    $client->startRequest(['method' => 'GET', 'path' => '/orders/7', 'headers' => $headers]);
    $client->setRoute('/orders/{id}');
    $client->endRequest(200);
}, 5000, static fn () => $client->flush());

$client = new Client($options);
$client->startRequest();
// Three strings under the 255-byte cut make a record of 1 KiB as it is queued.
$text = str_repeat('x', 230);
$memory = memory_get_usage();
for ($i = 0; $i < 1000; ++$i) {
    $client->track('queued', ['i' => $i, 'a' => $text, 'b' => $text, 'c' => $text]);
}
$queue = memory_get_usage() - $memory;
$started = hrtime(true);
$client->flush();
$sending = (hrtime(true) - $started) / 1000 / 1000;

$client = new Client(['flushAt' => 100] + $options);
$accept->requests = 0;
for ($i = 0; $i < 1000; ++$i) {
    $client->track('sent', ['i' => $i]);
}
$client->flush();

// The same 1,000 events over cURL, to a server that says how many connections it was opened.
$server = proc_open([PHP_BINARY, __DIR__.'/../Fixtures/raw-server.php', 'keep-alive'], [1 => ['pipe', 'w']], $pipes);
$client = new Client(['host' => 'http://127.0.0.1:'.trim((string) fgets($pipes[1])), 'flushAt' => 100] + array_diff_key($options, ['transport' => 0]));
for ($i = 0; $i < 1000; ++$i) {
    $client->track('sent', ['i' => $i]);
}
$sent = $client->flush();
if (is_resource($server)) {
    proc_terminate($server);
}
$connections = substr_count((string) stream_get_contents($pipes[1]), 'opened');
if (!$sent || $connections === 0) {
    fwrite(STDERR, "the events did not reach the local server, so its connections cannot be counted\n");
    exit(2);
}

// name => [measured, budget, unit, a counter (deterministic) or a timing]
$results = [
    'track' => [$track['p50'], 10, 'µs', false],
    'track, held while it runs' => [$track['bytes'], 8192, 'B', true],
    'captureException, the first of its kind' => [$first, 100, 'µs', false],
    'captureException, deduplicated' => [$repeated, 5, 'µs', false],
    'request middleware, p50' => [$request['p50'], 20, 'µs', false],
    'request middleware, p99' => [$request['p99'], 100, 'µs', false],
    'request middleware, held while it runs' => [$request['bytes'], 16384, 'B', true],
    'sending, per record' => [$sending, 5, 'µs', false],
    'the queue at 1,000 records of 1 KiB' => [$queue, 2 * 1024 * 1024, 'B', true],
    'requests per 1,000 events' => [$accept->requests, 10, '', true],
    'connections opened for them' => [$connections, 1, '', true],
];

if (isset($flags['--json'])) {
    echo json_encode(array_map(static fn (array $r): float|int => $r[0], $results), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}
$base = isset($flags['--against']) ? json_decode((string) file_get_contents($flags['--against']), true) : [];
$failed = false;
foreach ($results as $name => [$measured, $budget, $unit, $counter]) {
    $was = is_array($base) && is_numeric($base[$name] ?? null) ? (float) $base[$name] : null;
    $over = match (true) {
        $counter && $measured > $budget => 'over its budget',
        $counter && $was !== null && $measured > $was * 1.1 => 'over the base by more than 10%',
        !$counter && $was !== null && $measured > $was * 2 => 'twice the base',
        default => '',
    };
    $failed = $failed || $over !== '';
    printf("%-42s %10s %-2s  budget %s%s%s%s\n", $name, number_format($measured, $measured < 100 ? 1 : 0), $unit, number_format($budget), !$counter && $measured > $budget ? ' (over)' : '', $was === null ? '' : '  base '.number_format($was, $was < 100 ? 1 : 0), $over === '' ? '' : '  FAIL: '.$over);
}
exit($failed ? 1 : 0);
