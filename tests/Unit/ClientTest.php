<?php

declare(strict_types=1);

namespace Tasalio\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tasalio\Client;
use Tasalio\Heartbeat;
use Tasalio\Internal\ExceptionBuilder;
use Tasalio\Tests\Support\FakeClock;
use Tasalio\Tests\Support\RecordingTransport;
use Tasalio\Tests\Support\StallingTransport;
use Tasalio\Tests\Support\Wire;
use Tasalio\Version;

/**
 * What the scenarios do not pin: the shape of a request, a constructor that never throws, what a
 * capture may cost the caller in time, and the frames that are the SDK's own.
 */
final class ClientTest extends TestCase
{
    protected function setUp(): void
    {
        putenv('TASALIO_KEY');
    }

    /**
     * @param array<string, mixed> $options
     */
    private function client(RecordingTransport $transport, array $options = []): Client
    {
        return new Client([...self::quiet(), 'key' => 'tsl_sk_unit', 'transport' => $transport, 'autoFlush' => false, ...$options]);
    }

    /**
     * @return array{logger: \Closure(): void}
     */
    private static function quiet(): array
    {
        return ['logger' => static function (): void {}];
    }

    public function testEveryRequestNamesTheLibrarySoItsClientReportIsFiledUnderIt(): void
    {
        $transport = new RecordingTransport();
        $client = $this->client($transport);
        $client->captureMessage('same');
        $client->captureMessage('same');
        $client->track('seen');

        self::assertTrue($client->flush());
        self::assertCount(2, $transport->requests);
        foreach ($transport->requests as $request) {
            self::assertSame(['$lib' => Version::LIB, '$lib_version' => Version::VERSION], $request['body']['context'] ?? null);
        }
        $report = $transport->requests[0]['body']['client_report'] ?? null;
        self::assertIsArray($report);
        self::assertSame([['reason' => 'deduplicated', 'category' => 'error', 'quantity' => 1]], $report['discarded'] ?? null);
    }

    public function testEveryRequestSaysWhichSdkSentItAndOnlyIngestRequestsCarryTheKeyAsABearerToken(): void
    {
        $transport = new RecordingTransport();
        $client = $this->client($transport);
        $client->captureMessage('boom');
        $client->track('seen');
        $client->log('info', 'hello');
        $client->startSpan('work', static fn () => null);
        $client->checkIn('nightly');
        $token = str_repeat('0f', 16);
        $client->checkIn($token);

        self::assertTrue($client->flush());
        self::assertSame(['/v1/errors', '/v1/batch', '/v1/logs', '/v1/traces', '/v1/check-ins', '/v1/check-ins/'.$token], array_column($transport->requests, 'path'));
        foreach ($transport->requests as $request) {
            self::assertSame('tasalio-php/'.Version::VERSION, $request['headers']['user-agent'] ?? null);
            // A token is its ping's only credential.
            self::assertSame($request['path'] === '/v1/check-ins/'.$token ? null : 'Bearer tsl_sk_unit', $request['headers']['authorization'] ?? null);
        }
    }

    public function testEmptyObjectsStayObjectsOnTheWire(): void
    {
        $transport = new RecordingTransport();
        $client = $this->client($transport, ['gzip' => false, 'transport' => $transport]);
        $client->track('bare');
        $client->flush();

        $sent = $transport->records('/v1/batch', 'batch');
        self::assertCount(1, $sent);
        self::assertSame([], $sent[0]['payload']);
        self::assertIsArray($sent[0]['context']);
        self::assertSame(Version::LIB, $sent[0]['context']['$lib'] ?? null);
    }

    public function testLargeBodiesAreCompressed(): void
    {
        $transport = new RecordingTransport();
        $client = $this->client($transport);
        $client->track('big', ['text' => str_repeat('x', 250), 'more' => str_repeat('y', 250), 'again' => str_repeat('z', 250), 'last' => str_repeat('w', 250)]);
        $client->track('small');
        self::assertTrue($client->flush());

        self::assertTrue($transport->requests[0]['gzip']);
        self::assertSame('gzip', $transport->requests[0]['headers']['content-encoding'] ?? null);
        self::assertSame(['big', 'small'], array_column($transport->records('/v1/batch', 'batch'), 'name'));
    }

