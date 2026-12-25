<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Kernel;

use Apacheborys\SymfonyKeycloakBridgeBundle\KeycloakBridgeBundle;
use Apacheborys\SymfonyKeycloakBridgeBundle\Password\PasswordHashExporter;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Kernel\Stub\NullPsr18Client;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\LocalUser;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Password\HashedUser;
use Nyholm\Psr7\Factory\Psr17Factory;
use Override;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\PasswordHasher\Hasher\PlaintextPasswordHasher;

/**
 * SecurityBundle with one named hasher per Symfony hasher kind, so that the exporter reads the map Symfony itself
 * builds from security.yaml (on each supported Symfony line).
 */
final class PasswordHasherKernel extends Kernel
{
    use MicroKernelTrait;

    public const array HASHERS = [
        'native' => ['algorithm' => 'native', 'cost' => 4],
        'bcrypt' => ['algorithm' => 'bcrypt', 'cost' => 4],
        'argon2id' => ['algorithm' => 'argon2id', 'time_cost' => 3, 'memory_cost' => 1024],
        'pbkdf2' => ['algorithm' => 'pbkdf2'],
        'pbkdf2_sha256_hex' => [
            'algorithm' => 'pbkdf2', 'hash_algorithm' => 'sha256', 'encode_as_base64' => false,
            'iterations' => 20, 'key_length' => 32,
        ],
        'sha512' => ['algorithm' => 'sha512'],
        'sha1_hex' => ['algorithm' => 'sha1', 'encode_as_base64' => false, 'iterations' => 1],
        'legacy_sha256' => ['algorithm' => 'sha256', 'iterations' => 10],
        'migrating' => ['algorithm' => 'auto', 'cost' => 4, 'migrate_from' => ['legacy_sha256']],
        'plaintext' => ['algorithm' => 'plaintext'],
        'custom' => ['id' => 'test.custom_hasher'],
    ];

    #[Override]
    public function getCacheDir(): string
    {
        return sys_get_temp_dir() . '/keycloak-bridge-test/password-hasher-' . Kernel::VERSION;
    }

    #[Override]
    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new SecurityBundle(), new KeycloakBridgeBundle()];
    }

    #[Override]
    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                $container->getDefinition(PasswordHashExporter::class)->setPublic(true);
            }
        });
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['secret' => 'test', 'test' => true]);
        $container->extension('security', [
            'password_hashers' => [HashedUser::class => ['algorithm' => 'auto', 'cost' => 4], ...self::HASHERS],
            'providers' => ['memory' => ['memory' => null]],
            'firewalls' => ['main' => ['lazy' => true, 'provider' => 'memory']],
        ]);

        $services = $container->services();
        $services->set('test.custom_hasher', PlaintextPasswordHasher::class);
        $services->set('psr18.client', NullPsr18Client::class);
        $services->set('psr17.factory', Psr17Factory::class);

        $container->extension('keycloak_bridge', [
            'base_url' => 'https://example.test',
            'client_realm' => 'master',
            'client_id' => 'bridge-client',
            'client_secret' => 'bridge-secret',
            'callsign' => 'bridge',
            'http_client_service' => 'psr18.client',
            'request_factory_service' => 'psr17.factory',
            'stream_factory_service' => 'psr17.factory',
            'security' => [
                'allowed_issuers' => ['https://example.test/realms/users-realm'],
                'allowed_audiences' => ['bridge-api'],
            ],
            'user_entities' => [LocalUser::class => ['realm' => 'users-realm']],
        ]);
    }
}
