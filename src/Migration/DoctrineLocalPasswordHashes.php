<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Migration;

use Apacheborys\KeycloakBridgeCore\Migration\LocalPasswordHashesInterface;
use Doctrine\ORM\EntityManagerInterface;
use Override;

/**
 * Empties the local hash of the user with a Keycloak id, in every configured user entity (keycloak-cluster
 * ADR 0020): NULL when the column allows it, otherwise an empty string, which no hasher accepts. It writes with DQL,
 * so an entity already loaded in a long-running process keeps its old value until it is reloaded.
 */
final readonly class DoctrineLocalPasswordHashes implements LocalPasswordHashesInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MigrationEntities $entities,
    ) {}

    #[Override]
    public function forget(string $keycloakId): bool
    {
        $forgotten = 0;
        foreach ($this->entities->classes() as $className) {
            $password = $this->entities->passwordField($className);
            $nullable = $this->entityManager->getClassMetadata($className)->isNullable($password);

            $query = $this->entityManager->createQueryBuilder()
                ->update($className, 'u')
                ->set(sprintf('u.%s', $password), $nullable ? 'NULL' : "''")
                ->where(sprintf('u.%s = :keycloakId', $this->entities->keycloakIdField($className)))
                ->setParameter('keycloakId', $keycloakId)
                ->getQuery();
            $updated = $query->execute();
            $forgotten += is_int($updated) ? $updated : 0;
        }

        return $forgotten > 0;
    }
}
