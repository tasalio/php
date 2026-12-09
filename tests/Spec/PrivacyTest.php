<?php

declare(strict_types=1);

namespace Tasalio\Tests\Spec;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tasalio\Client;
use Tasalio\Internal\Privacy;
use Tasalio\Tests\Support\RecordingTransport;
use Tasalio\Tests\Support\Wire;

/** Every case in `spec/fixtures/privacy.json`: headers and paths as the client sends them, URLs as the HTTP client spans reduce them. */
final class PrivacyTest extends TestCase
{
    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function cases(): array
    {
        return SpecFile::cases('fixtures/privacy.json');
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testSendsWhatTheSpecSays(array $case): void
    {
        $transport = new RecordingTransport();
        $client = new Client([
            'key' => 'tsl_sk_test', 'transport' => $transport, 'autoFlush' => false, 'tracesSampleRate' => 1.0, 'logger' => static function (): void {},
            'sendDefaultPii' => $case['sendDefaultPii'] ?? false, 'redactedKeys' => $case['redactedKeys'] ?? [],
        ]);
        $in = $case['in'];
        $out = $case['out'];

        switch ($case['kind']) {
            case 'headers':
                self::assertIsArray($in);
                self::assertIsArray($out);
                $client->startRequest(['method' => 'GET', 'path' => '/', 'headers' => $in]);
                $client->captureException(new \RuntimeException('boom'));
                $client->flush();
                self::assertEquals(array_change_key_case($out), Wire::get($transport->records('/v1/errors', 'errors'), 0, 'request', 'headers'));
                break;
            case 'path':
                self::assertIsString($in);
                $client->startRequest(['method' => 'GET', 'path' => $in]);
                $client->captureException(new \RuntimeException('boom'));
                $client->endRequest(200);
                $client->flush();
                self::assertSame($out, Wire::get($transport->records('/v1/errors', 'errors'), 0, 'request', 'url'));
                self::assertSame($out, Wire::attribute($transport->spans()[0] ?? null, 'url.path'));
                break;
            default:
                self::assertIsString($in);
                self::assertSame($out, Privacy::url($in));
        }
    }
}
