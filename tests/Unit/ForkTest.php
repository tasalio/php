<?php

declare(strict_types=1);

namespace Tasalio\Tests\Unit;

use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tasalio\Client;
use Tasalio\Tests\Support\IngestServer;
use Tasalio\Tests\Support\Wire;

/** `pcntl_fork()`: the child sends what it captured on its own connection, and the parent keeps what it held. */
#[RequiresFunction('pcntl_fork')]
final class ForkTest extends TestCase
{
    use IngestServer;

    public function testParentAndChildEachDeliverTheirOwn(): void
    {
        $client = new Client(['key' => 'tsl_sk_fork', 'host' => 'http://127.0.0.1:'.self::$port.'/ok', 'autoFlush' => false, 'logger' => static function (): void {}]);
        $client->track('before_fork');
        self::assertTrue($client->flush());
        $client->track('parent_held');

        $pid = pcntl_fork();
        if ($pid === 0) {
            $client->track('child_ran');
            $ok = $client->flush();
            // Not exit(): PHPUnit's shutdown in the child would report on the parent's tests.
            posix_kill((int) getmypid(), $ok ? \SIGKILL : \SIGTERM);
        }
        $status = 0;
        pcntl_waitpid($pid, $status);
        self::assertIsInt($status);
        self::assertTrue(pcntl_wifsignaled($status) && pcntl_wtermsig($status) === \SIGKILL, 'the child could not send');
        self::assertTrue($client->flush());

        $names = [];
        foreach (self::hits() as $hit) {
            $batch = Wire::get($hit, 'body', 'batch');
            foreach (\is_array($batch) ? $batch : [] as $event) {
                $names[] = Wire::get($event, 'name');
            }
        }
        sort($names);
        self::assertSame(['before_fork', 'child_ran', 'parent_held'], $names);
    }

    /** Console frameworks install their handler when a command starts, and call the one that was there. */
    public function testASignalTheAppHandlesAfterTheClientWasMadeIsLeftToIt(): void
    {
        $script = <<<'PHP'
            require $argv[1];
            $client = new Tasalio\Client(['key' => 'tsl_sk_signal', 'host' => 'http://127.0.0.1:1']);
            $before = pcntl_signal_get_handler(SIGTERM);
            pcntl_signal(SIGTERM, static function (int $signal) use ($before): void {
                $before($signal);
                echo 'the app stops when it is ready';
            });
            posix_kill(getmypid(), SIGTERM);
            exit(0);
            PHP;
        $child = new Process([\PHP_BINARY, '-r', $script, \dirname(__DIR__, 2).'/vendor/autoload.php']);
        $child->run();

        self::assertSame([0, 'the app stops when it is ready'], [$child->getExitCode(), $child->getOutput()], $child->getErrorOutput());
    }
}
