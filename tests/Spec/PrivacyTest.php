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
            'redactValues' => $case['redactValues'] ?? [], 'redactEnvValues' => false,
        ]);
        $in = $case['in'];
        $out = $case['out'] ?? null;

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
            case 'text':
                self::assertIsString($in);
                $client->track('seen', ['v' => $in]);
                $client->addBreadcrumb(['message' => $in]);
                $client->setTag('t', $in);
                $client->captureException(new \RuntimeException($in));
                $client->log('info', $in);
                $client->startSpan($in, static fn (): null => null);
                $client->flush();
                $error = $transport->records('/v1/errors', 'errors')[0] ?? null;
                self::assertSame($out, Wire::get($transport->records('/v1/batch', 'batch'), 0, 'payload', 'v'));
                self::assertSame($out, Wire::get($error, 'exceptions', 0, 'value'));
                self::assertSame($out, Wire::get($error, 'breadcrumbs', 0, 'message'));
                self::assertSame($out, Wire::get($error, 'tags', 't'));
                self::assertSame($out, Wire::get($transport->logs()[0] ?? null, 'body', 'stringValue'));
                self::assertSame($out, Wire::get($transport->spans()[0] ?? null, 'name'));
                break;
            case 'key':
                self::assertIsString($in);
                if (isset($case['framework'])) {
                    // What the Laravel and Symfony adapters hand over from `$dontFlash` and `password_parameter`.
                    self::assertContains(Wire::get($case['framework'], 'name'), ['laravel', 'symfony']);
                    $list = Wire::get($case['framework'], 'list');
                    self::assertIsArray($list);
                    $client->redactKeys($list);
                }
                $client->track('seen', [$in => 'kept']);
                $client->flush();
                self::assertSame($case['filtered'] === true ? '[Filtered]' : 'kept', Wire::get($transport->records('/v1/batch', 'batch'), 0, 'payload', $in));
                break;
            case 'url':
                self::assertIsString($in);
                self::assertSame($out, Privacy::url($in));
                break;
            default:
                self::fail('an unknown kind of case: '.json_encode($case['kind']));
        }
    }
}
