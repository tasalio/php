<?php

declare(strict_types=1);

namespace Tasalio\Tests\Spec;

use Cron\CronExpression;
use Illuminate\Config\Repository;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Support\Facades\Date;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\Event\PostRunEvent;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Schedule as SymfonySchedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;
use Tasalio\Client;
use Tasalio\Heartbeat;
use Tasalio\Laravel\TasalioServiceProvider;
use Tasalio\Span;
use Tasalio\Symfony\TasalioSubscriber;
use Tasalio\Tests\Support\FakeClock;
use Tasalio\Tests\Support\RecordingTransport;
use Tasalio\Tests\Support\Wire;
use Tasalio\Transport\Response;
use Tasalio\Transport\Transport;

/**
 * Every scenario of `scenarios.json`, `redaction.json`, `otlp.json` and `heartbeats.json` whose
 * capability `tasalio-spec.json` declares, run against the public API with a recording transport.
 * Only what reaches the wire is asserted.
 *
 * Time is the test's: `advance` moves the client's clock a second at a time and sends what is due
 * after each, as a worker's loop does (Laravel's `Looping`), because PHP has no timer and what is due
 * goes when the client next runs. That send is the SDK's own, so the local backoff holds through it,
 * where an explicit `flush` step lifts it. A `delayMs` answer is counted and not slept, and a `withinMs` step fails when it waited
 * for one. A flush is given ten seconds, so a check-in's three attempts, a second and then two apart,
 * fit in the one flush that ends a heartbeat scenario. A scenario with a `signal` or `crash` step ends its process, so it runs in one.
 *
 * Concurrency is Fibers: each `parallel` branch runs in its own, and `yield` suspends it, so
 * branches interleave in a fixed order the way the fixture describes.
 *
 * A `scheduledJob` runs through the scheduler integration that has that kind of schedule: a cron
 * string through Laravel's, by `schedule:run` at a minute the task is due, its client the one the
 * service provider made from the scenario's options; an interval through Symfony Scheduler's, whose
 * `PeriodicalTrigger` is one, since Laravel has none of a minute or more. A Symfony job is a message,
 * named by its class, so the job's name is Laravel's alone.
 */
final class ScenariosTest extends TestCase
{
    private const FIXTURES = ['fixtures/scenarios.json', 'fixtures/redaction.json', 'fixtures/otlp.json', 'fixtures/heartbeats.json'];
    private const SECRET = 'paid with xyz_sk_4eC39HqLyjWDarjtT1zdp7dc';

    /** @var array<string, mixed> the result of a close started with `await: false`, per client */
    private array $closing = [];

    /** @var list<array{url: string, headers: array<mixed>}> */
    private array $hostRequests = [];

    /** @var list<string> */
    private array $logged = [];

    /** @var array<string, mixed> values remembered by `capture` */
    private array $captured = [];

    private FakeClock $clock;
    private RecordingTransport $transport;
    private ?Application $laravel = null;
    private ?Heartbeat $heartbeat = null;

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function scenarios(): array
    {
        $out = [];
        foreach (self::FIXTURES as $file) {
            foreach (SpecFile::cases($file, 'scenarios') as $name => [$scenario]) {
                // PHP on Windows has no POSIX signals to handle.
                if (!\function_exists('pcntl_signal') && \in_array('signal', array_column(\is_array($scenario['steps'] ?? null) ? $scenario['steps'] : [], 'do'), true)) {
                    continue;
                }
                $out[basename($file, '.json').': '.$name] = [['$file' => $file] + $scenario];
            }
        }

        return $out;
    }

    public function testTheFixtureVersionIsTheOneThisRunnerUnderstands(): void
    {
        foreach (self::FIXTURES as $file) {
            self::assertSame(1, SpecFile::load($file)['version'] ?? null);
        }
        self::assertNotEmpty(self::scenarios());
    }

