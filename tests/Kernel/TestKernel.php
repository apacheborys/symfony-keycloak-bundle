<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Kernel;

use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClient;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtVerificationServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakService;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakUserIdentifierAttributeServiceInterface;
use Apacheborys\KeycloakPhpClient\ValueObject\KeycloakClientConfig;
use Apacheborys\SymfonyKeycloakBridgeBundle\CacheWarmer\SigningKeysCacheWarmer;
use Apacheborys\SymfonyKeycloakBridgeBundle\KeycloakBridgeBundle;
use Apacheborys\SymfonyKeycloakBridgeBundle\Mapper\LocalEntityMapper;
use Apacheborys\SymfonyKeycloakBridgeBundle\Security\KeycloakJwtAuthenticator;
use Apacheborys\SymfonyKeycloakBridgeBundle\Service\KeycloakBootstrapper;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Kernel\Stub\NullPsr18Client;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\CustomMappedUser;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\InMemoryLogger;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\LocalUser;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Mapper\CustomMappedUserMapper;
use Nyholm\Psr7\Factory\Psr17Factory;
use Override;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Kernel;

final class TestKernel extends Kernel
{
    use MicroKernelTrait;
    private static bool $cleanupRegistered = false;

    /**
     * @param array<string, mixed> $keycloakOverrides top-level keycloak_bridge options replacing the defaults below
     */
    public function __construct(
        string $environment,
        bool $debug,
        private readonly bool $exposeInfrastructureFailureStatus = true,
        private readonly array $keycloakOverrides = [],
    ) {
        parent::__construct($environment, $debug);
    }

    /**
     * One cache directory per PHPUnit process: a container compiled by an earlier run would skip the bundle's
     * extension and compiler passes, so those tests (and coverage) would depend on what ran before.
     */
    public static function runCacheRoot(): string
    {
        $root = sys_get_temp_dir() . '/keycloak-bridge-test/' . getmypid() . '/';
        if (!self::$cleanupRegistered) {
            self::$cleanupRegistered = true;
            register_shutdown_function(static fn() => new Filesystem()->remove($root));
        }

        return $root;
    }

    /**
     * Kernels with different overrides must not share a compiled container.
     */
    #[Override]
    public function getCacheDir(): string
    {
        return self::runCacheRoot() . md5(serialize($this->keycloakOverrides));
    }

    #[Override]
    public function registerBundles(): iterable
    {
        return [
            new FrameworkBundle(),
            new KeycloakBridgeBundle(),
        ];
    }

