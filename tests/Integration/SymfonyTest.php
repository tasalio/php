<?php

declare(strict_types=1);

namespace Tasalio\Tests\Integration;

use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Scheduler\Event\FailureEvent;
use Symfony\Component\Scheduler\Event\PostRunEvent;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Scheduler\Trigger\TriggerInterface;
use Symfony\Contracts\Service\ResetInterface;
use Tasalio\Client;
use Tasalio\Span;
use Tasalio\Symfony\TasalioBundle;
use Tasalio\Symfony\TasalioSubscriber;
use Tasalio\Symfony\TracingHttpClient;
use Tasalio\Tests\Support\RecordingTransport;
use Tasalio\Tests\Support\Wire;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * The bundle in a real kernel: requests, Messenger failures, and `kernel.reset` between the
 * requests and messages of one worker process.
 */
final class SymfonyTest extends TestCase
{
    private RecordingTransport $transport;
    private TestKernel $kernel;

    protected function setUp(): void
    {
        $this->transport = new RecordingTransport();
        TestKernel::$transport = $this->transport;
        $this->kernel = new TestKernel('dev', false);
        $this->kernel->boot();
    }

    private function resetServices(): void
    {
        $resetter = $this->kernel->getContainer()->get('services_resetter');
        self::assertInstanceOf(ResetInterface::class, $resetter);
        $resetter->reset();
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
        restore_exception_handler();
    }

    public function testRequestsInOneWorkerAreTracedApartAndSentAtTheirEnd(): void
    {
        for ($i = 1; $i <= 3; ++$i) {
            $request = Request::create('/orders/'.$i);
            $response = $this->kernel->handle($request);
            self::assertSame($i === 2 ? 500 : 200, $response->getStatusCode());
            $this->kernel->terminate($request, $response);
            $this->resetServices();
        }

        $servers = array_values(array_filter($this->transport->spans(), static fn (array $s): bool => $s['kind'] === Span::SERVER));
        self::assertSame(['GET /orders/{id}', 'GET /orders/{id}', 'GET /orders/{id}'], array_column($servers, 'name'));
        self::assertCount(3, array_unique(array_column($servers, 'traceId'), \SORT_REGULAR));
        $errors = $this->transport->records('/v1/errors', 'errors');
        self::assertCount(1, $errors);
        self::assertSame(['order' => '2'], $errors[0]['tags'] ?? null, 'a tag from request 1 reached request 2');
    }

    public function testARequestSendsItsRouteSafeHeadersAndReducedUrls(): void
    {
        $request = Request::create('/orders/2?token=abc', server: [
            'HTTP_REFERER' => 'https://app.example.com/u/dana@example.com?x=1', 'HTTP_X_API_KEY' => 'k1', 'HTTP_CF_CONNECTING_IP' => '203.0.113.7',
        ]);
        $this->kernel->terminate($request, $this->kernel->handle($request));
        $client = $this->kernel->getContainer()->get(Client::class);
        self::assertInstanceOf(Client::class, $client);
        $client->startRequest(['path' => '/']);
        (new TracingHttpClient(new MockHttpClient(), $client))->request('GET', 'https://user:pass@api.example.com/v1/charges/ch_3NqLk2Ab9xYz0123?expand=1')->getContent();
        $client->endRequest(200);
        $client->flush();

        $errors = $this->transport->records('/v1/errors', 'errors');
        self::assertSame('/orders/{id}', Wire::get($errors, 0, 'request', 'url'));
        self::assertEqualsCanonicalizing(['host', 'user-agent', 'referer', 'accept', 'accept-language'], array_keys((array) Wire::get($errors, 0, 'request', 'headers')));
        self::assertSame('https://app.example.com/u/*', Wire::get($errors, 0, 'request', 'headers', 'referer'));
        $attribute = fn (int $kind, string $key): array => array_map(static fn (array $s): ?string => Wire::attribute($s, $key), array_values(array_filter($this->transport->spans(), static fn (array $s): bool => $s['kind'] === $kind)));
        self::assertSame(['/orders/{id}', '/'], $attribute(Span::SERVER, 'url.path'));
        self::assertSame(['https://api.example.com/v1/charges/*'], $attribute(Span::CLIENT, 'url.full'));
    }