    /**
     * @param array<string, mixed> $scenario
     */
    #[DataProvider('scenarios')]
    public function testScenario(array $scenario): void
    {
        putenv('TASALIO_KEY');
        $this->transport = $transport = new RecordingTransport();
        foreach (self::list($scenario['respond'] ?? []) as $response) {
            self::assertIsInt($response['status']);
            $headers = \is_array($response['headers'] ?? null) ? $response['headers'] : [];
            /** @var array<string, string> $headers */
            $transport->respond($response['status'], $response['body'] ?? null, $headers, \is_string($response['endpoint'] ?? null) ? $response['endpoint'] : null, \is_int($response['delayMs'] ?? null) ? $response['delayMs'] : 0);
        }
        $this->hostRequests = [];
        $this->logged = [];
        $this->captured = [];
        $this->heartbeat = null;
        $this->clock = new FakeClock();

        $names = ['default'];
        if (\is_array($scenario['clients'] ?? null) && $scenario['clients'] !== []) {
            $names = array_values(array_map(static fn (mixed $name): string => \is_string($name) ? $name : 'default', $scenario['clients']));
        }
        $given = \is_array($scenario['options'] ?? null) ? $scenario['options'] : [];
        $env = \is_array($given['$env'] ?? null) ? $given['$env'] : [];
        $exitCode = null;
        $steps = self::list($scenario['steps'] ?? []);
        try {
            foreach ($env as $variable => $value) {
                putenv($variable.'='.(\is_string($value) ? $value : ''));
            }
            if (array_filter($steps, static fn (array $step): bool => \in_array($step['do'] ?? null, ['signal', 'crash'], true)) !== []) {
                $exitCode = $this->inAProcess($given + ['key' => self::keyFor($names[0])], $steps, $transport);
            } else {
                /** @var \ArrayObject<string, Client> $clients */
                $clients = new \ArrayObject();
                $cron = array_filter($steps, static fn (array $step): bool => ($step['do'] ?? null) === 'scheduledJob' && \is_string(self::list([$step['args'] ?? null])[0][1] ?? null));
                foreach ($names as $name) {
                    $options = $this->options($scenario, $name, $transport, $clients);
                    $clients[$name] = $cron === [] ? new Client($options) : $this->laravel($options);
                }
                $this->closing = [];
                $this->runSteps($clients->getArrayCopy(), $names[0], $steps);
            }
        } finally {
            foreach (array_keys($env) as $variable) {
                putenv((string) $variable);
            }
            if ($this->laravel !== null) {
                $this->laravel->flush();
                $this->laravel = null;
                Container::setInstance(null);
                HandleExceptions::flushState($this);
            }
        }

        $keyToName = [];
        foreach ($names as $name) {
            $keyToName[self::keyFor($name)] = $name;
        }
        $items = [];
        $reports = [];
        $carrying = [];
        foreach ($transport->requests as $request) {
            $client = $keyToName[substr($request['headers']['authorization'] ?? '', 7)] ?? $names[0];
            $body = $request['body'];
            $list = static fn (string $key): array => self::list($body[$key] ?? []);
            if ($request['path'] === '/v1/batch') {
                foreach ($list('batch') as $value) {
                    $items[] = ['client' => $client, 'endpoint' => '/v1/batch', 'kind' => 'item', 'value' => $value];
                }
                foreach ($list('identify') as $value) {
                    $items[] = ['client' => $client, 'endpoint' => '/v1/batch', 'kind' => 'identify', 'value' => $value];
                }
            }
            if ($request['path'] === '/v1/errors') {
                foreach ($list('errors') as $value) {
                    $items[] = ['client' => $client, 'endpoint' => '/v1/errors', 'kind' => 'item', 'value' => $value];
                }
            }
            foreach (['/v1/logs' => ['resourceLogs', 'scopeLogs', 'logRecords'], '/v1/traces' => ['resourceSpans', 'scopeSpans', 'spans']] as $path => [$r, $sc, $rec]) {
                if ($request['path'] !== $path) {
                    continue;
                }
                foreach ($list($r) as $resource) {
                    $flat = self::flatten(\is_array($resource['resource'] ?? null) ? ($resource['resource']['attributes'] ?? []) : []);
                    foreach (self::list($resource[$sc] ?? []) as $scope) {
                        foreach (self::list($scope[$rec] ?? []) as $record) {
                            $record['attributes'] = self::flatten($record['attributes'] ?? []);
                            $record['body'] = \is_array($record['body'] ?? null) ? ($record['body']['stringValue'] ?? null) : null;
                            $items[] = ['client' => $client, 'endpoint' => $path, 'kind' => 'item', 'value' => ['resource' => $flat] + $record];
                        }
                    }
                }
            }
            if ($request['path'] === '/v1/check-ins') {
                $items[] = ['client' => $client, 'endpoint' => '/v1/check-ins', 'kind' => 'checkIn', 'value' => $body];
            }
            if (str_starts_with($request['path'], '/v1/check-ins/')) {
                $parts = explode('/', substr($request['path'], \strlen('/v1/check-ins/')), 2);
                parse_str((string) parse_url($request['url'], \PHP_URL_QUERY), $query);
                $value = ['token' => $parts[0], 'signal' => $parts[1] ?? '', 'rid' => $query['rid'] ?? null, 'body' => $body['text'] ?? '', 'authorization' => $request['headers']['authorization'] ?? null];
                $items[] = ['client' => $names[0], 'endpoint' => '/v1/check-ins', 'kind' => 'ping', 'value' => $value];
            }
            if ($list('batch') !== [] || $list('identify') !== [] || $list('errors') !== [] || \in_array($request['path'], ['/v1/logs', '/v1/traces', '/v1/check-ins'], true)) {
                $carrying[] = ['client' => $client, 'endpoint' => $request['path']];
            }
            $report = $body['client_report'] ?? null;
            if (\is_array($report)) {
                array_push($reports, ...self::list($report['discarded'] ?? []));
            }
        }

        $expect = \is_array($scenario['expect'] ?? null) ? $scenario['expect'] : [];
        $find = function (array $match, int $from = 0) use ($items, $names): ?int {
            foreach (['checkIn', 'ping'] as $kind) {
                if (isset($match[$kind])) {
                    $match = ['endpoint' => '/v1/check-ins', 'kind' => $kind, 'item' => $match[$kind]] + $match;
                }
            }
            $kind = isset($match['identify']) ? 'identify' : ($match['kind'] ?? 'item');
            foreach ($items as $index => $item) {
                if ($index < $from || $item['endpoint'] !== $match['endpoint'] || $item['client'] !== ($match['client'] ?? $names[0]) || $item['kind'] !== $kind) {
                    continue;
                }
                foreach (\is_array($match['same'] ?? null) ? $match['same'] : [] as $field => $name) {
                    if (!\is_string($name) || !\array_key_exists($name, $this->captured) || ($item['value'][$field] ?? null) !== $this->captured[$name]) {
                        continue 2;
                    }
                }
                foreach (\is_array($match['differs'] ?? null) ? $match['differs'] : [] as $field => $name) {
                    if (!\is_string($name) || !isset($item['value'][$field]) || $item['value'][$field] === ($this->captured[$name] ?? null)) {
                        continue 2;
                    }
                }
                if (!$this->wireMatches($match[$kind === 'identify' ? 'identify' : 'item'] ?? [], $item['value'])) {
                    continue;
                }
                if (\is_array($match['maxTopLevelKeys'] ?? null)) {
                    $keys = [];
                    $fields = \is_array($match['maxTopLevelKeys']['of'] ?? null) ? $match['maxTopLevelKeys']['of'] : [];
                    foreach (array_filter($fields, \is_string(...)) as $field) {
                        foreach (array_keys(\is_array($item['value'][$field] ?? null) ? $item['value'][$field] : []) as $key) {
                            $keys[$key] = true;
                        }
                    }
                    if (\count($keys) > $match['maxTopLevelKeys']['max']) {
                        continue;
                    }
                }

                foreach (\is_array($match['capture'] ?? null) ? $match['capture'] : [] as $field => $name) {
                    $this->captured[\is_string($name) ? $name : ''] = $item['value'][$field] ?? null;
                }

                return $index;
            }

            return null;
        };

        // In heartbeats.json each entry matches an item sent after the one the entry before it matched.
        $ordered = $scenario['$file'] === 'fixtures/heartbeats.json';
        $from = 0;
        foreach (self::list($expect['sent'] ?? []) as $match) {
            $at = $find($match, $from);
            self::assertNotNull($at, 'sent '.json_encode($match).' in '.json_encode(array_column($items, 'value')));
            $from = $ordered ? $at + 1 : 0;
        }
        foreach (self::list($expect['notSent'] ?? []) as $match) {
            self::assertNull($find($match), 'not sent '.json_encode($match));
        }
        foreach (\is_array($expect['neverSent'] ?? null) ? $expect['neverSent'] : [] as $secret) {
            self::assertIsString($secret);
            $secret = str_replace('$key', self::keyFor($names[0]), $secret);
            foreach ($transport->requests as $request) {
                self::assertStringNotContainsString($secret, $request['raw'], "\"{$secret}\" was sent to {$request['path']}");
            }
        }
        foreach (\is_array($expect['bodies'] ?? null) ? $expect['bodies'] : [] as $endpoint => $match) {
            $bodies = array_column(array_filter($transport->requests, static fn (array $r): bool => $r['path'] === (string) $endpoint), 'body');
            self::assertNotSame([], $bodies, "no request to {$endpoint}");
            foreach ($bodies as $body) {
                self::assertTrue($this->wireMatches($match, $body), "a body sent to {$endpoint}: ".json_encode($body));
            }
        }
        foreach (\is_array($expect['itemCount'] ?? null) ? $expect['itemCount'] : [] as $endpoint => $count) {
            self::assertIsInt($count);
            self::assertCount($count, array_filter($items, static fn (array $i): bool => $i['endpoint'] === $endpoint && $i['kind'] === 'item'), "items sent to {$endpoint}");
        }
        if (isset($expect['first'])) {
            self::assertSame($expect['first'], $carrying[0]['endpoint'] ?? null, 'the first request that carries a record');
        }
        if (isset($expect['exitCode'])) {
            self::assertSame($expect['exitCode'], $exitCode, 'the exit code');
        }
        $requests = \is_array($expect['requests'] ?? null) ? $expect['requests'] : [];
        foreach ($requests as $endpoint => $count) {
            self::assertIsInt($count);
            $matching = array_filter($carrying, static fn (array $r): bool => $r['endpoint'] === (string) $endpoint && $r['client'] === $names[0]);
            self::assertCount($count, $matching, "requests to {$endpoint}");
        }
        $errorCounts = \is_array($expect['errorCount'] ?? null) ? $expect['errorCount'] : [];
        foreach ($errorCounts as $message => $count) {
            self::assertIsInt($count);
            $sent = array_filter($items, static fn (array $i): bool => $i['endpoint'] === '/v1/errors' && self::firstMessage($i['value']) === (string) $message);
            self::assertCount($count, $sent, "occurrences of \"{$message}\"");
        }
        if (isset($expect['spanCount'])) {
            self::assertIsInt($expect['spanCount']);
            self::assertCount($expect['spanCount'], array_filter($items, static fn (array $i): bool => $i['endpoint'] === '/v1/traces'));
        }
        foreach (self::list($expect['hostRequests'] ?? []) as $expected) {
            $sent = array_values(array_filter($this->hostRequests, static fn (array $r): bool => $r['url'] === $expected['url']));
            self::assertCount(1, $sent, 'host request to '.json_encode($expected['url']));
            self::assertTrue($this->wireMatches($expected['headers'] ?? [], $sent[0]['headers']), 'headers '.json_encode($sent[0]['headers']));
        }
        foreach (\is_array($expect['logged'] ?? null) ? $expect['logged'] : [] as $level) {
            self::assertContains($level === 'warn' ? 'warning' : $level, $this->logged, 'logged');
        }
        foreach (self::list($expect['report'] ?? []) as $entry) {
            self::assertNotSame([], array_filter($reports, fn (array $report): bool => $this->wireMatches($entry, $report)), 'client report '.json_encode($entry).' in '.json_encode($reports));
        }
    }

