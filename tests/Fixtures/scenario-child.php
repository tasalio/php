<?php

declare(strict_types=1);

/*
 * A scenario that ends its process, run in one: `signal` and `crash` steps (spec/fixtures/scenarios.json).
 * Argument 1 is the JSON of {options, steps}, argument 2 the file every request is appended to as a
 * JSON line. The queue is held as a web request holds it, so what is sent is what the ending sent.
 */

use Tasalio\Client;
use Tasalio\Tests\Support\Wire;
use Tasalio\Transport\Response;
use Tasalio\Transport\Transport;

require __DIR__.'/../../vendor/autoload.php';

$argv = is_array($_SERVER['argv'] ?? null) ? array_values(array_filter($_SERVER['argv'], is_string(...))) : [];
$scenario = json_decode($argv[1] ?? '', true, 64, JSON_THROW_ON_ERROR);

$transport = new class($argv[2] ?? '') implements Transport {
    public function __construct(private readonly string $log)
    {
    }

    public function send(string $url, array $headers, string $body, int $timeoutMs): Response
    {
        file_put_contents($this->log, json_encode(['url' => $url, 'headers' => $headers, 'body' => base64_encode($body)])."\n", FILE_APPEND);

        return new Response(202, [], '{"received":1,"rejected":0,"errors":[]}');
    }
};

$options = ['transport' => $transport, 'captureErrors' => true, 'flushAt' => 1000, 'flushIntervalMs' => 600_000, 'logger' => static function (): void {}];
foreach (is_array(Wire::get($scenario, 'options')) ? Wire::get($scenario, 'options') : [] as $name => $value) {
    $options[(string) $name] = $value;
}
$client = new Client($options);

$run = static function (mixed $steps) use (&$run, $client): void {
    foreach (is_array($steps) ? $steps : [] as $step) {
        $do = Wire::get($step, 'do');
        $first = Wire::get($step, 'args', 0);
        $args = is_array(Wire::get($step, 'args')) ? array_values(Wire::get($step, 'args')) : [];
        $signal = $do === 'signal' && is_string($first) ? constant($first) : null;
        match (true) {
            $do === 'repeat' => array_map(static fn () => $run(Wire::get($step, 'steps')), range(1, is_int($first) ? $first : 1)),
            $do === 'signal' => posix_kill((int) getmypid(), is_int($signal) ? $signal : 0),
            $do === 'crash' => throw new RuntimeException(is_string($first) ? $first : ''),
            is_string($do) && method_exists($client, $do) => $client->{$do}(...$args),
            default => throw new LogicException('a step this child cannot run: '.json_encode($do)),
        };
    }
};
$run(Wire::get($scenario, 'steps'));
