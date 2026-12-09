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
        $results = SelfTest::run($client);
        if ($this->option('json')) {
            $this->line((string) json_encode($results, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
        } else {
            foreach ($results as $result) {
                $this->line(match ($result['ok']) {
                    true => '<info>ok</info>   ', false => '<error>fail</error> ', null => '<comment>off</comment>  '
                }.str_pad($result['signal'], 6).$result['detail']);
            }
        }

        return \in_array(false, array_column($results, 'ok'), true) ? self::FAILURE : self::SUCCESS;
    }
}