    /**
     * @param array<string, mixed>         $scenario
     * @param \ArrayObject<string, Client> $clients  the clients as they are made, for a hook that calls its own
     *
     * @return array<string, mixed>
     */
    private function options(array $scenario, string $name, RecordingTransport $transport, \ArrayObject $clients): array
    {
        $given = \is_array($scenario['options'] ?? null) ? $scenario['options'] : [];
        $hooks = $given['hooks'] ?? null;
        $key = \array_key_exists('key', $given) ? $given['key'] : self::keyFor($name);
        $chatty = ($given['$runtime'] ?? null) === 'chattyHttp';
        $hooked = ($given['logger'] ?? null) === 'hooked';
        unset($given['hooks'], $given['key'], $given['$env'], $given['$runtime'], $given['logger']);
        // The application's logger, which the SDK hooks: what is written to it becomes a log record.
        $appLog = static function (string $level, string $message) use ($clients, $name): void {
            ($clients[$name] ?? null)?->log($level, $message);
        };

        $options = ['transport' => $transport, 'clock' => $this->clock->clock, 'logger' => function (string $level, string $message) use ($hooked, $appLog): void {
            $this->logged[] = $level;
            if ($hooked) {
                $appLog($level, $message);
            }
        }, 'autoFlush' => false, 'shutdownTimeoutMs' => 10_000];
        if ($chatty) {
            $options['transport'] = new class($transport, $appLog) implements Transport {
                public function __construct(private readonly Transport $inner, private readonly \Closure $log)
                {
                }

                public function send(string $url, array $headers, string $body, int $timeoutMs): Response
                {
                    ($this->log)('debug', 'POST '.$url);

                    return $this->inner->send($url, $headers, $body, $timeoutMs);
                }
            };
        }
        foreach ($given as $option => $value) {
            $options[(string) $option] = $value;
        }
        if ($key !== null) {
            $options['key'] = $key;
        }
        if ($hooks === 'poisonProperty') {
            // A value JSON cannot encode, added at the top level where no normaliser looks again.
            $options['beforeTrack'] = static fn (array $event): array => ($event['name'] ?? null) === 'poison' ? [...$event, 'poison' => \NAN] : $event;
        }
        if ($hooks === 'addSecret') {
            $options['beforeTrack'] = static fn (array $event): array => ['payload' => ['note' => self::SECRET]] + $event;
            $options['beforeSend'] = static function (array $event): array {
                if (\is_array($event['exceptions'] ?? null) && \is_array($event['exceptions'][0] ?? null)) {
                    $event['exceptions'][0]['value'] = self::SECRET;
                }

                return $event;
            };
        }

        return $options;
    }