    public function testADisabledClientSaysNothing(): void
    {
        $lines = [];
        $disabled = new Client(['enabled' => false, 'logger' => static function (string $level, string $message) use (&$lines): void {
            $lines[] = "{$level}: {$message}";
        }]);
        $disabled->track('ignored');
        self::assertTrue($disabled->flush());
        self::assertSame([], $lines);
    }

    public function testAnEnabledClientWithoutAKeyIsInertAndSaysSoOnce(): void
    {
        $disabled = new Client(['enabled' => false, ...self::quiet()]);
        $disabled->track('ignored');
        self::assertTrue($disabled->flush());
        self::assertTrue($disabled->close());

        $lines = [];
        $transport = new RecordingTransport();
        $keyless = new Client(['transport' => $transport, 'flushAt' => 1, 'logger' => static function (string $level, string $message) use (&$lines): void {
            $lines[] = [$level, $message];
        }]);
        $keyless->track('ignored');
        $keyless->identify('user_1', ['plan' => 'pro']);
        self::assertSame('', $keyless->captureException(new \RuntimeException('ignored')));
        self::assertTrue($keyless->flush());
        self::assertTrue($keyless->close());

        self::assertSame([], $transport->requests);
        self::assertSame([['error', '[tasalio] no key: pass ["key" => ...] or set TASALIO_KEY. Nothing will be sent']], $lines);
    }

