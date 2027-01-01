<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Integration\Migration;

use Apacheborys\KeycloakBridgeCore\Migration\MigrationCandidate;
use Apacheborys\SymfonyKeycloakBridgeBundle\Migration\DoctrineLocalPasswordHashes;
use Apacheborys\SymfonyKeycloakBridgeBundle\Migration\DoctrineMigrationUserSource;
use Apacheborys\SymfonyKeycloakBridgeBundle\Password\PasswordHashExporter;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Migration\AppUser;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Migration\Doctrine;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Migration\StrictAppUser;
use Doctrine\ORM\EntityManager;
use LogicException;
use PHPUnit\Framework\TestCase;

/** keycloak-cluster TDD-010 §4.2: the app's users as the migration reads and writes them. */
final class DoctrineMigrationUserSourceTest extends TestCase
{
    private const string KEYCLOAK_ID = '0b8a5c8e-6f3e-4b7a-9d2c-1e5f7a9b3c4d';

    private EntityManager $entityManager;
    private string $hash;

    protected function setUp(): void
    {
        $this->entityManager = Doctrine::entityManager();
        $this->hash = password_hash('Secret-1', PASSWORD_BCRYPT, ['cost' => 4]);
    }

    public function testPendingUsersComeInKeyOrderAfterTheCursor(): void
    {
        $this->persist(
            new AppUser(3, $this->hash),
            new AppUser(1, $this->hash),
            new AppUser(2, null),
            new AppUser(4, $this->hash, self::KEYCLOAK_ID),
            new AppUser(10, $this->hash),
        );
        $source = $this->source();

        $first = array_values([...$source->pending(AppUser::class, null, 2)]);
        $next = array_values([...$source->pending(AppUser::class, '2', 5)]);

        self::assertSame(['1', '2'], self::keys($first));
        self::assertSame(['3', '10'], self::keys($next), 'an integer key compares as a number');
        self::assertSame($this->hash, $first[0]->password?->getHashedPassword());
        self::assertNull($first[1]->password);
        self::assertStringContainsString('the user has no password hash', (string) $first[1]->noPasswordReason);
        self::assertSame(4, $source->countPending(AppUser::class));
        self::assertSame(['4'], self::keys(array_values([...$source->migrated(AppUser::class, null, 10)])));
        self::assertSame([], [...$source->migrated(AppUser::class, '4', 10)]);
    }

    public function testEachBatchStartsWithAnEmptyEntityManager(): void
    {
        $this->persist(new AppUser(1, $this->hash), new AppUser(2, $this->hash));
        $source = $this->source();

        $first = [...$source->pending(AppUser::class, null, 1)][0]->user;
        self::assertTrue($this->entityManager->contains($first));
        [...$source->pending(AppUser::class, '1', 1)];

        self::assertFalse($this->entityManager->contains($first));
    }

    public function testTheIdIsWrittenOnlyIfTheHashIsUnchanged(): void
    {
        $this->persist(new AppUser(1, $this->hash), new AppUser(2, $this->hash), new AppUser(3, null));
        $source = $this->source();
        [$one, $two, $three] = [...$source->pending(AppUser::class, null, 10)];
        $this->entityManager->getConnection()->update('app_users', ['password' => 'changed'], ['id' => 2]);

        self::assertTrue($source->markMigrated($one, self::KEYCLOAK_ID));
        self::assertFalse($source->markMigrated($two, self::KEYCLOAK_ID), 'the app changed the password');
        self::assertTrue($source->markMigrated($three, self::KEYCLOAK_ID), 'no hash then, none now');
        self::assertSame(
            [self::KEYCLOAK_ID, null, self::KEYCLOAK_ID],
            $this->entityManager->getConnection()->fetchFirstColumn('SELECT keycloak_id FROM app_users ORDER BY id'),
        );
    }

