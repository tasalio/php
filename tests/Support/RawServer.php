<?php

declare(strict_types=1);

namespace Tasalio\Tests\Support;

use PHPUnit\Framework\Attributes\After;

/** `tests/Fixtures/raw-server.php` for the length of one test: a socket that misbehaves one way. */
trait RawServer
{
    /** @var list<resource> */
    private array $rawServers = [];

    /** The host of a server in $mode. */
    private function rawServer(string $mode, int $ms = 0): string
    {
        $process = proc_open([\PHP_BINARY, __DIR__.'/../Fixtures/raw-server.php', $mode, (string) $ms], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $this->rawServers[] = $process;

        return 'http://127.0.0.1:'.trim((string) fgets($pipes[1]));
    }

    #[After]
    protected function stopRawServers(): void
    {
        foreach ($this->rawServers as $process) {
            proc_terminate($process);
            proc_close($process);
        }
        $this->rawServers = [];
    }
}