    public function testTheConstructorTakesAnythingAndNeverThrows(): void
    {
        // None of these has a logger, so what they have to say goes to error_log(): not into the test run.
        $errorLog = ini_set('error_log', \PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
        try {
            foreach ([null, 42, new \stdClass(), ['logger' => 'not callable', 'transport' => 42, 'flushAt' => 'many', 'initialScope' => 7, 'beforeSend' => [null]]] as $options) {
                // Through reflection, because the point is a caller that ignores the documented type.
                $client = (new \ReflectionClass(Client::class))->newInstance($options);
                $client->track('ignored');
                self::assertTrue($client->flush());
            }
        } finally {
            ini_set('error_log', (string) $errorLog);
        }
    }

    public function testACaptureThatFlushesIsBoundedAndTheNextOneDoesNotTryAgain(): void
    {
        $transport = new StallingTransport();
        $client = new Client([...self::quiet(), 'key' => 'tsl_sk_unit', 'transport' => $transport, 'autoFlush' => false, 'flushAt' => 1, 'requestTimeoutMs' => 1000, 'shutdownTimeoutMs' => 100]);

        $started = microtime(true);
        $client->track('first');
        $client->track('second');
        $client->track('third');
        $took = (microtime(true) - $started) * 1000;

        // One attempt, cut to the capture's budget; after it the category is held and nothing is tried.
        self::assertSame(1, $transport->attempts);
        self::assertLessThan(250, $took);
    }

    public function testRequestHeadersWithNoValueDoNotCostTheError(): void
    {
        $transport = new RecordingTransport();
        $client = $this->client($transport);
        $client->scope()->setRequest(['method' => 'get', 'url' => 'https://example.com/a?b=1', 'headers' => ['Accept' => [], 'Referer' => [null], 'User-Agent' => ['curl/8'], 'Cookie' => 42]]);
        self::assertNotSame('', $client->captureException(new \RuntimeException('with a request')));
        $client->flush();

        $errors = $transport->records('/v1/errors', 'errors');
        self::assertCount(1, $errors);
        self::assertSame(['method' => 'GET', 'url' => 'https://example.com/a', 'headers' => ['user-agent' => 'curl/8']], $errors[0]['request'] ?? null);
    }

    public function testRepeatedBaggageAndCookieHeadersAreJoinedAndNoOtherHeaderIsAnId(): void
    {
        $client = $this->client(new RecordingTransport());
        $scope = $client->scopeFromRequest(['Baggage' => [], 'baggage' => [null, 'vendor=1'], 'HTTP_BAGGAGE' => ['tasalio.device_id=device-1'], 0 => 'Cookie: a=1', 'cookie' => ['tsl_ses="ses-1.1700000000"'], 'X-Tasalio-Device-Id' => 'other']);

        self::assertSame('device-1', $scope->deviceId());
        self::assertSame('ses-1', $scope->sessionId());
        self::assertNull($client->scopeFromRequest(['X-Tasalio-Device-Id' => 'device-2'])->deviceId());
    }

    public function testAnUnusableBaggageIdFallsBackToTheCookie(): void
    {
        $scope = $this->client(new RecordingTransport())->scopeFromRequest(['baggage' => 'tasalio.device_id=no%20spaces', 'cookie' => 'tsl_did=device-3']);

        self::assertSame('device-3', $scope->deviceId());
    }

    public function testATraceparentWithVersionFfOrTrailingJunkStartsAFreshTrace(): void
    {
        $client = $this->client(new RecordingTransport());
        foreach (['ff-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01', '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01-junk'] as $header) {
            self::assertNotSame('0af7651916cd43dd8448eb211c80319c', $client->scopeFromRequest(['traceparent' => $header])->trace()->id);
        }
        self::assertSame('0af7651916cd43dd8448eb211c80319c', $client->scopeFromRequest(['traceparent' => '01-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01-later'])->trace()->id);
    }

    public function testARefusalWithoutIngestsEnvelopeKeepsTheQueue(): void
    {
        $transport = new RecordingTransport();
        $client = $this->client($transport);
        $transport->respond(403, null, [], '/v1/batch');
        $client->track('kept');
        self::assertFalse($client->flush());
        self::assertTrue($client->flush());

        self::assertSame(['kept', 'kept'], array_column(array_merge(...array_map(static fn (array $r): array => \is_array($r['body']['batch'] ?? null) ? $r['body']['batch'] : [], $transport->requests)), 'name'));
    }

    public function testAnUnusableUserIdClearsTheUserAndIdsAreCountedInBytes(): void
    {
        $client = $this->client(new RecordingTransport());
        $client->setUser('alice');
        $client->setUser('null');
        self::assertNull($client->scope()->userId());

        $client->identify('bob');
        $client->identify(str_repeat('é', 128));
        self::assertNull($client->scope()->userId(), '256 bytes');
        $client->identify("\xC3\x28");
        self::assertNull($client->scope()->userId(), 'invalid UTF-8');
    }

    public function testAnAnonymousClassIsSentAsItsParentWithoutItsPathAndTheRefererIsRedacted(): void
    {
        $transport = new RecordingTransport();
        $client = $this->client($transport);
        $client->scope()->setRequest(['method' => 'GET', 'url' => '/', 'headers' => ['Referer' => 'https://app.example.com/api_key:abcdefgh?b=1', 'User-Agent' => 'curl/8']]);
        $client->captureException(new class('anonymous') extends \RuntimeException {});
        $client->flush();

        $error = $transport->records('/v1/errors', 'errors')[0];
        self::assertSame('RuntimeException@anonymous', Wire::get($error, 'exceptions', 0, 'type'));
        self::assertSame('https://app.example.com/api_key:[Filtered]', Wire::get($error, 'request', 'headers', 'referer'));
    }

    public function testAHeartbeatRunIsAUnitAndOneTheProcessEndsInsideFails(): void
    {
        $transport = new RecordingTransport();
        $client = $this->client($transport, ['heartbeats' => true]);
        $client->withHeartbeat('nightly', static fn () => (new \ReflectionMethod($client, 'flushAtShutdown'))->invoke($client));
        $client->flush();

        $checkIns = array_column(array_values(array_filter($transport->requests, static fn (array $r): bool => $r['path'] === '/v1/check-ins')), 'body');
        self::assertSame(['start', 'fail', 'ok'], array_column($checkIns, 'status'));
        self::assertContains('nightly', array_column($transport->spans(), 'name'));
    }

    public function testAHeartbeatAfterAGapPingsOnce(): void
    {
        $beat = new Heartbeat(60.0, 0.0, static fn () => null);

        self::assertTrue($beat->due(0.0));
        self::assertTrue($beat->due(400.0));
        self::assertFalse($beat->due(401.0));
        self::assertTrue($beat->due(460.0));
    }

    public function testAnErrorKeepsTheCallersTimestampAndAMessageLevelIsMapped(): void
    {
        $transport = new RecordingTransport();
        $client = $this->client($transport);
        $at = new \DateTimeImmutable('-1 hour', new \DateTimeZone('UTC'));
        $client->captureException(new \RuntimeException('retried job'), ['timestamp' => $at]);
        $client->captureMessage('careful', 'warn');
        $client->captureMessage('detail', 'debug');
        $client->flush();

        $errors = $transport->records('/v1/errors', 'errors');
        self::assertSame($at->format('Y-m-d\TH:i:s.v\Z'), $errors[0]['timestamp'] ?? null);
        self::assertSame(['error', 'warning', 'info'], array_column($errors, 'level'));
    }

    public function testAStormOfOneErrorDoesNotMuteAnother(): void
    {
        $transport = new RecordingTransport();
        $client = $this->client($transport, ['dedupe' => false]);
        for ($i = 0; $i < 200; ++$i) {
            $client->captureException(new \RuntimeException('noisy'));
        }
        $client->captureException(new \LogicException('rare'));
        $client->flush();

        $values = array_map(static fn (array $e): mixed => Wire::get($e, 'exceptions', 0, 'value'), $transport->records('/v1/errors', 'errors'));
        self::assertCount(100, array_keys($values, 'noisy', true));
        self::assertContains('rare', $values);
    }

    public function testAnErrorWithAProtectedContextMethodIsStillSent(): void
    {
        $transport = new RecordingTransport();
        $client = $this->client($transport);
        $error = new class('protected context') extends \RuntimeException {
            /** @return array<string, mixed> */
            protected function context(): array
            {
                return ['never' => 'read'];
            }
        };

        self::assertNotSame('', $client->captureException($error));
    }

    public function testEventsCarryTheTraceOfTheirUnitAndPagesGetItAsEscapedMeta(): void
    {
        $transport = new RecordingTransport();
        $client = $this->client($transport);
        self::assertSame('', $client->traceMeta());

        $client->startRequest(['headers' => ['traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01', 'baggage' => 'tasalio.device_id=d1,tasalio.session_id=s1']]);
        $client->track('checkout_started');
        $meta = $client->traceMeta();
        $client->endRequest();
        $client->flush();

        $event = $transport->records('/v1/batch', 'batch')[0];
        self::assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $event['trace_id'] ?? null);
        self::assertIsString($event['span_id'] ?? null);
        self::assertSame('<meta name="traceparent" content="00-4bf92f3577b34da6a3ce929d0e0e4736-'.$event['span_id'].'-01">'."\n".'<meta name="baggage" content="tasalio.device_id=d1,tasalio.session_id=s1">', $meta);
        self::assertSame('', $client->traceMeta(), 'a page rendered after its request ended');
    }

