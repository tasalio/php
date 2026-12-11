<?php

declare(strict_types=1);

namespace Tasalio\Symfony;

use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\AsyncDecoratorTrait;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Tasalio\Client;
use Tasalio\Monolog\TasalioHandler;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Errors from the kernel and the console, a span for each request, command and Messenger message,
 * HttpClient calls, DBAL queries and mail as their children, trace and identity carried to workers on a
 * stamp, Scheduler heartbeats, the `tasalio.monolog_handler` service, and the signed-in user, read
 * from the security token when something is captured.
 */
final class TasalioBundle extends AbstractBundle implements CompilerPassInterface
{
    protected string $extensionAlias = 'tasalio';

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass($this);
    }

    /**
     * `http_client` and every scoped client: each is its own service over the transport.
     *
     * @internal
     */
    public function process(ContainerBuilder $container): void
    {
        if (!interface_exists(HttpClientInterface::class) || !trait_exists(AsyncDecoratorTrait::class)) {
            return;
        }
        foreach (array_keys($container->findTaggedServiceIds('http_client.client')) as $id) {
            $container->register('.tasalio.'.$id, TracingHttpClient::class)
                ->setDecoratedService($id)
                ->setArguments([new Reference('.inner'), new Reference(Client::class)]);
        }
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('key')->defaultValue('%env(default::TASALIO_KEY)%')->end()
                ->scalarNode('host')->defaultNull()->end()
                ->scalarNode('enabled')->defaultNull()->info('Off in the test environment unless set')->end()
                ->scalarNode('environment')->defaultValue('%env(default:kernel.environment:TASALIO_ENVIRONMENT)%')->end()
                ->scalarNode('release')->defaultNull()->end()
                ->scalarNode('service')->defaultNull()->end()
                ->scalarNode('proxy')->defaultValue('%env(default::TASALIO_PROXY)%')->info('An HTTP proxy for sending; PHP-FPM hides HTTPS_PROXY from cURL by default')->end()
                ->scalarNode('ca_bundle')->defaultNull()->info('A PEM file of extra CAs to trust')->end()
                ->floatNode('traces_sample_rate')->defaultNull()->end()
                ->arrayNode('trace_propagation_targets')->scalarPrototype()->end()->end()
                ->arrayNode('ignore_paths')->scalarPrototype()->end()->defaultValue(['/_wdt', '/_profiler'])->end()
                ->scalarNode('log_level')->defaultValue('info')->info('The lowest Monolog level sent; false sends no logs')->end()
                ->arrayNode('heartbeats')->info('Scheduler message class => heartbeat handle, or ~ for the class name')->useAttributeAsKey('message')->scalarPrototype()->end()->end()
                ->variableNode('options')->defaultValue([])->info('Any other option of Tasalio\Client')->end()
            ->end();
    }

    /** Logs go to Tasalio without a line of Monolog config, and what form login names its password is a redacted key. */
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $passwords = [];
        foreach ($builder->getExtensionConfig('security') as $security) {
            foreach (\is_array($security) && \is_array($security['firewalls'] ?? null) ? $security['firewalls'] : [] as $firewall) {
                $passwords[] = \is_array($firewall) && \is_array($firewall['form_login'] ?? null) ? $firewall['form_login']['password_parameter'] ?? null : null;
            }
        }
        $builder->setParameter('tasalio.password_parameters', array_values(array_filter($passwords, \is_string(...))));
        if (!$builder->hasExtension('monolog')) {
            return;
        }
        foreach ($builder->getExtensionConfig('tasalio') as $config) {
            if (\is_array($config) && ($config['log_level'] ?? null) === false) {
                return;
            }
        }
        $builder->prependExtensionConfig('monolog', ['handlers' => ['tasalio' => ['type' => 'service', 'id' => 'tasalio.monolog_handler', 'channels' => ['!event', '!deprecation']]]]);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $enabled = $config['enabled'] ?? null;
        $options = array_filter([
            'key' => $config['key'],
            'host' => $config['host'],
            // Unset, the client reads TASALIO_ENABLED; the test environment is off unless that says otherwise.
            'enabled' => $enabled ?? ($builder->getParameter('kernel.environment') === 'test' ? '%env(bool:default:tasalio.off:TASALIO_ENABLED)%' : null),
            'environment' => $config['environment'],
            'release' => $config['release'],
            'service' => $config['service'],
            'proxy' => $config['proxy'],
            'caBundle' => $config['ca_bundle'],
            'tracesSampleRate' => $config['traces_sample_rate'],
            'tracePropagationTargets' => $config['trace_propagation_targets'],
            'projectRoot' => '%kernel.project_dir%',
        ], static fn (mixed $v): bool => $v !== null);
        $options = array_replace($options, \is_array($config['options']) ? $config['options'] : []);
        $builder->setParameter('tasalio.off', false);

        $services = $container->services();
        $services->set(Client::class)
            ->factory([self::class, 'client'])
            ->args([$options, service('security.untracked_token_storage')->nullOnInvalid(), '%tasalio.password_parameters%'])
            ->public();
        $services->alias('tasalio', Client::class)->public();
        $services->set(TasalioSubscriber::class)
            ->args([service(Client::class), $config['ignore_paths'], $config['heartbeats']])
            ->tag('kernel.event_subscriber')
            ->tag('kernel.reset', ['method' => 'reset']);
        $services->set('tasalio.monolog_handler', TasalioHandler::class)->args([service(Client::class), $config['log_level'] ?: 'info']);
        $services->set(TestCommand::class)
            ->args([service(Client::class)])
            ->tag('console.command', ['command' => 'tasalio:test']);
        if (class_exists(\Twig\Extension\AbstractExtension::class)) {
            $services->set(TwigExtension::class)
                ->args([service(Client::class)])
                ->tag('twig.extension');
        }
        if (class_exists(\Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware::class)) {
            $services->set(interface_exists('Doctrine\DBAL\Driver\ServerInfoAwareConnection') ? TracingDbal3Middleware::class : TracingDbalMiddleware::class)
                ->args([service(Client::class)])
                ->tag('doctrine.middleware');
        }
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string>         $passwordParameters
     */
    public static function client(array $options, ?TokenStorageInterface $tokens = null, array $passwordParameters = []): Client
    {
        if ($tokens !== null) {
            $options['userResolver'] ??= static function () use ($tokens): string|int|null {
                $user = $tokens->getToken()?->getUser();
                if ($user === null) {
                    return null;
                }
                // Never getUserIdentifier(): it is usually the email address.
                $id = method_exists($user, 'getId') ? $user->getId() : null;

                return \is_string($id) || \is_int($id) ? $id : ($id instanceof \Stringable ? (string) $id : null);
            };
        }

        $client = new Client($options);
        $client->redactKeys($passwordParameters);

        return $client;
    }
}