    /**
     * A scenario that ends its process, run in one. Its requests are replayed into $transport, and its
     * exit code comes back as a shell would report it.
     *
     * @param array<array-key, mixed>    $options
     * @param list<array<string, mixed>> $steps
     */
    private function inAProcess(array $options, array $steps, RecordingTransport $transport): int
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'tasalio-scenario');
        try {
            $process = proc_open([\PHP_BINARY, __DIR__.'/../Fixtures/scenario-child.php', json_encode(['options' => $options, 'steps' => $steps], \JSON_THROW_ON_ERROR), $log], [1 => ['file', \PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'], 2 => ['file', \PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']], $pipes);
            self::assertIsResource($process);
            do {
                usleep(10_000);
                $status = proc_get_status($process);
            } while ($status['running']);
            proc_close($process);
            foreach (file($log, \FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                $request = json_decode($line, true, 8, \JSON_THROW_ON_ERROR);
                $headers = [];
                foreach (\is_array(Wire::get($request, 'headers')) ? Wire::get($request, 'headers') : [] as $name => $value) {
                    $headers[(string) $name] = \is_string($value) ? $value : '';
                }
                $url = Wire::get($request, 'url');
                $body = Wire::get($request, 'body');
                $transport->send(\is_string($url) ? $url : '', $headers, (string) base64_decode(\is_string($body) ? $body : '', true), 0);
            }

            return $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];
        } finally {
            @unlink($log);
        }
    }

    /**
     * @param array<string, Client>      $clients
     * @param list<array<string, mixed>> $steps
     */
    private function runSteps(array $clients, string $fallback, array $steps): ?Returned
    {
        foreach ($steps as $step) {
            $result = $this->runStep($clients, $fallback, $step);
            if ($result !== null) {
                return $result;
            }
        }

        return null;
    }

    /**
     * @param array<string, Client> $clients
     * @param array<string, mixed>  $step
     */
    private function runStep(array $clients, string $fallback, array $step): ?Returned
    {
        $do = \is_string($step['do'] ?? null) ? $step['do'] : '';
        $clientName = \is_string($step['client'] ?? null) ? $step['client'] : $fallback;
        $client = $clients[$clientName];
        $args = \is_array($step['args'] ?? null) ? array_values($step['args']) : [];
        $nested = fn (): ?Returned => $this->runSteps($clients, $fallback, self::list($step['steps'] ?? []));

        if ($do === 'value') {
            return new Returned($args[0] ?? null);
        }
        if ($do === 'throw') {
            throw new \RuntimeException(\is_string($args[0] ?? null) ? $args[0] : 'thrown');
        }
        if ($do === 'yield') {
            if (\Fiber::getCurrent() !== null) {
                \Fiber::suspend();
            }

            return null;
        }
        if ($do === 'parallel') {
            $fibers = [];
            foreach (self::list($step['branches'] ?? []) as $branch) {
                $fibers[] = new \Fiber(fn () => $this->runSteps($clients, $fallback, self::list($branch)));
            }
            foreach ($fibers as $fiber) {
                $fiber->start();
            }
            do {
                $running = false;
                foreach ($fibers as $fiber) {
                    if ($fiber->isSuspended()) {
                        $fiber->resume();
                    }
                    $running = $running || !$fiber->isTerminated();
                }
            } while ($running);

            return null;
        }
        if ($do === 'advance') {
            for ($left = (\is_int($args[0] ?? null) ? $args[0] : 0) / 1000; $left > 0; --$left) {
                $this->clock->ahead += min(1.0, $left);
                foreach ($clients as $each) {
                    $each->sendQueued();
                }
            }

            return null;
        }
        if ($do === 'scheduledJob') {
            $this->scheduledJob($client, \is_string($args[0] ?? null) ? $args[0] : '', $args[1] ?? null, \is_string($args[2] ?? null) ? $args[2] : null, $nested);

            return null;
        }
        if ($do === 'heartbeat.tick' || $do === 'heartbeat.stop') {
            self::assertNotNull($this->heartbeat);
            $do === 'heartbeat.tick' ? $this->heartbeat->tick() : $this->heartbeat->stop();

            return null;
        }
        if ($do === 'repeat') {
            for ($i = 0; $i < (\is_int($args[0] ?? null) ? $args[0] : 0); ++$i) {
                $nested();
            }

            return null;
        }
        if ($do === 'request') {
            $request = self::list([$args[0] ?? null])[0] ?? [];
            $client->startRequest($request);
            try {
                return $nested();
            } finally {
                $client->endRequest(\is_int($request['status'] ?? null) ? $request['status'] : 200);
            }
        }
        if ($do === 'hostFetch') {
            // What the HTTP client integrations do around each outgoing request.
            $url = \is_string($args[0] ?? null) ? $args[0] : '';
            $span = $client->openSpan('GET', ['kind' => Span::CLIENT, 'attributes' => ['http.request.method' => 'GET', 'url.full' => $url, 'server.address' => (string) parse_url($url, \PHP_URL_HOST)]]);
            $given = \is_array($args[1] ?? null) ? $args[1] : [];
            $this->hostRequests[] = ['url' => $url, 'headers' => [...$given, ...$client->outgoingHeaders($url, $span, $given)]];
            $span->setAttribute('http.response.status_code', 200)->end();

            return null;
        }
        if (str_starts_with($do, 'logger.')) {
            $level = substr($do, 7);
            $client->logger()->{$level}(...$this->arguments($do, $args, $clientName));

            return null;
        }
        if ($do === 'awaitClose') {
            if (\array_key_exists('returns', $step)) {
                self::assertSame($step['returns'], $this->closing[$clientName] ?? null, 'awaitClose returns');
            }

            return null;
        }

        $result = null;
        $threw = null;
        $started = hrtime(true);
        $waited = $this->transport->waitedMs;
        try {
            if ($do === 'withScope') {
                $result = $client->withScope(static fn () => $nested())?->value;
            } elseif ($do === 'startSpan' || $do === 'withHeartbeat') {
                $options = [];
                foreach (\is_array($args[1] ?? null) ? $args[1] : [] as $name => $value) {
                    $options[(string) $name] = $value;
                }
                $name = \is_string($args[0] ?? null) ? $args[0] : '';
                $work = static fn () => $nested()?->value;
                // The fixture's options as they are, past the documented shape.
                $result = $do === 'startSpan' ? $client->startSpan($name, $work, $options) : (new \ReflectionMethod($client, 'withHeartbeat'))->invoke($client, $name, $work, $options);
            } elseif ($do === 'startHeartbeat') {
                $heartbeat = (new \ReflectionMethod($client, 'startHeartbeat'))->invoke($client, ...$args);
                self::assertInstanceOf(Heartbeat::class, $heartbeat);
                $this->heartbeat = $heartbeat;
            } elseif ($do === 'enterScope') {
                // A request boundary, entered inside its own unit of work as a framework hook would be.
                $result = $client->withScope(static function () use ($client, $nested) {
                    $client->enterScope();

                    return $nested();
                })?->value;
            } else {
                $result = $client->{$do}(...$this->arguments($do, $args, $clientName));
                if ($do === 'close') {
                    $this->closing[$clientName] = $result;
                }
            }
        } catch (\Throwable $error) {
            $threw = $error;
        }

        if (\is_int($step['withinMs'] ?? null)) {
            self::assertLessThan($step['withinMs'], (hrtime(true) - $started) / 1e6 + $this->transport->waitedMs - $waited, "{$do} waited, on the network or otherwise");
        }
        if (isset($step['throws'])) {
            self::assertSame($step['throws'], $threw?->getMessage(), "{$do} throws");
        } elseif ($threw !== null) {
            throw $threw;
        }
        if (\array_key_exists('returns', $step) && ($step['await'] ?? true) !== false) {
            self::assertSame($step['returns'], $result, "{$do} returns");
        }

        return null;
    }

    /**
     * A Laravel application with the integration on, and its client.
     *
     * @param array<string, mixed> $options
     */
    private function laravel(array $options): Client
    {
        $base = sys_get_temp_dir().'/tasalio-scenario-laravel-'.getmypid();
        foreach (['bootstrap/cache', 'storage/framework/cache', 'storage/logs'] as $dir) {
            @mkdir($base.'/'.$dir, 0o777, true);
        }
        $app = $this->laravel = Application::configure($base)->withExceptions()->withProviders([TasalioServiceProvider::class])->create();
        // `heartbeats` the way an app sets it: config/tasalio.php, from TASALIO_HEARTBEATS.
        $heartbeats = $options['heartbeats'] ?? null;
        unset($options['heartbeats']);
        $app->beforeBootstrapping(RegisterProviders::class, static function (Application $app) use ($options, $heartbeats): void {
            $app->make(Repository::class)->set('tasalio', ['enabled' => true, 'heartbeats' => $heartbeats, 'options' => $options]);
            $app->make(Repository::class)->set('cache.default', 'array');
            $app->make(Repository::class)->set('logging.default', 'null');
        });
        $app->make(ConsoleKernel::class)->bootstrap();

        return $app->make(Client::class);
    }

    /**
     * @param \Closure(): ?Returned $body
     */
    private function scheduledJob(Client $client, string $name, mixed $schedule, ?string $handle, \Closure $body): void
    {
        if (\is_string($schedule)) {
            self::assertNotNull($this->laravel);
            $task = $this->laravel->make(Schedule::class)->call(static fn () => $body())->name($name)->cron($schedule);
            if ($handle !== null) {
                $task->tasalioMonitor($handle); // @phpstan-ignore method.notFound (a macro)
            }
            Date::setTestNow((new CronExpression($schedule))->getNextRunDate());
            try {
                $this->laravel->make(ConsoleKernel::class)->call('schedule:run');
            } finally {
                Date::setTestNow();
            }

            return;
        }
        $every = Wire::get($schedule, 'every');
        self::assertIsInt($every);
        $provider = new class implements ScheduleProviderInterface {
            public function getSchedule(): SymfonySchedule
            {
                return new SymfonySchedule();
            }
        };
        $subscriber = new TasalioSubscriber($client, [], $handle === null ? [] : [ScheduledJob::class => $handle]);
        $at = new \DateTimeImmutable();
        $context = new MessageContext('default', $name, new PeriodicalTrigger($every), $at, $at->modify("+{$every} seconds"));
        $message = new ScheduledJob();
        $subscriber->scheduled(new PreRunEvent($provider, $context, $message));
        $body();
        $subscriber->scheduledDone(new PostRunEvent($provider, $context, $message, null));
    }

    /**
     * The fixture's JSON arguments, as PHP calls them.
     *
     * @param list<mixed> $args
     *
     * @return list<mixed>
     */
    private function arguments(string $do, array $args, string $client): array
    {
        $expand = static function (mixed $value) use (&$expand, $client): mixed {
            if (\is_array($value)) {
                return array_map($expand, $value);
            }
            if (!\is_string($value)) {
                return $value;
            }
            if (preg_match('/^error\((.*)\)$/', $value, $m) === 1) {
                return new \RuntimeException($m[1]);
            }
            if (preg_match('/^props\((\d+)\)$/', $value, $m) === 1) {
                $props = [];
                for ($i = 0; $i < (int) $m[1]; ++$i) {
                    $props["p{$i}"] = 'v';
                }

                return $props;
            }
            $value = preg_replace_callback('/repeat\(([^,]*),(\d+)\)/', static fn (array $m): string => str_repeat($m[1], (int) $m[2]), $value) ?? $value;

            return str_replace('$key', self::keyFor($client), $value);
        };

        return array_map(static function (mixed $value, int $index) use ($do, $expand): mixed {
            // Skipped optional positions are written as null; identify's arrays mean "not given".
            return $do === 'identify' && $index > 0 && $value === null ? [] : $expand($value);
        }, $args, array_keys($args));
    }

    /** Partial deep match. null means absent or empty; lists match element-wise from the start. */
    private function wireMatches(mixed $expected, mixed $actual): bool
    {
        if ($expected === null) {
            return $actual === null || $actual === '' || $actual === [];
        }
        if ($expected === 'any') {
            return $actual !== null && $actual !== '';
        }
        if (\is_array($expected) && array_keys($expected) === ['contains']) {
            return \is_string($actual) && \is_string($expected['contains']) && str_contains($actual, $expected['contains']);
        }
        if (\is_array($expected) && array_keys($expected) === ['pattern']) {
            return \is_string($actual) && \is_string($expected['pattern']) && preg_match('~'.str_replace('~', '\~', $expected['pattern']).'~u', $actual) === 1;
        }
        if (\is_array($expected) && array_keys($expected) === ['equals']) {
            return \is_string($expected['equals']) && \array_key_exists($expected['equals'], $this->captured) && $actual === $this->captured[$expected['equals']];
        }
        if (\is_array($expected) && array_is_list($expected) && $expected !== []) {
            if (!\is_array($actual)) {
                return false;
            }
            foreach ($expected as $index => $value) {
                if (!$this->wireMatches($value, $actual[$index] ?? null)) {
                    return false;
                }
            }

            return true;
        }
        if (\is_array($expected)) {
            if (!\is_array($actual)) {
                return array_filter($expected, static fn (mixed $v): bool => $v !== null) === [];
            }
            foreach ($expected as $key => $value) {
                // Header names compare without case, and the SDK sends them lowercased.
                if (!$this->wireMatches($value, $actual[$key] ?? $actual[strtolower((string) $key)] ?? null)) {
                    return false;
                }
            }

            return true;
        }

        return $expected === $actual;
    }

    /**
     * An error's message: `exceptions[0].value`.
     *
     * @param array<string, mixed> $error
     */
    private static function firstMessage(array $error): ?string
    {
        $exceptions = $error['exceptions'] ?? null;
        $first = \is_array($exceptions) ? ($exceptions[0] ?? null) : null;

        return \is_array($first) && \is_string($first['value'] ?? null) ? $first['value'] : null;
    }

    /**
     * OTLP attributes as a plain map.
     *
     * @return array<string, mixed>
     */
    private static function flatten(mixed $attributes): array
    {
        $out = [];
        foreach (self::list($attributes) as $pair) {
            $value = \is_array($pair['value'] ?? null) ? $pair['value'] : [];
            $out[\is_string($pair['key'] ?? null) ? $pair['key'] : ''] = match (true) {
                is_numeric($value['intValue'] ?? null) => (int) $value['intValue'],
                default => reset($value),
            };
        }

        return $out;
    }

    private static function keyFor(string $name): string
    {
        return "tsl_sk_scenario_{$name}";
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function list(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            if (\is_array($item)) {
                /** @var array<string, mixed> $item */
                $out[] = $item;
            }
        }

        return $out;
    }
}

/** A Symfony Scheduler message, for a job the scenario runs on an interval. */
final class ScheduledJob
{
}

/** The value a nested `value` step asked the enclosing callback to return. */
final class Returned
{
    public function __construct(public readonly mixed $value)
    {
    }
}