    public function testAFrameworkSignInLinksTheUserToTheDeviceOnce(): void
    {
        $transport = new RecordingTransport();
        $user = 42;
        $client = $this->client($transport, ['userResolver' => static function () use (&$user): int {
            return $user;
        }]);
        $client->scopeFromRequest(['headers' => ['cookie' => 'tsl_did=dev-1']]);
        $client->track('a');
        $client->track('b');
        $client->scopeFromRequest(['headers' => ['baggage' => 'tasalio.device_id=dev-1']]);
        $client->track('c');
        $user = 7;
        $client->track('d');
        $client->scopeFromRequest();
        $client->track('e');
        $client->flush();

        self::assertSame([['user_id' => '42', 'device_id' => 'dev-1'], ['user_id' => '7', 'device_id' => 'dev-1']], $transport->records('/v1/batch', 'identify'));
    }

    public function testTheClientAndTheScopeTreatTheSameArgumentsTheSameWay(): void
    {
        $client = $this->client(new RecordingTransport());
        $viaClient = $client->enterScope();
        $client->setTag('plan', 3);
        self::call($client, 'setTags', ['beta' => true, 'bad' => [], 'worse' => new \stdClass()]);
        $client->register(['a' => 1]);

        $viaScope = $client->enterScope();
        $viaScope->setTag('plan', 3);
        self::call($viaScope, 'setTags', ['beta' => true, 'bad' => [], 'worse' => new \stdClass()]);
        $viaScope->register(['a' => 1]);

        self::assertSame(['plan' => '3', 'beta' => 'true'], $viaClient->tags());
        self::assertSame($viaClient->tags(), $viaScope->tags());
        self::assertSame($viaClient->properties(), $viaScope->properties());
    }

