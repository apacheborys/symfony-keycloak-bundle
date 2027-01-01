<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Migration;

use Apacheborys\KeycloakBridgeCore\Migration\PasswordForward;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForwardStoreInterface;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordSealer;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Override;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * The password forwards in a table of the app's database (keycloak-cluster TDD-010 §4.4), one row per Keycloak id:
 * a newer forward replaces the older one. The password is sealed with the app's secret. The row can be written in the
 * app's own transaction, as an outbox; `keycloak:passwords:forward` sends it.
 */
final readonly class DbalPasswordForwardStore implements PasswordForwardStoreInterface
{
    public const string DEFAULT_TABLE = 'keycloak_password_forwards';

    public function __construct(
        private Connection $connection,
        private PasswordSealer $sealer,
        private string $table = self::DEFAULT_TABLE,
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    #[Override]
    public function add(PasswordForward $forward): void
    {
        $row = [
            'id' => $forward->id,
            'realm' => $forward->realm,
            'keycloak_id' => $forward->keycloakId,
            'password' => $this->sealer->seal($forward->plainPassword),
            'created_at' => $forward->createdAt->setTimezone(new DateTimeZone('UTC')),
            'attempts' => $forward->attempts,
        ];
        $types = ['created_at' => Types::DATETIME_IMMUTABLE, 'attempts' => Types::INTEGER];
        $write = function () use ($row, $types): void {
            $this->connection->transactional(function (Connection $connection) use ($row, $types): void {
                $connection->delete($this->table, ['keycloak_id' => $row['keycloak_id']]);
                $connection->insert($this->table, $row, $types);
            });
        };

        try {
            $write();
        } catch (UniqueConstraintViolationException) {
            $write();
        }
    }

    #[Override]
    public function due(int $limit): iterable
    {
        $rows = $this->connection->createQueryBuilder()
            ->select('id', 'realm', 'keycloak_id', 'password', 'created_at', 'attempts')
            ->from($this->table)
            ->orderBy('created_at')
            ->addOrderBy('id')
            ->setMaxResults($limit)
            ->executeQuery()
            ->fetchAllAssociative();

        $forwards = [];
        foreach ($rows as $row) {
            $id = self::text($row['id']);
            try {
                $plain = $this->sealer->open(self::text($row['password']));
            } catch (RuntimeException) {
                $this->logger->warning(
                    'Keycloak password forward {id} cannot be opened (the secret changed?): it is deleted unsent.',
                    ['id' => $id],
                );
                $this->remove($id);

                continue;
            }

            $forwards[] = new PasswordForward(
                $id,
                self::text($row['realm']),
                self::text($row['keycloak_id']),
                $plain,
                new DateTimeImmutable(self::text($row['created_at']), new DateTimeZone('UTC')),
                is_numeric($row['attempts']) ? (int) $row['attempts'] : 0,
            );
        }

        return $forwards;
    }

    #[Override]
    public function remove(string $id): void
    {
        $this->connection->delete($this->table, ['id' => $id]);
    }

    #[Override]
    public function attemptFailed(string $id, int $attempts): void
    {
        $this->connection->update($this->table, ['attempts' => $attempts], ['id' => $id]);
    }

    /**
     * Adds the table to the app's schema, for `doctrine:migrations:diff` and `doctrine:schema:update`.
     */
    public function configureSchema(Schema $schema): void
    {
        if ($schema->hasTable($this->table)) {
            return;
        }

        $table = $schema->createTable($this->table);
        $table->addColumn('id', Types::STRING, ['length' => 36]);
        $table->addColumn('realm', Types::STRING, ['length' => 255]);
        $table->addColumn('keycloak_id', Types::STRING, ['length' => 36]);
        $table->addColumn('password', Types::TEXT);
        $table->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $table->addColumn('attempts', Types::INTEGER, ['default' => 0]);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['keycloak_id'], $this->table . '_keycloak_id');
        $table->addIndex(['created_at'], $this->table . '_created_at');
    }

    public function usesConnection(Connection $connection): bool
    {
        return $connection === $this->connection;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
