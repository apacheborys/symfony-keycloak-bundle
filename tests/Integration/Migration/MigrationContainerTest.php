<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Integration\Migration;

use Apacheborys\KeycloakBridgeCore\Migration\DropLocalPasswordHash;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationUserSourceInterface;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForwarder;
use Apacheborys\KeycloakPhpClient\Event\EventOrigin;
use Apacheborys\KeycloakPhpClient\Event\EventOriginKind;
use Apacheborys\KeycloakPhpClient\Event\UserPasswordChanged;
use Apacheborys\SymfonyKeycloakBridgeBundle\Migration\DbalPasswordForwardStore;
use Apacheborys\SymfonyKeycloakBridgeBundle\Migration\DoctrineMigrationUserSource;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Kernel\EventsKernel;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Kernel\MigrationKernel;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Migration\AppUser;
use DateTimeImmutable;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerInterface;

/** keycloak_bridge.migration: the commands, the forward, and the listener, wired. */
final class MigrationContainerTest extends TestCase
{
    private const string KEYCLOAK_ID = '0b8a5c8e-6f3e-4b7a-9d2c-1e5f7a9b3c4d';

    public function testTheMigrationIsWired(): void
    {
        $kernel = new MigrationKernel();
        $kernel->boot();
        $container = $this->testContainer($kernel);

        $application = new Application($kernel);
        foreach (['keycloak:users:migrate', 'keycloak:users:legacy-report', 'keycloak:migration:preflight',
            'keycloak:passwords:forward'] as $name) {
            self::assertTrue($application->has($name), $name);
        }
        $source = $container->get(MigrationUserSourceInterface::class);
        self::assertInstanceOf(DoctrineMigrationUserSource::class, $source);

        $entityManager = $container->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManager::class, $entityManager);
        $store = $container->get(DbalPasswordForwardStore::class);
        self::assertInstanceOf(DbalPasswordForwardStore::class, $store);
        $schema = new Schema();
        $store->configureSchema($schema);
        foreach ($schema->toSql($entityManager->getConnection()->getDatabasePlatform()) as $sql) {
            $entityManager->getConnection()->executeStatement($sql);
        }

        $forwarder = $kernel->getContainer()->get(PasswordForwarder::class);
        self::assertInstanceOf(PasswordForwarder::class, $forwarder);
        self::assertSame('users', $forwarder->forward(new AppUser(1, null, self::KEYCLOAK_ID), 'New-Secret')?->realm);
        self::assertSame(
            [self::KEYCLOAK_ID],
            $entityManager->getConnection()->fetchFirstColumn('SELECT keycloak_id FROM keycloak_password_forwards'),
        );

        $entityManager->persist(new AppUser(2, 'hash', self::KEYCLOAK_ID));
        $entityManager->flush();
        $dispatcher = $container->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->dispatch(new UserPasswordChanged(
            'ev-1',
            'users',
            new DateTimeImmutable(),
            self::KEYCLOAK_ID,
            new EventOrigin(EventOriginKind::User, 'UPDATE_PASSWORD'),
        ));
        self::assertSame(
            [null],
            $entityManager->getConnection()->fetchFirstColumn('SELECT password FROM app_users'),
        );
        self::assertTrue($container->has(DropLocalPasswordHash::class));
        $kernel->shutdown();
    }

    public function testTheLocalHashCanBeKept(): void
    {
        $kernel = new MigrationKernel([
            'migration' => [
                'enabled' => true,
                'drop_local_hash' => false,
                'forward' => ['secret' => 'a-secret-of-at-least-16-bytes'],
            ],
        ]);
        $kernel->boot();

        self::assertFalse($this->testContainer($kernel)->has(DropLocalPasswordHash::class));
        self::assertTrue($this->testContainer($kernel)->has(PasswordForwarder::class));
        $kernel->shutdown();
    }

    public function testTheMigrationNeedsAUserEntity(): void
    {
        $kernel = new MigrationKernel(['user_entities' => []]);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageIs('keycloak_bridge.migration needs at least one user entity.');
        $kernel->boot();
    }

    public function testWithoutTheMigrationNoneOfItIsThere(): void
    {
        $kernel = new EventsKernel(['enabled' => false]);
        $kernel->boot();

        self::assertFalse($this->testContainer($kernel)->has(PasswordForwarder::class));
        self::assertFalse(new Application($kernel)->has('keycloak:users:migrate'));
        $kernel->shutdown();
    }

    private function testContainer(MigrationKernel|EventsKernel $kernel): ContainerInterface
    {
        $container = $kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);

        return $container;
    }
}
