<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Migration;

use Apacheborys\KeycloakBridgeCore\Config\ReflectionPropertyReader;
use Apacheborys\KeycloakBridgeCore\Config\UserEntityConfig;
use Apacheborys\SymfonyKeycloakBridgeBundle\Migration\MigrationEntities;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;

/** An in-memory SQLite entity manager with the stub users' tables. */
final class Doctrine
{
    public static function entityManager(): EntityManager
    {
        $config = ORMSetup::createAttributeMetadataConfig([__DIR__], true);
        $config->enableNativeLazyObjects(true);

        $entityManager = new EntityManager(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config),
            $config,
        );
        new SchemaTool($entityManager)->createSchema([
            $entityManager->getClassMetadata(AppUser::class),
            $entityManager->getClassMetadata(StrictAppUser::class),
        ]);

        return $entityManager;
    }

    /**
     * @param array<string, array{keycloak_id_field: string, password_field: string}> $fields
     */
    public static function entities(array $fields = [], bool $strict = false): MigrationEntities
    {
        $configs = [UserEntityConfig::fromArray(AppUser::class, ['realm' => 'users'], new ReflectionPropertyReader())];
        if ($strict) {
            $configs[] = UserEntityConfig::fromArray(
                StrictAppUser::class,
                ['realm' => 'staff'],
                new ReflectionPropertyReader(),
            );
        }

        return new MigrationEntities($configs, $fields);
    }
}
