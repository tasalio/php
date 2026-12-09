<?php

declare(strict_types=1);

namespace Tasalio\Tests\Support;

/**
 * `tests/Fixtures/ingest-router.php` under `php -S`, for the length of one test class.
 */
trait IngestServer
{
    private const NULL = \PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';

    /** @var resource|null */
    private static $server;
    private static int $port = 0;
    private static string $log = '';

    public static function setUpBeforeClass(): void
    {
        self::$port = self::freePort();
        $log = tempnam(sys_get_temp_dir(), 'tasalio-router-');
        self::assertIsString($log);
        self::$log = $log;

        $env = getenv();
        $env['TASALIO_TEST_LOG'] = self::$log;
        // Several workers, so a stalled request does not hold up the next test's.
        $env['PHP_CLI_SERVER_WORKERS'] = '4';
        $command = [\PHP_BINARY, '-S', '127.0.0.1:'.self::$port, __DIR__.'/../Fixtures/ingest-router.php'];
        if (\PHP_OS_FAMILY !== 'Windows') {
            // The server's workers are its children and outlive it, so it runs in a process group of
            // its own, which one signal stops whole.
            $command = [\PHP_BINARY, '-r', 'posix_setsid(); proc_close(proc_open(array_slice($argv, 1), [], $pipes));', '--', ...$command];
        }
        $server = proc_open(
            $command,
            [0 => ['file', self::NULL, 'r'], 1 => ['file', self::NULL, 'w'], 2 => ['file', self::NULL, 'w']],
            $pipes,
            null,
            $env,
        );
        self::assertIsResource($server);
        self::$server = $server;

        $until = microtime(true) + 5;
        while (microtime(true) < $until) {
            $socket = @fsockopen('127.0.0.1', self::$port, $errno, $error, 0.1);
            if (\is_resource($socket)) {
                fclose($socket);

                return;
            }
            usleep(50_000);
        }
        self::fail('the test server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (\is_resource(self::$server)) {
            if (\PHP_OS_FAMILY === 'Windows') {
                proc_terminate(self::$server);
            } else {
                posix_kill(-proc_get_status(self::$server)['pid'], 15);
            }
            proc_close(self::$server);
        }
        if (is_file(self::$log)) {
            unlink(self::$log);
        }
    }

    /** php -S on Windows answers one request at a time, so one left stalling holds up the tests after it. */
    private static function stallsTheServer(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('php -S on Windows serves one request at a time');
        }
    }

    protected function setUp(): void
    {
        file_put_contents(self::$log, '');
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function hits(): array
    {
        $hits = [];
        foreach (file(self::$log, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $hit = json_decode($line, true, 512, \JSON_THROW_ON_ERROR);
            self::assertIsArray($hit);
            /** @var array<string, mixed> $hit */
            $hits[] = $hit;
        }

        return $hits;
    }
}
