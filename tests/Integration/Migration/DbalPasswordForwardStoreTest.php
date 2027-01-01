<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Integration\Migration;

use Apacheborys\KeycloakBridgeCore\Migration\PasswordForward;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordSealer;
use Apacheborys\SymfonyKeycloakBridgeBundle\Migration\DbalPasswordForwardStore;
use Apacheborys\SymfonyKeycloakBridgeBundle\Migration\PasswordForwardSchemaListener;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\InMemoryLogger;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Migration\AppUser;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Migration\Doctrine;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\DateTimeImmutableType;
use Doctrine\DBAL\Types\IntegerType;
use Doctrine\DBAL\Types\StringType;
use Doctrine\DBAL\Types\TextType;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\ORM\Tools\ToolEvents;
use PHPUnit\Framework\TestCase;

/** keycloak-cluster TDD-010 §4.4: one sealed forward per Keycloak id, in the app's database. */
final class DbalPasswordForwardStoreTest extends TestCase
{
    private const string SECRET = 'a-secret-of-at-least-16-bytes';
    private const string USER = '0b8a5c8e-6f3e-4b7a-9d2c-1e5f7a9b3c4d';

    private Connection $connection;
    private DbalPasswordForwardStore $store;
    private InMemoryLogger $logger;

    protected function setUp(): void
    {
        $entityManager = Doctrine::entityManager();
        $this->connection = $entityManager->getConnection();
        $this->logger = new InMemoryLogger();
        $this->store = new DbalPasswordForwardStore(
            $this->connection,
            new PasswordSealer(self::SECRET),
            logger: $this->logger,
        );
        $entityManager->getEventManager()->addEventListener(
            ToolEvents::postGenerateSchema,
            new PasswordForwardSchemaListener($this->store),
        );
        $tool = new SchemaTool($entityManager);
        $tool->updateSchema([$entityManager->getClassMetadata(AppUser::class)]);
    }

    public function testTheSchemaListenerAddsTheTableOnce(): void
    {
        self::assertTrue($this->connection->createSchemaManager()->tablesExist(['keycloak_password_forwards']));
        $schema = new Schema();
        $this->store->configureSchema($schema);
        $this->store->configureSchema($schema);
        $table = $schema->getTable('keycloak_password_forwards');
        $columns = [];
        foreach ($table->getColumns() as $column) {
            $columns[$column->getName()] = [
                $column->getType()::class,
                $column->getLength(),
                $column->getDefault(),
            ];
        }
        self::assertSame([
            'id' => [StringType::class, 36, null],
            'realm' => [StringType::class, 255, null],
            'keycloak_id' => [StringType::class, 36, null],
            'password' => [TextType::class, null, null],
            'created_at' => [DateTimeImmutableType::class, null, null],
            'attempts' => [IntegerType::class, null, 0],
        ], $columns);
        self::assertSame(['id'], $table->getPrimaryKey()?->getColumns());
        self::assertTrue($table->getIndex('keycloak_password_forwards_keycloak_id')->isUnique());
        self::assertSame(['keycloak_id'], $table->getIndex('keycloak_password_forwards_keycloak_id')->getColumns());
        self::assertSame(['created_at'], $table->getIndex('keycloak_password_forwards_created_at')->getColumns());

        $other = new DbalPasswordForwardStore(
            Doctrine::entityManager()->getConnection(),
            new PasswordSealer(self::SECRET),
        );
        self::assertFalse($other->usesConnection($this->connection));
    }

    public function testAForwardIsKeptSealedAndComesBackOldestFirst(): void
    {
        $this->store->add(self::forward('b', self::USER, 'New-Secret-2', '@200'));
        $this->store->add(self::forward('a', '1e5f7a9b-3c4d-4b7a-9d2c-0b8a5c8e6f3e', 'New-Secret-1', '@100', 2));

        self::assertEquals(
            [
                self::forward('a', '1e5f7a9b-3c4d-4b7a-9d2c-0b8a5c8e6f3e', 'New-Secret-1', '@100', 2),
                self::forward('b', self::USER, 'New-Secret-2', '@200'),
            ],
            [...$this->store->due(10)],
        );
        self::assertCount(1, [...$this->store->due(1)]);
        $stored = $this->connection->fetchFirstColumn('SELECT password FROM keycloak_password_forwards');
        self::assertNotContains('New-Secret-1', $stored);
        self::assertIsString($stored[0]);
        self::assertStringStartsWith('v1:', $stored[0]);
    }

    public function testANewerForwardOfTheSameUserReplacesTheOlder(): void
    {
        $this->store->add(self::forward('old', self::USER, 'Old-Secret', '@100', 3));
        $this->store->add(self::forward('new', self::USER, 'New-Secret', '@200'));

        self::assertEquals([self::forward('new', self::USER, 'New-Secret', '@200')], [...$this->store->due(10)]);
    }

    public function testRemoveAndAttemptFailed(): void
    {
        $this->store->add(self::forward('a', self::USER, 'Secret', '@100'));
        $this->store->attemptFailed('a', 4);
        self::assertSame(4, [...$this->store->due(1)][0]->attempts);

        $this->store->remove('a');
        self::assertSame([], [...$this->store->due(10)]);
    }

    public function testAForwardThatCannotBeOpenedIsDeletedWithAWarning(): void
    {
        new DbalPasswordForwardStore($this->connection, new PasswordSealer('another-secret-16-bytes'))
            ->add(self::forward('a', self::USER, 'Secret', '@100'));
        $this->store->add(self::forward('b', '1e5f7a9b-3c4d-4b7a-9d2c-0b8a5c8e6f3e', 'Other', '@200'));

        self::assertSame(['b'], array_map(static fn(PasswordForward $f): string => $f->id, [...$this->store->due(10)]));
        self::assertSame(['b'], $this->connection->fetchFirstColumn('SELECT id FROM keycloak_password_forwards'));
        self::assertSame(['id' => 'a'], $this->logger->records[0]['context'] ?? null);
        self::assertStringContainsString('cannot be opened', $this->logger->records[0]['message'] ?? '');
    }

    private static function forward(
        string $id,
        string $user,
        string $password,
        string $at,
        int $attempts = 0,
    ): PasswordForward {
        return new PasswordForward($id, 'users', $user, $password, new DateTimeImmutable($at), $attempts);
    }
}
