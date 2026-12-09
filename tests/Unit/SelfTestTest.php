<?php

declare(strict_types=1);

namespace Tasalio\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tasalio\Client;
use Tasalio\Internal\SelfTest;
use Tasalio\Tests\Support\RecordingTransport;

/** `tasalio:test` answers from what the client does, not from what the environment holds. */
final class SelfTestTest extends TestCase
{
    protected function setUp(): void
    {
        putenv('TASALIO_KEY');
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return list<string>
     */
    private static function lines(array $options): array
    {
        $results = SelfTest::run(new Client(['logger' => static function (): void {}, 'autoFlush' => false, ...$options]));

        return array_map(static fn (array $r): string => match ($r['ok']) {
            true => 'ok', false => 'fail', null => 'off'
        }.' '.$r['signal'].' '.$r['detail'], $results);
    }

    public function testAClientThatSendsNothingFailsAndSaysWhy(): void
    {
        self::assertSame(['fail setup nothing was sent: Tasalio is switched off (enabled is false)'], self::lines(['key' => 'tsl_sk_unit', 'enabled' => false]));
        self::assertSame(['fail setup nothing was sent: Tasalio is switched off (enabled is false)'], self::lines(['enabled' => false]));
        self::assertSame(['fail setup nothing was sent: the key is missing, set TASALIO_KEY'], self::lines([]));
    }

    public function testEachSignalIsSentAndAnswersForItself(): void
    {
        $transport = new RecordingTransport();
        $transport->respond(400, ['error' => 'bad_request'], [], '/v1/logs');

        self::assertSame(
            ['ok error accepted', 'ok event accepted', 'fail log not accepted; run with TASALIO_DEBUG=1 to see why', 'ok span accepted'],
            self::lines(['key' => 'tsl_sk_unit', 'transport' => $transport]),
        );
        self::assertSame(['/v1/errors', '/v1/batch', '/v1/logs', '/v1/batch', '/v1/traces'], array_column($transport->requests, 'path'), 'the second batch is the count of the refused line');
    }

    public function testAPublicKeySendsNoLogsOrSpans(): void
    {
        $transport = new RecordingTransport();

        self::assertSame(
            ['ok error accepted', 'ok event accepted', 'fail log not sent: logs and spans need the secret key (tsl_sk_…)', 'fail span not sent: logs and spans need the secret key (tsl_sk_…)'],
            self::lines(['key' => 'tsl_pk_unit', 'transport' => $transport]),
        );
        self::assertSame(['/v1/errors', '/v1/batch'], array_column($transport->requests, 'path'));
    }

    public function testASignalTheAppSwitchedOffSaysSoAndIsNotSent(): void
    {
        $transport = new RecordingTransport();

        self::assertSame(
            ['off error the errors option is false', 'ok event accepted', 'ok log accepted', 'off span the traces option is false'],
            self::lines(['key' => 'tsl_sk_unit', 'transport' => $transport, 'errors' => false, 'traces' => false]),
        );
        self::assertSame(['/v1/batch', '/v1/logs'], array_column($transport->requests, 'path'));
        self::assertSame(
            ['ok error accepted', 'off event the events option is false', 'off log the logs option is false', 'fail span not sent: logs and spans need the secret key (tsl_sk_…)'],
            self::lines(['key' => 'tsl_pk_unit', 'transport' => new RecordingTransport(), 'events' => false, 'logs' => false]),
        );
    }

    public function testNoSampleRateKeepsATestSignalBack(): void
    {
        $transport = new RecordingTransport();

        self::assertSame(
            ['ok error accepted', 'ok event accepted', 'ok log accepted', 'ok span accepted'],
            self::lines(['key' => 'tsl_sk_unit', 'transport' => $transport, 'errorSampleRate' => 0.0, 'eventSampleRate' => 0.0, 'tracesSampleRate' => 0.0]),
        );
        self::assertSame(['/v1/errors', '/v1/batch', '/v1/logs', '/v1/traces'], array_column($transport->requests, 'path'));
    }
}
