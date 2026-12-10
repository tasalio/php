<?php

declare(strict_types=1);

namespace Tasalio\Symfony;

use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Tasalio\Client;
use Tasalio\Monolog\TasalioHandler;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Errors from the kernel and the console, a span for each request, command and Messenger message,
 * HttpClient calls and DBAL queries as their children, trace and identity carried to workers on a
 * stamp, Scheduler heartbeats, the `tasalio.monolog_handler` service, and the signed-in user, read
 * from the security token when something is captured.
 */
final class TasalioBundle extends AbstractBundle
{
    protected string $extensionAlias = 'tasalio';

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
                ->floatNode('traces_sample_rate')->defaultValue(1.0)->end()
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
        $builder->prependExtensionConfig('monolog', ['handlers' => ['tasalio' => ['type' => 'service', 'id' => 'tasalio.monolog_handler', 'channels' => ['!event']]]]);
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
            'enabled' => $enabled === null ? $builder->getParameter('kernel.environment') !== 'test' : $enabled,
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
        if (interface_exists(HttpClientInterface::class) && trait_exists(\Symfony\Component\HttpClient\AsyncDecoratorTrait::class)) {
            $services->set(TracingHttpClient::class)
                ->decorate('http_client', null, 0, ContainerInterface::IGNORE_ON_INVALID_REFERENCE)
                ->args([service('.inner'), service(Client::class)]);
        }
        if (class_exists(\Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware::class) && !interface_exists('Doctrine\DBAL\Driver\ServerInfoAwareConnection')) {
            $services->set(TracingDbalMiddleware::class)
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
                $id = method_exists($user, 'getId') ? $user->getId() : $user->getUserIdentifier();

                return \is_string($id) || \is_int($id) ? $id : null;
            };
        }

        $client = new Client($options);
        $client->redactKeys($passwordParameters);

        return $client;
    }
}