    public function testAMessengerFailureIsUnhandledWhetherOrNotItWillBeRetried(): void
    {
        $subscriber = $this->kernel->getContainer()->get('test.subscriber');
        self::assertInstanceOf(TasalioSubscriber::class, $subscriber);
        $envelope = new Envelope(new \stdClass());
        $failure = new HandlerFailedException($envelope, [new \RuntimeException('handler broke')]);

        $subscriber->received(new WorkerMessageReceivedEvent($envelope, 'async'));
        $retried = new WorkerMessageFailedEvent($envelope, 'async', $failure);
        $retried->setForRetry();
        $subscriber->failure($retried);
        $subscriber->failed($retried);
        $subscriber->received(new WorkerMessageReceivedEvent($envelope, 'async'));
        $last = new WorkerMessageFailedEvent($envelope, 'async', new HandlerFailedException($envelope, [new \RuntimeException('handler broke again')]));
        $subscriber->failure($last);
        $subscriber->failed($last);

        $errors = $this->transport->records('/v1/errors', 'errors');
        self::assertSame(['handler broke', 'handler broke again'], array_map(static fn (array $e): mixed => Wire::get($e, 'exceptions', 0, 'value'), $errors));
        self::assertSame([false, false], array_map(static fn (array $e): mixed => Wire::get($e, 'mechanism', 'handled'), $errors));
    }