    public function testAUserWithoutAHashMatchesAnEmptyColumnToo(): void
    {
        $this->persist(new AppUser(1, ''), new AppUser(2, null));
        $source = $this->source();
        [$one, $two] = [...$source->pending(AppUser::class, null, 2)];
        $this->entityManager->getConnection()->update('app_users', ['password' => $this->hash], ['id' => 2]);

        self::assertTrue($source->markMigrated($one, self::KEYCLOAK_ID));
        self::assertFalse($source->markMigrated($two, self::KEYCLOAK_ID), 'the app has set a password since');
    }

    public function testAnUnmappedFieldIsNamed(): void
    {
        $source = $this->source(['keycloak_id_field' => 'kcId', 'password_field' => 'password']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs(
            AppUser::class . ' has no mapped field "kcId": set keycloak_id_field and password_field of the user '
            . 'entity.',
        );
        $source->countPending(AppUser::class);
    }

    public function testAUserWithoutThePasswordInterfaceIsCreatedWithoutAHash(): void
    {
        $this->persist(new StrictAppUser('a', 'x'));
        $source = new DoctrineMigrationUserSource(
            $this->entityManager,
            new PasswordHashExporter(),
            Doctrine::entities(
                [StrictAppUser::class => ['keycloak_id_field' => 'kcId', 'password_field' => 'hash']],
                strict: true,
            ),
        );

        $candidate = [...$source->pending(StrictAppUser::class, null, 1)][0];

        self::assertSame('a', $candidate->key);
        self::assertNull($candidate->password);
        self::assertStringContainsString('PasswordAuthenticatedUserInterface', (string) $candidate->noPasswordReason);
        self::assertTrue($source->markMigrated($candidate, self::KEYCLOAK_ID), 'the column is compared as read');
    }

    public function testForgetEmptiesTheHashOfTheUserInEveryEntity(): void
    {
        $this->persist(
            new AppUser(1, $this->hash, self::KEYCLOAK_ID),
            new AppUser(2, $this->hash, 'other'),
            new StrictAppUser('a', $this->hash, self::KEYCLOAK_ID),
            new StrictAppUser('b', $this->hash, 'staff-only'),
        );
        // PlainUser, configured but not a Doctrine entity, is left out (keycloak-cluster TASK-096).
        $hashes = new DoctrineLocalPasswordHashes($this->entityManager, Doctrine::entities(
            [StrictAppUser::class => ['keycloak_id_field' => 'kcId', 'password_field' => 'hash']],
            strict: true,
            plain: true,
        ));

        self::assertTrue($hashes->forget(self::KEYCLOAK_ID));
        self::assertFalse($hashes->forget('unknown'));
        self::assertTrue($hashes->forget('staff-only'), 'one row in the last entity is enough');
        self::assertTrue($hashes->forget('other'), 'one row in the first entity is enough');
        $connection = $this->entityManager->getConnection();
        self::assertSame([null, null], $connection->fetchFirstColumn('SELECT password FROM app_users ORDER BY id'));
        self::assertSame(
            ['', ''],
            $connection->fetchFirstColumn('SELECT hash FROM strict_users ORDER BY uuid'),
            'not nullable',
        );
    }

    /**
     * @param array{keycloak_id_field: string, password_field: string}|null $fields
     */
    private function source(?array $fields = null): DoctrineMigrationUserSource
    {
        return new DoctrineMigrationUserSource(
            $this->entityManager,
            new PasswordHashExporter([AppUser::class => ['algorithm' => 'bcrypt']]),
            Doctrine::entities($fields === null ? [] : [AppUser::class => $fields]),
        );
    }

    private function persist(object ...$users): void
    {
        foreach ($users as $user) {
            $this->entityManager->persist($user);
        }

        $this->entityManager->flush();
        $this->entityManager->clear();
    }

    /**
     * @param list<MigrationCandidate> $candidates
     *
     * @return list<string>
     */
    private static function keys(array $candidates): array
    {
        return array_map(static fn(MigrationCandidate $c): string => $c->key, $candidates);
    }
}
