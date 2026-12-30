<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Kernel;

use Apacheborys\KeycloakPhpClient\Event\UserCreated;
use Apacheborys\SymfonyKeycloakBridgeBundle\KeycloakBridgeBundle;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Kernel\Stub\NullPsr18Client;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Event\RecordingListener;
use Nyholm\Psr7\Factory\Psr17Factory;
use Override;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/** A kernel with keycloak_bridge.events enabled and its route imported. */
final class EventsKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed> $events the keycloak_bridge.events configuration
     * @param array<string, mixed> $overrides other keycloak_bridge options
     * @param string|false|null $lock framework.lock, for example "flock"; false: none; null: the framework's default
     */
    public function __construct(
        private readonly array $events,
        private readonly array $overrides = [],
        private readonly string|false|null $lock = null,
    ) {
        parent::__construct('test', false);
    }

    #[Override]
    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new KeycloakBridgeBundle()];
    }

    #[Override]
    public function getCacheDir(): string
    {
        return TestKernel::runCacheRoot() . 'events-' . md5(serialize([$this->events, $this->overrides, $this->lock]));
    }

    #[Override]
    public function getLogDir(): string
    {
        return $this->getCacheDir() . '/log';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'test',
            'test' => true,
            'http_method_override' => false,
            ...($this->lock === null ? [] : ['lock' => $this->lock]),
        ]);
        $services = $container->services();
        $services->set('logger', NullLogger::class);
        $services->set('psr18.client', NullPsr18Client::class);
        $services->set('psr17.factory', Psr17Factory::class);
        $services->set(RecordingListener::class)
            ->public()
            ->tag('kernel.event_listener', ['event' => UserCreated::class, 'method' => '__invoke']);

        $container->extension('keycloak_bridge', [
            'base_url' => 'https://example.test',
            'client_realm' => 'demo',
            'client_id' => 'bridge-client',
            'client_secret' => 'bridge-secret',
            'callsign' => 'bridge',
            'http_client_service' => 'psr18.client',
            'request_factory_service' => 'psr17.factory',
            'stream_factory_service' => 'psr17.factory',
            'cache_pool' => 'cache.app',
            'signing_keys' => ['warm_up' => false],
            'security' => ['allowed_issuers' => ['https://example.test/realms/demo'], 'allowed_audiences' => ['api']],
            'events' => $this->events,
            ...$this->overrides,
        ]);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        if (($this->events['secrets'] ?? []) !== []) {
            $routes->import('.', 'keycloak_bridge_events');
        }
    }
}