    public function testFlushAfterCloseAnswersWithCloseAndSendsNothingMore(): void
    {
        $transport = new RecordingTransport();
        $transport->respond(503, ['error' => 'storage_unavailable']);
        $client = $this->client($transport, ['shutdownTimeoutMs' => 200]);
        $client->track('lost');

        self::assertFalse($client->close());
        self::assertFalse($client->flush());
        $client->track('after');
        self::assertFalse($client->close());
        self::assertCount(1, $transport->requests);
    }

    public function testTheSdksOwnFramesAreNeverInApp(): void
    {
        $root = \dirname(__DIR__, 2);
        $builder = new ExceptionBuilder($root);
        self::assertFalse($builder->isInApp($root.'/src/Client.php'));
        self::assertFalse($builder->isInApp('/srv/app/vendor/acme/lib/src/Thing.php'));
        self::assertTrue($builder->isInApp($root.'/tests/Unit/ClientTest.php'));
    }

    public function testCapturedExceptionsCarryTheCauseChainAndCrashLastFrames(): void
    {
        $transport = new RecordingTransport();
        $client = $this->client($transport, ['projectRoot' => \dirname(__DIR__, 2)]);
        try {
            self::failWithCause();
        } catch (\Throwable $e) {
            self::assertNotSame('', $client->captureException($e));
        }
        $client->flush();

        $errors = $transport->records('/v1/errors', 'errors');
        self::assertCount(1, $errors);
        $exceptions = $errors[0]['exceptions'];
        self::assertIsArray($exceptions);
        self::assertSame([\RuntimeException::class, \LogicException::class], array_column($exceptions, 'type'));
        self::assertIsArray($exceptions[0]);
        $frames = $exceptions[0]['stack'];
        self::assertIsArray($frames);
        $crash = $frames[\count($frames) - 1];
        self::assertIsArray($crash);
        self::assertSame(self::class.'::failWithCause', $crash['function'] ?? null);
        self::assertSame('tests/Unit/ClientTest.php', $crash['file'] ?? null);
        self::assertTrue($crash['in_app'] ?? null);
        self::assertSame(['type' => 'manual', 'handled' => true, 'synthetic' => false], $errors[0]['mechanism']);
    }

    /** A call with arguments the documented types do not allow, which is what is being tested. */
    private static function call(object $target, string $method, mixed ...$args): mixed
    {
        return $target->{$method}(...$args);
    }

    private static function failWithCause(): never
    {
        throw new \RuntimeException('outer', 0, new \LogicException('inner'));
    }

