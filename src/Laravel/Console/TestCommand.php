<?php

declare(strict_types=1);

namespace Tasalio\Laravel\Console;

use Illuminate\Console\Command;
use Tasalio\Client;
use Tasalio\Internal\SelfTest;

/** @internal wired up by the bundle or the service provider */
final class TestCommand extends Command
{
    protected $signature = 'tasalio:test {--json : Print the answer as JSON}';

    protected $description = 'Send a test error, event, log line and span to Tasalio, and say which arrived';

    public function handle(Client $client): int
    {
        $key = config('tasalio.key');
        $results = SelfTest::run($client, \is_string($key) ? $key : '');
        if ($this->option('json')) {
            $this->line((string) json_encode($results, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
        } else {
            foreach ($results as $result) {
                $this->line(($result['ok'] ? '<info>ok</info>   ' : '<error>fail</error> ').str_pad($result['signal'], 6).$result['detail']);
            }
        }

        return array_filter($results, static fn (array $r): bool => !$r['ok']) === [] ? self::SUCCESS : self::FAILURE;
    }
}
