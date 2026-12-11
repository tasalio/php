<?php

declare(strict_types=1);

namespace Tasalio\Tests\Unit;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\SDK\Logs\Exporter\InMemoryExporter as LogExporter;
use OpenTelemetry\SDK\Logs\LoggerProvider;
use OpenTelemetry\SDK\Logs\Processor\SimpleLogRecordProcessor;
use OpenTelemetry\SDK\Logs\ReadableLogRecord;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use Tasalio\Client;
use Tasalio\Internal\Sql;
use Tasalio\OpenTelemetry\IdentityLogRecordProcessor;
use Tasalio\OpenTelemetry\IdentitySpanProcessor;
use Tasalio\Tests\Support\RecordingTransport;

/**
 * Logs and errors carry the ids of the active span, and spans and OpenTelemetry logs carry the
 * scope's identity.
 */
final class TracingTest extends TestCase
{
    private RecordingTransport $transport;

    private function client(): Client
    {
        $this->transport = new RecordingTransport();

        return new Client(['key' => 'tsl_sk_test', 'transport' => $this->transport, 'autoFlush' => false, 'logger' => static function (): void {}]);
    }

    public function testQueryLiteralsAreMaskedPastCommentsAndByTheDatabasesOwnQuoting(): void
    {
        self::assertSame('SELECT * FROM t /* it\'s */ WHERE a = ? AND b = ? AND c = ?', Sql::mask("SELECT * FROM t /* it's */ WHERE a = 'secret' AND b = 1e10 AND c = -3.5", 'postgresql'));
        self::assertSame('SELECT "col2" FROM t WHERE x = ? AND y = ?', Sql::mask("SELECT \"col2\" FROM t WHERE x = 'a\\' AND y = 'b'", 'postgresql'));
        self::assertSame('SELECT `t1`.a FROM t1 WHERE a = ? AND b = ? # it\'s'."\n".' AND c = ?', Sql::mask("SELECT `t1`.a FROM t1 WHERE a = 'x\\'y' AND b = \"str\" # it's\n AND c = 2", 'mysql'));
    }

    public function testABotsRequestIsNotTracedAndItsErrorsStillAre(): void
    {
        $client = $this->client();
        foreach (['Mozilla/5.0 (compatible; tasalio-uptime/1.0)', 'Mozilla/5.0 (Macintosh) Safari/605'] as $agent) {
            $client->startRequest(['method' => 'GET', 'path' => '/health', 'headers' => ['User-Agent' => $agent, 'traceparent' => '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01']]);
            $client->openSpan('SELECT')->end();
            $client->captureException(new \RuntimeException('down for '.$agent));
            $client->endRequest(500);
        }
        $client->flush();

        self::assertSame(['SELECT', 'GET'], array_column($this->transport->spans(), 'name'));
        self::assertCount(2, $this->transport->records('/v1/errors', 'errors'));
    }

    public function testLogsAndErrorsCarryTheActiveSpan(): void
    {
        $client = $this->client();
        $tracer = (new TracerProvider(new SimpleSpanProcessor(new InMemoryExporter())))->getTracer('test');
        $span = $tracer->spanBuilder('GET /checkout')->startSpan();
        $scope = $span->activate();
        try {
            $client->log('info', 'inside');
            $client->captureException(new \RuntimeException('inside'));
        } finally {
            $scope->detach();
            $span->end();
        }
        $client->log('info', 'outside');
        $client->captureException(new \LogicException('outside'));
        self::assertTrue($client->flush());

        $ids = [$span->getContext()->getTraceId(), $span->getContext()->getSpanId()];
        [$inside, $outside] = $this->logs();
        self::assertSame([...$ids, $span->getContext()->getTraceFlags()], [$inside['traceId'], $inside['spanId'], $inside['flags']]);
        self::assertSame([], array_intersect_key($outside, ['spanId' => 1, 'flags' => 1]));
        self::assertNotSame($inside['traceId'], $outside['traceId']);
        [$inside, $outside] = $this->transport->records('/v1/errors', 'errors');
        self::assertSame($ids, [$inside['trace_id'], $inside['span_id']]);
        self::assertSame([], array_intersect_key($outside, ['span_id' => 1]));
        self::assertSame($this->logs()[1]['traceId'], $outside['trace_id']);
    }