    public function testRedactedKeysFilterEverySurface(): void
    {
        $transport = new RecordingTransport();
        $client = $this->client($transport, ['redactedKeys' => ['account number'], 'tracesSampleRate' => 1.0]);
        $client->identify('42', ['plan' => 'pro', 'api_token' => 'tok-1', 'account_number' => 'A1'], ['accountNumber' => 'A2']);
        $client->track('paid', ['account_number' => 'A3']);
        $client->setTags(['account_number' => 'A4', 'plan' => 'pro']);
        $client->setContext('billing', ['account_number' => 'A5']);
        $client->addBreadcrumb(['message' => 'charged', 'data' => ['account_number' => 'A6']]);
        $client->captureMessage('declined');
        $client->openSpan('charge', ['attributes' => ['api_token' => 'tok-2', 'account_number' => 'A7', 'plan' => 'pro']])->end();
        $client->log('info', 'charged', ['account_number' => 'A8']);
        $client->flush();

        $identify = $transport->records('/v1/batch', 'identify')[0] ?? null;
        self::assertSame(['plan' => 'pro', 'api_token' => '[Filtered]', 'account_number' => '[Filtered]'], Wire::get($identify, '$set'));
        self::assertSame(['accountNumber' => '[Filtered]'], Wire::get($identify, '$set_once'));
        self::assertSame('[Filtered]', Wire::get($transport->records('/v1/batch', 'batch'), 0, 'payload', 'account_number'));
        $error = $transport->records('/v1/errors', 'errors')[0] ?? null;
        self::assertSame(['account_number' => '[Filtered]', 'plan' => 'pro'], Wire::get($error, 'tags'));
        self::assertSame('[Filtered]', Wire::get($error, 'context', 'billing', 'account_number'));
        self::assertSame('[Filtered]', Wire::get($error, 'breadcrumbs', 0, 'data', 'account_number'));
        $span = $transport->spans()[0] ?? null;
        self::assertSame('[Filtered]', Wire::attribute($span, 'api_token'));
        self::assertSame('[Filtered]', Wire::attribute($span, 'account_number'));
        self::assertSame('pro', Wire::attribute($span, 'plan'));
        self::assertSame('[Filtered]', Wire::attribute(Wire::get($transport->records('/v1/logs', 'resourceLogs'), 0, 'scopeLogs', 0, 'logRecords', 0), 'account_number'));
    }

    public function testSpansAndLogsKeepTheirOwnIdentityAttributes(): void
    {
        $transport = new RecordingTransport();
        $client = $this->client($transport, ['tracesSampleRate' => 1.0]);
        $own = ['user.id' => 'u-1', 'device.id' => 'd-1', 'session.id' => 's-1', 'session_token' => 'secret'];
        $client->openSpan('charge', ['attributes' => $own])->end();
        $client->log('info', 'charged', $own);
        $client->flush();

        $records = [$transport->spans()[0] ?? null, Wire::get($transport->records('/v1/logs', 'resourceLogs'), 0, 'scopeLogs', 0, 'logRecords', 0)];
        foreach ($records as $record) {
            self::assertSame('u-1', Wire::attribute($record, 'user.id'));
            self::assertSame('d-1', Wire::attribute($record, 'device.id'));
            self::assertSame('s-1', Wire::attribute($record, 'session.id'));
            self::assertSame('[Filtered]', Wire::attribute($record, 'session_token'));
        }
    }

    public function testAStartedHeartbeatPingsWhenTheClientIsNextUsed(): void
    {
        $transport = new RecordingTransport();
        $clock = new FakeClock();
        $client = $this->client($transport, ['clock' => $clock->clock, 'heartbeats' => true]);
        $client->startHeartbeat('worker', ['intervalMs' => 30_000]);
        $client->flush();
        $clock->ahead += 31;
        self::assertCount(1, $transport->requests, 'a ping was sent with nothing to send it');

        // The use is the ping's moment, so it goes ahead of the check-in that used the client.
        $client->checkIn('nightly', 'start');
        $client->flush();

        $sent = array_column(array_values(array_filter($transport->requests, static fn (array $r): bool => $r['path'] === '/v1/check-ins')), 'body');
        self::assertSame([['worker', 'ok'], ['worker', 'ok'], ['nightly', 'start']], array_map(static fn (array $b): array => [$b['handle'] ?? null, $b['status'] ?? null], $sent));
    }

    public function testARequestCarryingOnlyTheClientReportHonoursAHoldAndGivesUpAfterTheNetworkBudget(): void
    {
        $transport = new RecordingTransport();
        $clock = new FakeClock();
        $client = $this->client($transport, ['clock' => $clock->clock, 'beforeTrack' => [static fn (): null => null]]);
        $client->track('dropped');

        $transport->respond(429, ['error' => 'rate_limited'], ['Retry-After' => '60']);
        self::assertTrue($client->flush());
        self::assertTrue($client->flush());
        self::assertCount(1, $transport->requests, 'sent again while the server asked it to wait');

        $clock->ahead += 61;
        foreach ([1, 2, 3] as $_) {
            $transport->respond(0);
            $client->flush();
        }
        $client->flush();
        self::assertCount(4, $transport->requests, 'sent again after the network budget ran out');
    }
}
