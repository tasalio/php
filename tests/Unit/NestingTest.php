<?php

declare(strict_types=1);

namespace Tasalio\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tasalio\Client;
use Tasalio\Span;
use Tasalio\Tests\Support\RecordingTransport;

/** A unit started inside a running one (a sync job in a request) nests, and the outer one carries on after it. */
final class NestingTest extends TestCase
{
    public function testASyncJobInsideARequestGivesTheRequestItsScopeBack(): void
    {
        $transport = new RecordingTransport();
        $client = new Client(['key' => 'tsl_sk_nest', 'transport' => $transport, 'autoFlush' => false, 'logger' => static function (): void {}]);

        $request = $client->startRequest(['method' => 'GET', 'path' => '/checkout']);
        $client->setTag('area', 'checkout');
        $client->setUser('42');
        $carried = $client->carry();

        $job = $client->startUnit('SendReceipt', ['carried' => $carried]);
        self::assertSame($job, $client->scope()->root());
        self::assertSame([], $client->scope()->tags());
        self::assertSame('42', $client->scope()->userId());
        self::assertSame($request->traceId, $job->traceId);
        $job->end();

        self::assertSame($request, $client->scope()->root());
        self::assertSame(['area' => 'checkout'], $client->scope()->tags());
        $client->captureException(new \RuntimeException('after the job'));
        $client->endRequest(500);
        self::assertTrue($client->flush());

        $error = $transport->records('/v1/errors', 'errors')[0];
        self::assertSame(['area' => 'checkout'], $error['tags'] ?? null);
        self::assertSame($request->spanId, $error['span_id'] ?? null);
        $kinds = array_column($transport->spans(), 'kind', 'name');
        self::assertSame(Span::SERVER, $kinds['GET'] ?? null);
        self::assertSame(Span::CONSUMER, $kinds['SendReceipt'] ?? null);
    }

    public function testUnitsInAWorkerFollowOneAnotherWithoutNesting(): void
    {
        $client = new Client(['key' => 'tsl_sk_nest', 'transport' => new RecordingTransport(), 'autoFlush' => false, 'logger' => static function (): void {}]);

        for ($i = 0; $i < 50; ++$i) {
            $job = $client->startUnit('job');
            $client->setTag('n', (string) $i);
            $job->end();
        }
        $last = $client->startUnit('job');
        self::assertSame([], $client->scope()->tags());
        $last->end();
        self::assertNull($client->scope()->root());
    }

    public function testAnErrorBetweenJobsCarriesNothingFromTheLastJob(): void
    {
        $transport = new RecordingTransport();
        $client = new Client(['key' => 'tsl_sk_nest', 'transport' => $transport, 'autoFlush' => false, 'logger' => static function (): void {}]);

        $job = $client->startUnit('job');
        $client->setUser('42');
        $client->addBreadcrumb(['message' => 'charged the card']);
        $job->end();
        $client->captureException(new \RuntimeException('between jobs'));
        self::assertTrue($client->flush());

        $error = $transport->records('/v1/errors', 'errors')[0];
        self::assertArrayNotHasKey('user_id', $error);
        self::assertSame([], $error['breadcrumbs'] ?? []);
        self::assertNotSame($job->traceId, $error['trace_id'] ?? null);
    }

    public function testUnitsNestedPastTheCapStillGiveBackTheScopeEachReplaced(): void
    {
        $client = new Client(['key' => 'tsl_sk_nest', 'transport' => new RecordingTransport(), 'autoFlush' => false, 'logger' => static function (): void {}]);

        $units = [$client->startRequest()];
        for ($i = 1; $i <= 20; ++$i) {
            $units[] = $client->startUnit('unit '.$i);
        }
        for ($i = 20; $i > 4; --$i) {
            $units[$i]->end();
            self::assertSame($units[$i - 1], $client->scope()->root());
        }
    }

    public function testAUnitThatNeverEndsDoesNotPileUpScopes(): void
    {
        $client = new Client(['key' => 'tsl_sk_nest', 'transport' => new RecordingTransport(), 'autoFlush' => false, 'logger' => static function (): void {}]);

        $client->startRequest();
        for ($i = 0; $i < 1000; ++$i) {
            $client->startUnit('never ended');
        }
        $memory = memory_get_usage();
        for ($i = 0; $i < 1000; ++$i) {
            $client->startUnit('never ended');
        }
        self::assertLessThan(200_000, memory_get_usage() - $memory);
    }
}