    #[Override]
    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);

        $container->addCompilerPass(
            new class implements CompilerPassInterface {
                public function process(ContainerBuilder $container): void
                {
                    $serviceId = KeycloakService::class;
                    $aliasId = KeycloakServiceInterface::class;
                    $acceptanceAliasId = KeycloakJwtAcceptanceServiceInterface::class;
                    $jwtAliasId = KeycloakJwtVerificationServiceInterface::class;
                    $identifierAliasId = KeycloakUserIdentifierAttributeServiceInterface::class;
                    $mapperId = LocalEntityMapper::class;
                    $customMapperId = CustomMappedUserMapper::class;
                    $authenticatorId = KeycloakJwtAuthenticator::class;
                    $authenticatorAliasId = 'keycloak.jwt_authenticator';
                    $bootstrapperId = KeycloakBootstrapper::class;
                    $bootstrapperAliasId = 'keycloak.bootstrapper';

                    foreach ([KeycloakClientConfig::class, SigningKeysCacheWarmer::class] as $id) {
                        if ($container->hasDefinition($id)) {
                            $container->getDefinition($id)->setPublic(true);
                        }
                    }

                    if ($container->hasDefinition(KeycloakHttpClient::class)) {
                        $cacheArgument = $container->getDefinition(KeycloakHttpClient::class)->getArgument(4);
                        $container->setParameter(
                            'test.signing_key_cache_pool',
                            $cacheArgument instanceof Reference ? (string) $cacheArgument : null,
                        );
                    }

                    if ($container->hasDefinition($serviceId)) {
                        $container->getDefinition($serviceId)->setPublic(true);
                    }

                    if ($container->hasAlias($aliasId)) {
                        $container->getAlias($aliasId)->setPublic(true);
                    }

                    if ($container->hasAlias($acceptanceAliasId)) {
                        $container->getAlias($acceptanceAliasId)->setPublic(true);
                    }

                    if ($container->hasAlias($jwtAliasId)) {
                        $container->getAlias($jwtAliasId)->setPublic(true);
                    }

                    if ($container->hasAlias($identifierAliasId)) {
                        $container->getAlias($identifierAliasId)->setPublic(true);
                    }

                    if ($container->hasDefinition($mapperId)) {
                        $container->getDefinition($mapperId)->setPublic(true);
                    }

                    if ($container->hasDefinition($customMapperId)) {
                        $container->getDefinition($customMapperId)->setPublic(true);
                    }

                    if ($container->hasDefinition($authenticatorId)) {
                        $container->getDefinition($authenticatorId)->setPublic(true);
                    }

                    if ($container->hasAlias($authenticatorAliasId)) {
                        $container->getAlias($authenticatorAliasId)->setPublic(true);
                    }

                    if ($container->hasDefinition($bootstrapperId)) {
                        $container->getDefinition($bootstrapperId)->setPublic(true);
                    }

                    if ($container->hasAlias($bootstrapperAliasId)) {
                        $container->getAlias($bootstrapperAliasId)->setPublic(true);
                    }
                }
            },
        );
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension(
            namespace: 'framework',
            config: [
                'secret' => 'test',
                'test' => true,
            ],
        );

        $container->parameters()
            ->set('env(KEYCLOAK_TEST_ISSUER)', 'https://example.test/realms/users-realm')
            ->set('env(KEYCLOAK_TEST_AUDIENCE)', 'bridge-api');

        $services = $container->services();

        $services
            ->set('psr18.client', NullPsr18Client::class);

        $services
            ->set('psr17.factory', Psr17Factory::class);

        $services
            ->set('test.logger', InMemoryLogger::class)
            ->public();

        $container->extension(
            namespace: 'keycloak_bridge',
            config: [
                'base_url' => 'https://example.test',
                'client_realm' => 'master',
                'client_id' => 'bridge-client',
                'client_secret' => 'bridge-secret',
                'callsign' => 'bridge',
                'http_client_service' => 'psr18.client',
                'request_factory_service' => 'psr17.factory',
                'stream_factory_service' => 'psr17.factory',
                'logger_service' => 'test.logger',
                'realm_list_ttl' => 30,
                'signing_keys' => ['ttl' => 300, 'cold_start_wait_ms' => 0],
                'security' => [
                    'allowed_issuers' => ['%env(KEYCLOAK_TEST_ISSUER)%'],
                    'allowed_audiences' => ['%env(KEYCLOAK_TEST_AUDIENCE)%'],
                    'expose_infrastructure_failure_status' => $this->exposeInfrastructureFailureStatus,
                ],
                'user_entities' => [
                    LocalUser::class => [
                        'realm' => 'users-realm',
                        'attributes_map' => [
                            [
                                'property' => 'id',
                                'attribute_name' => 'local-user-id',
                                'create_if_missing' => true,
                                'required' => [
                                    'roles' => ['admin'],
                                ],
                            ],
                            [
                                'property' => 'firstName',
                                'attribute_name' => 'profile-first-name',
                                'create_if_missing' => true,
                                'required' => false,
                            ],
                        ],
                        'role' => [
                            'allow_creation' => true,
                            'prefix' => 'payment.',
                            'suffix' => '.svc',
                        ],
                    ],
                    CustomMappedUser::class => [
                        'realm' => 'custom-realm',
                        'mapper' => CustomMappedUserMapper::class,
                    ],
                ],
                ...$this->keycloakOverrides,
            ],
        );
    }

    protected function configureRoutes(LoaderInterface $loader): void {}
}
