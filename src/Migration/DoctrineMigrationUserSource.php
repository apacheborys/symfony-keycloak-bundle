<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Migration;

use Apacheborys\KeycloakBridgeCore\Migration\MigrationCandidate;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationUserSourceInterface;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use Apacheborys\SymfonyKeycloakBridgeBundle\Password\PasswordHashExporter;
use Apacheborys\SymfonyKeycloakBridgeBundle\Password\UnsupportedPasswordHasher;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use LogicException;
use Override;
use Stringable;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;

/**
 * The app's users for the migration, read and written with Doctrine (keycloak-cluster TDD-010 §4.2). The key is the
 * entity's identifier; the hash comes from PasswordHashExporter. The entity manager is cleared before each batch, so
 * a long run does not grow.
 */
final readonly class DoctrineMigrationUserSource implements MigrationUserSourceInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private PasswordHashExporter $exporter,
        private MigrationEntities $entities,
    ) {}

    #[Override]
    public function pending(string $className, ?string $afterKey, int $batch): iterable
    {
        return $this->read($className, $afterKey, $batch, migrated: false);
    }

    #[Override]
    public function countPending(string $className): int
    {
        [$key, $keycloakId] = $this->fields($className);

        $count = $this->entityManager->createQueryBuilder()
            ->select(sprintf('COUNT(u.%s)', $key))
            ->from($className, 'u')
            ->where(sprintf('u.%s IS NULL', $keycloakId))
            ->getQuery()
            ->getSingleScalarResult();

        return is_numeric($count) ? (int) $count : 0;
    }

    #[Override]
    public function migrated(string $className, ?string $afterKey, int $batch): iterable
    {
        return $this->read($className, $afterKey, $batch, migrated: true);
    }

    #[Override]
    public function markMigrated(MigrationCandidate $candidate, string $keycloakId): bool
    {
        $className = $this->entityManager->getClassMetadata($candidate->user::class)->getName();
        [$key, $keycloakIdField, $passwordField, $metadata] = $this->fields($className);
        // The mapped column as it was read, whatever getPassword() makes of it.
        $hash = $metadata->getFieldValue($candidate->user, $passwordField);

        $query = $this->entityManager->createQueryBuilder()
            ->update($className, 'u')
            ->set(sprintf('u.%s', $keycloakIdField), ':keycloakId')
            ->where(sprintf('u.%s = :key', $key))
            ->setParameter('keycloakId', $keycloakId)
            ->setParameter('key', $candidate->key, $metadata->getTypeOfField($key));
        if (!is_string($hash) || $hash === '') {
            $query->andWhere(sprintf("u.%1\$s IS NULL OR u.%1\$s = ''", $passwordField));
        } else {
            $query->andWhere(sprintf('u.%s = :hash', $passwordField))->setParameter('hash', $hash);
        }

        return $query->getQuery()->execute() === 1;
    }

    /**
     * @param class-string $className
     *
     * @return list<MigrationCandidate>
     */
    private function read(string $className, ?string $afterKey, int $batch, bool $migrated): array
    {
        [$key, $keycloakId, , $metadata] = $this->fields($className);
        $this->entityManager->clear();

        $query = $this->entityManager->createQueryBuilder()
            ->select('u')
            ->from($className, 'u')
            ->where(sprintf($migrated ? 'u.%s IS NOT NULL' : 'u.%s IS NULL', $keycloakId))
            ->orderBy(sprintf('u.%s', $key), 'ASC')
            ->setMaxResults($batch);
        if ($afterKey !== null) {
            $query->andWhere(sprintf('u.%s > :after', $key))
                ->setParameter('after', $afterKey, $metadata->getTypeOfField($key));
        }

        $users = $query->getQuery()->getResult();
        $candidates = [];
        foreach (is_iterable($users) ? $users : [] as $user) {
            if (!$user instanceof KeycloakUserInterface) {
                throw new LogicException(sprintf('%s must implement %s.', $className, KeycloakUserInterface::class));
            }

            $candidates[] = $this->candidate($user, self::key($metadata->getFieldValue($user, $key), $className));
        }

        return $candidates;
    }

    private function candidate(KeycloakUserInterface $user, string $key): MigrationCandidate
    {
        if (!$user instanceof PasswordAuthenticatedUserInterface) {
            return new MigrationCandidate($user, $key, null, sprintf(
                'the user class does not implement %s',
                PasswordAuthenticatedUserInterface::class,
            ));
        }

        try {
            return new MigrationCandidate($user, $key, $this->exporter->export($user));
        } catch (UnsupportedPasswordHasher $e) {
            return new MigrationCandidate($user, $key, null, $e->getMessage());
        }
    }

    private static function key(mixed $value, string $className): string
    {
        if (is_int($value) || is_string($value) || $value instanceof Stringable) {
            return (string) $value;
        }

        throw new LogicException(sprintf('The identifier of %s cannot be read as a string.', $className));
    }

    /**
     * The identifier, the Keycloak id and the password fields of the class, checked against its mapping.
     *
     * @param class-string $className
     *
     * @return array{string, string, string, ClassMetadata<object>}
     */
    private function fields(string $className): array
    {
        $metadata = $this->entityManager->getClassMetadata($className);
        $identifier = $metadata->getIdentifierFieldNames();
        if (count($identifier) !== 1) {
            throw new LogicException(sprintf('%s needs a single identifier field for the migration.', $className));
        }

        $keycloakId = $this->entities->keycloakIdField($className);
        $password = $this->entities->passwordField($className);
        foreach ([$keycloakId, $password] as $field) {
            if (!$metadata->hasField($field)) {
                throw new LogicException(sprintf(
                    '%s has no mapped field "%s": set keycloak_id_field and password_field of the user entity.',
                    $className,
                    $field,
                ));
            }
        }

        return [$identifier[0], $keycloakId, $password, $metadata];
    }
}