    public function testAFailureMessengerLogsBeforeGivingUpIsOneUnhandledJobError(): void
    {
        $container = $this->kernel->getContainer();
        $bus = $container->get('test.bus');
        $receiver = $container->get('test.receiver');
        $dispatcher = $container->get('event_dispatcher');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        self::assertInstanceOf(ReceiverInterface::class, $receiver);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $bus->dispatch(new BrokenMessage());

        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));
        (new Worker(['async' => $receiver], $bus, $dispatcher))->run();

        $errors = $this->transport->records('/v1/errors', 'errors');
        self::assertSame(['handler broke'], array_map(static fn (array $e): mixed => Wire::get($e, 'exceptions', 0, 'value'), $errors));
        self::assertSame(['type' => 'job', 'handled' => false, 'synthetic' => false], $errors[0]['mechanism'] ?? null);
        $traces = [];
        foreach ($this->transport->records('/v1/logs', 'resourceLogs') as $resource) {
            $lines = Wire::get($resource, 'scopeLogs', 0, 'logRecords');
            foreach (\is_array($lines) ? $lines : [] as $line) {
                $body = Wire::get($line, 'body', 'stringValue');
                if (\is_string($body) && str_starts_with($body, 'Error thrown while handling message')) {
                    $traces[] = Wire::get($line, 'traceId');
                }
            }
        }
        self::assertSame([$errors[0]['trace_id'] ?? null], $traces, 'the line Messenger logs about the failure is not on the message\'s trace');
    }

    public function testTheTestCommandReadsTheKeyTheBundleWasGiven(): void
    {
        self::assertFalse(getenv('TASALIO_KEY'));
        $tester = new CommandTester((new Application($this->kernel))->find('tasalio:test'));

        self::assertSame(0, $tester->execute([]), $tester->getDisplay());
        self::assertSame(['ok   error accepted', 'ok   event accepted', 'ok   log   accepted', 'ok   span  accepted'], Wire::lines($tester->getDisplay()));
    }

    public function testTheEnvironmentIsTasalioEnvironmentAndOtherwiseTheKernels(): void
    {
        $sent = function (): mixed {
            $request = Request::create('/orders/2');
            $this->kernel->terminate($request, $this->kernel->handle($request));

            return $this->transport->records('/v1/errors', 'errors')[0]['environment'] ?? null;
        };
        self::assertSame('dev', $sent());

        $this->tearDown();
        $_SERVER['TASALIO_ENVIRONMENT'] = 'staging';
        try {
            $this->setUp();
            self::assertSame('staging', $sent());
        } finally {
            unset($_SERVER['TASALIO_ENVIRONMENT']);
        }
    }

    public function testAScheduledMessageChecksInByHandleWithTheScheduleItRunsOn(): void
    {
        $subscriber = $this->kernel->getContainer()->get('test.subscriber');
        self::assertInstanceOf(TasalioSubscriber::class, $subscriber);
        $schedule = new class implements ScheduleProviderInterface {
            public function getSchedule(): Schedule
            {
                return new Schedule();
            }
        };
        $at = new \DateTimeImmutable('2026-03-01 03:30', new \DateTimeZone('Europe/Amsterdam'));
        $nightly = new MessageContext('default', 'a', self::trigger('30 3 * * *'), $at, $at->modify('+1 day'));
        $hourly = new MessageContext('default', 'b', self::trigger('every 3600 seconds'), $at, $at->modify('+1 hour'));
        $often = new MessageContext('default', 'c', self::trigger('every 10 seconds'), $at, $at->modify('+10 seconds'));

        $subscriber->scheduled(new PreRunEvent($schedule, $nightly, new NightlyReports()));
        self::assertCount(1, $this->checkIns(), 'the start waits for the message to be handled');
        $subscriber->scheduledDone(new PostRunEvent($schedule, $nightly, new NightlyReports(), null));
        $subscriber->scheduled(new PreRunEvent($schedule, $hourly, new SyncOrders()));
        $subscriber->scheduledFailed(new FailureEvent($schedule, $hourly, new SyncOrders(), new \DomainException('the warehouse is closed')));
        $subscriber->scheduled(new PreRunEvent($schedule, $often, new SyncOrders()));
        $subscriber->scheduled(new PreRunEvent($schedule, $nightly, new BrokenMessage()));
        $this->client()->flush();

        $sent = $this->checkIns();
        self::assertSame([['nightly-reports', 'start'], ['nightly-reports', 'ok'], ['syncorders', 'start'], ['syncorders', 'fail']], array_map(static fn (array $c): array => [$c['handle'] ?? null, $c['status'] ?? null], $sent));
        self::assertSame(['schedule' => '30 3 * * *', 'timezone' => 'Europe/Amsterdam'], $sent[0]['monitor'] ?? null);
        self::assertSame(['interval_seconds' => 3600], $sent[2]['monitor'] ?? null);
        self::assertSame([$sent[0]['runId'] ?? 0, $sent[2]['runId'] ?? 0], [$sent[1]['runId'] ?? 1, $sent[3]['runId'] ?? 1]);
        self::assertIsInt($sent[1]['durationMs'] ?? null);
        self::assertSame('DomainException: the warehouse is closed', $sent[3]['output'] ?? null);
    }

    public function testTheFormLoginPasswordParameterIsRedactedByItsExactName(): void
    {
        $this->client()->track('signed_in', ['_magic_word' => 'hunter2', 'magic_word_count' => 2]);
        $this->client()->flush();

        self::assertSame(['_magic_word' => '[Filtered]', 'magic_word_count' => 2], $this->transport->records('/v1/batch', 'batch')[0]['payload'] ?? null);
    }

    private function client(): Client
    {
        $client = $this->kernel->getContainer()->get(Client::class);
        self::assertInstanceOf(Client::class, $client);

        return $client;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function checkIns(): array
    {
        return array_values(array_map(static fn (array $r): array => $r['body'], array_filter($this->transport->requests, static fn (array $r): bool => $r['path'] === '/v1/check-ins')));
    }

    public function testHeartbeatsAllChecksInEveryScheduledMessageByItsClassName(): void
    {
        $transport = new RecordingTransport();
        $client = new Client(['key' => 'tsl_sk_symfony', 'transport' => $transport, 'autoFlush' => false, 'heartbeats' => 'all', 'logger' => static function (): void {}]);
        $subscriber = new TasalioSubscriber($client, [], [NightlyReports::class => 'nightly-reports']);
        $schedule = new class implements ScheduleProviderInterface {
            public function getSchedule(): Schedule
            {
                return new Schedule();
            }
        };
        $at = new \DateTimeImmutable('2026-03-01 03:30');
        $context = new MessageContext('default', 'a', self::trigger('30 3 * * *'), $at, $at->modify('+1 day'));

        foreach ([new NightlyReports(), new SyncOrders()] as $message) {
            $subscriber->scheduled(new PreRunEvent($schedule, $context, $message));
            $subscriber->scheduledDone(new PostRunEvent($schedule, $context, $message, null));
        }
        $client->flush();

        $sent = array_column(array_values(array_filter($transport->requests, static fn (array $r): bool => $r['path'] === '/v1/check-ins')), 'body');
        self::assertSame([['nightly-reports', 'start'], ['nightly-reports', 'ok'], ['syncorders', 'start'], ['syncorders', 'ok']], array_map(static fn (array $c): array => [$c['handle'] ?? null, $c['status'] ?? null], $sent));
    }

    private static function trigger(string $spec): TriggerInterface
    {
        return new class($spec) implements TriggerInterface {
            public function __construct(private readonly string $spec)
            {
            }

            public function __toString(): string
            {
                return $this->spec;
            }

            public function getNextRunDate(\DateTimeImmutable $run): ?\DateTimeImmutable
            {
                return null;
            }
        };
    }

    public function testResetEndsAndSendsWhatIsStillOpen(): void
    {
        $subscriber = $this->kernel->getContainer()->get('test.subscriber');
        self::assertInstanceOf(TasalioSubscriber::class, $subscriber);
        $subscriber->received(new WorkerMessageReceivedEvent(new Envelope(new \stdClass()), 'async'));

        $this->resetServices();

        self::assertSame([Span::CONSUMER], array_column($this->transport->spans(), 'kind'));
    }
}

