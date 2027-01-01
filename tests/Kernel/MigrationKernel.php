<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Kernel;

use Apacheborys\SymfonyKeycloakBridgeBundle\KeycloakBridgeBundle;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Kernel\Stub\NullPsr18Client;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Migration\AppUser;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Migration\Doctrine;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Nyholm\Psr7\Factory\Psr17Factory;
use Override;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/** A kernel with keycloak_bridge.migration enabled over an in-memory SQLite entity manager. */
final class MigrationKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed> $overrides keycloak_bridge options
     */
    public function __construct(private readonly array $overrides = [])
    {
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
        return TestKernel::runCacheRoot() . 'migration-' . md5(serialize($this->overrides));
    }

    #[Override]
    public function getLogDir(): string
    {
        return $this->getCacheDir() . '/log';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['secret' => 'test', 'test' => true, 'http_method_override' => false]);
        $services = $container->services();
        $services->set('logger', NullLogger::class);
        $services->set('psr18.client', NullPsr18Client::class);
        $services->set('psr17.factory', Psr17Factory::class);
        $services->set('doctrine.orm.entity_manager', EntityManager::class)
            ->factory(Doctrine::entityManager(...))
            ->public();
        $services->set('doctrine.dbal.default_connection', Connection::class)
            ->factory([service('doctrine.orm.entity_manager'), 'getConnection']);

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
            'migration' => ['enabled' => true, 'forward' => ['secret' => 'a-secret-of-at-least-16-bytes']],
            'user_entities' => [AppUser::class => ['realm' => 'users']],
            ...$this->overrides,
        ]);
    }
}
