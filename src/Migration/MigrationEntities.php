<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Migration;

use Apacheborys\KeycloakBridgeCore\Config\UserEntityConfig;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;

/**
 * The user entities the migration covers: each one's bridge config, and the Doctrine fields of its Keycloak id and
 * its password hash (keycloak-cluster TDD-010 §4.2). A configured class that Doctrine does not map, such as an
 * in-memory user, is left out.
 *
 * @internal
 */
final readonly class MigrationEntities
{
    /** @var list<UserEntityConfig> */
    private array $configs;

    /**
     * @param iterable<UserEntityConfig>                                   $configs
     * @param array<string, array{keycloak_id_field: string, password_field: string}> $fields by class name
     */
    public function __construct(iterable $configs, private array $fields, private EntityManagerInterface $objects)
    {
        $this->configs = array_values([...$configs]);
    }

    /**
     * The configured classes that are Doctrine entities.
     *
     * @return list<class-string>
     */
    public function classes(): array
    {
        return array_values(array_filter(
            array_map(self::named(...), $this->configs),
            fn(string $className): bool => !$this->objects->getMetadataFactory()->isTransient($className),
        ));
    }

    /**
     * The configured class of a class name, as --class gives it.
     *
     * @return class-string
     */
    public function resolve(string $className): string
    {
        $configured = self::named($this->config($className));
        if ($this->objects->getMetadataFactory()->isTransient($configured)) {
            throw new InvalidArgumentException(sprintf(
                '%s is not a Doctrine entity: the migration reads and marks Doctrine entities only.',
                $configured,
            ));
        }

        return $configured;
    }

    /**
     * The config of the class, or of the configured class it extends (a Doctrine proxy, a subclass).
     */
    public function config(string $className): UserEntityConfig
    {
        foreach ($this->configs as $config) {
            if (is_a($className, $config->getClassName(), true)) {
                return $config;
            }
        }

        throw new InvalidArgumentException(sprintf('No user entity is configured for %s.', $className));
    }

    /**
     * @return class-string
     */
    private static function named(UserEntityConfig $config): string
    {
        /** @var class-string $className UserEntityConfig accepts only a class that implements KeycloakUserInterface */
        $className = $config->getClassName();

        return $className;
    }

    public function realmOf(string $className): string
    {
        return $this->config($className)->getRealm();
    }

    public function keycloakIdField(string $className): string
    {
        return $this->fields($className)['keycloak_id_field'];
    }

    public function passwordField(string $className): string
    {
        return $this->fields($className)['password_field'];
    }

    /**
     * @return array{keycloak_id_field: string, password_field: string}
     */
    private function fields(string $className): array
    {
        return $this->fields[$this->config($className)->getClassName()]
            ?? ['keycloak_id_field' => 'keycloakId', 'password_field' => 'password'];
    }
}