final class TestKernel extends Kernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    public static RecordingTransport $transport;

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new TasalioBundle()];
    }

    /** The security bundle's configuration, without the bundle. */
    protected function build(ContainerBuilder $container): void
    {
        $container->registerExtension(new class extends Extension {
            public function getAlias(): string
            {
                return 'security';
            }

            public function load(array $configs, ContainerBuilder $container): void
            {
            }
        });
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir().'/tasalio-symfony-'.getmypid().'/cache';
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir().'/tasalio-symfony-'.getmypid().'/log';
    }

    public function order(Request $request, string $id): Response
    {
        $client = $this->getContainer()->get(Client::class);
        \assert($client instanceof Client);
        if ($id === '2') {
            $client->setTag('order', $id);
            throw new \RuntimeException('order failed');
        }
        if ($id === '1') {
            $client->setTag('first', 'yes');
        }

        return new Response('order '.$id);
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['test' => true, 'http_method_override' => false, 'handle_all_throwables' => true, 'php_errors' => ['log' => false], 'messenger' => [
            'transports' => ['async' => ['dsn' => 'in-memory://', 'retry_strategy' => ['max_retries' => 0]]],
            'routing' => [BrokenMessage::class => 'async'],
        ]]);
        $container->extension('security', ['firewalls' => ['main' => ['form_login' => ['password_parameter' => '_magic_word']]]]);
        $container->extension('tasalio', ['key' => 'tsl_sk_symfony', 'enabled' => true, 'heartbeats' => [NightlyReports::class => 'nightly-reports', SyncOrders::class => null], 'options' => ['autoFlush' => false, 'heartbeats' => true]]);
        $container->services()->set('test.transport', RecordingTransport::class)->factory([self::class, 'transport']);
        $container->services()->alias('test.subscriber', TasalioSubscriber::class)->public();
        $container->services()->alias('test.bus', 'messenger.default_bus')->public();
        $container->services()->alias('test.receiver', 'messenger.transport.async')->public();
        $container->services()->set(BrokenHandler::class)->tag('messenger.message_handler');
        $container->services()->set('logger', Logger::class)->args(['app', [service('tasalio.monolog_handler')]]);
    }

    public function process(ContainerBuilder $container): void
    {
        $client = $container->getDefinition(Client::class);
        $options = $client->getArgument(0);
        \assert(\is_array($options));
        $client->replaceArgument(0, ['transport' => new Reference('test.transport')] + $options);
    }

    public static function transport(): RecordingTransport
    {
        return self::$transport;
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('order', '/orders/{id}')->controller('kernel::order');
    }
}

final class BrokenMessage
{
}

final class NightlyReports
{
}

final class SyncOrders
{
}

final class BrokenHandler
{
    public function __invoke(BrokenMessage $message): void
    {
        throw new \RuntimeException('handler broke');
    }
}