    public function testAFiberOpenTelemetryDoesNotKnowRaisesNothingInTheHost(): void
    {
        $client = $this->client();
        $scope = (new TracerProvider(new SimpleSpanProcessor(new InMemoryExporter())))->getTracer('test')->spanBuilder('main')->startSpan()->activate();
        $raised = [];
        set_error_handler(static function (int $type, string $message) use (&$raised): bool {
            $raised[] = $message;

            return true;
        });
        try {
            (new \Fiber(static fn () => $client->log('info', 'in a fiber')))->start();
        } finally {
            restore_error_handler();
            $scope->detach();
        }
        self::assertSame([], $raised);
        self::assertTrue($client->flush());
        self::assertCount(1, $this->logs());
    }

    public function testSpansCarryWhoTheyWereFor(): void
    {
        $client = $this->client();
        $exporter = new InMemoryExporter();
        $tracer = (new TracerProvider([new IdentitySpanProcessor($client), new SimpleSpanProcessor($exporter)]))->getTracer('test');

        foreach (['alice', null, 'bob'] as $user) {
            $client->withScope(static function () use ($client, $tracer, $user): void {
                $root = $tracer->spanBuilder('request')->startSpan();
                // Authentication runs inside the request, after its root span started.
                if ($user !== null) {
                    $client->scopeFromRequest(['baggage' => "tasalio.device_id=dev-{$user},tasalio.session_id=ses-{$user}"]);
                    $client->setUser(['id' => $user]);
                }
                $tracer->spanBuilder('query')->setParent($root->storeInContext(\OpenTelemetry\Context\Context::getRoot()))->startSpan()->end();
                $root->end();
            });
        }

        $seen = array_map(static function (mixed $span): array {
            self::assertInstanceOf(SpanDataInterface::class, $span);

            return [$span->getName(), $span->getAttributes()->toArray()];
        }, $exporter->getSpans());
        $of = static fn (string $user): array => ['user.id' => $user, 'device.id' => "dev-{$user}", 'session.id' => "ses-{$user}"];
        self::assertSame([['query', $of('alice')], ['request', $of('alice')], ['query', []], ['request', []], ['query', $of('bob')], ['request', $of('bob')]], $seen);
    }

    public function testTheSpanProcessorKeepsNoSpan(): void
    {
        $client = $this->client();
        $tracer = (new TracerProvider(new IdentitySpanProcessor($client)))->getTracer('test');
        $client->setUser(['id' => 'alice']);
        $span = $tracer->spanBuilder('abandoned')->startSpan();
        $reference = \WeakReference::create($span);
        unset($span);
        gc_collect_cycles();
        self::assertNull($reference->get());
        self::assertFalse(Span::getCurrent()->getContext()->isValid());
    }

    public function testOpenTelemetryLogsCarryWhoTheyWereFor(): void
    {
        $client = $this->client();
        $exporter = new LogExporter();
        $logger = LoggerProvider::builder()
            ->addLogRecordProcessor(new IdentityLogRecordProcessor($client))
            ->addLogRecordProcessor(new SimpleLogRecordProcessor($exporter))
            ->build()->getLogger('test');
        $client->withScope(static function () use ($client, $logger): void {
            $client->setUser(['id' => 'alice']);
            $logger->emit((new \OpenTelemetry\API\Logs\LogRecord('inside'))->setAttribute('order_id', 1));
        });
        $logger->emit(new \OpenTelemetry\API\Logs\LogRecord('outside'));

        $seen = [];
        foreach ($exporter->getStorage() as $record) {
            self::assertInstanceOf(ReadableLogRecord::class, $record);
            $seen[] = $record->getAttributes()->toArray();
        }
        self::assertSame([['user.id' => 'alice', 'order_id' => 1], []], $seen);
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function logs(): array
    {
        $out = [];
        foreach ($this->transport->records('/v1/logs', 'resourceLogs') as $resource) {
            self::assertIsArray($resource['scopeLogs']);
            self::assertIsArray($resource['scopeLogs'][0]);
            self::assertIsArray($resource['scopeLogs'][0]['logRecords']);
            foreach ($resource['scopeLogs'][0]['logRecords'] as $record) {
                self::assertIsArray($record);
                $out[] = $record;
            }
        }

        return $out;
    }
}
