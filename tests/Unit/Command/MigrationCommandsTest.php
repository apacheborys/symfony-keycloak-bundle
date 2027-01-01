<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\Command;

use Apacheborys\KeycloakBridgeCore\Events\CacheJobStatusStore;
use Apacheborys\KeycloakBridgeCore\Events\JobLeaseInterface;
use Apacheborys\KeycloakBridgeCore\Events\JobLockInterface;
use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakBridgeCore\Migration\LegacyCredentialReport;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForward;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForwarder;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForwardStoreInterface;
use Apacheborys\KeycloakBridgeCore\Migration\Retry;
use Apacheborys\KeycloakBridgeCore\Migration\UserMigrator;
use Apacheborys\KeycloakPhpClient\DTO\Realm\UserProfile\UserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\SetUserPasswordDto;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUser;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserCredential;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakErrorContext;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakServerException;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceInterface;
use Apacheborys\SymfonyKeycloakBridgeBundle\Command\MigrationPreflightCommand;
use Apacheborys\SymfonyKeycloakBridgeBundle\Command\PasswordsForwardCommand;
use Apacheborys\SymfonyKeycloakBridgeBundle\Command\UsersLegacyReportCommand;
use Apacheborys\SymfonyKeycloakBridgeBundle\Command\UsersMigrateCommand;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Migration\AppUser;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Migration\ArrayMigrationSource;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Migration\Doctrine;
use DateTimeImmutable;
use Override;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** keycloak-cluster TDD-010 §4.2, §4.4–4.6: the commands over the core's services. */
final class MigrationCommandsTest extends TestCase
{
    private const string KEYCLOAK_ID = '0b8a5c8e-6f3e-4b7a-9d2c-1e5f7a9b3c4d';

    private ArrayMigrationSource $source;

    /** @var list<KeycloakUser> what the lookup by the local id finds */
    private array $matches = [];

    private bool $lockHeld = false;

    protected function setUp(): void
    {
        $this->source = new ArrayMigrationSource();
        $this->source->add(new AppUser(1));
        $this->source->add(new AppUser(2));
    }

    public function testADryRunReportsEachUserAndExitsZero(): void
    {
        $report = sys_get_temp_dir() . '/migrate-' . bin2hex(random_bytes(4)) . '.jsonl';
        $tester = $this->migrate();

        $exit = $tester->execute(['--dry-run' => true, '--batch' => '1', '--report' => $report]);

        self::assertSame(Command::SUCCESS, $exit);
        $display = $tester->getDisplay();
        self::assertStringContainsString(AppUser::class . ' (dry run):', $display);
        self::assertStringContainsString("\n  1 of 2", $display);
        self::assertStringContainsString("\n  2 of 2", $display);
        self::assertStringContainsString('would-create 2', $display);
        self::assertStringContainsString('No lock is configured', $display);
        $lines = file($report, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);
        self::assertCount(2, $lines);
        self::assertStringContainsString('"would-create"', $lines[0]);
        unlink($report);
    }

    public function testTheDefaultsAndTheCursor(): void
    {
        $tester = $this->migrate();

        self::assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true, '--after' => '1']));
        self::assertSame([['1', 100]], $this->source->reads, 'after key 1, in batches of 100');
        self::assertStringContainsString("\n  would-create 1", $tester->getDisplay());

        $this->source->reads = [];
        self::assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true, '--after' => '']));
        self::assertSame([[null, 100]], $this->source->reads, 'an empty --after is none');
    }

    public function testAConflictExitsOne(): void
    {
        $this->matches = [self::keycloakUser(), self::keycloakUser('1e5f7a9b-3c4d-4b7a-9d2c-0b8a5c8e6f3e')];

        $tester = $this->migrate();

        self::assertSame(Command::FAILURE, $tester->execute(['--class' => [AppUser::class], '--limit' => '1']));
        self::assertStringContainsString(AppUser::class . ":\n", $tester->getDisplay());
        self::assertStringContainsString("\n  conflict 1", $tester->getDisplay());
    }

    public function testABusyRunExitsOne(): void
    {
        $this->lockHeld = true;

        $tester = $this->migrate(lock: true);

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('Another migration of the class is running: skipped.', $tester->getDisplay());
        self::assertStringNotContainsString('No lock is configured', $tester->getDisplay());
    }

    public function testBadOptionsAreRefused(): void
    {
        foreach ([
            [
                ['--concurrency' => '4'],
                '--concurrency: only 1. More needs an asynchronous HTTP client, which the Keycloak client does not',
            ],
            [['--batch' => '0'], '--batch must be a positive whole number.'],
            [['--batch' => "5\n"], '--batch must be a positive whole number.'],
            [['--limit' => 'ten'], '--limit must be a positive whole number.'],
            [['--batch' => '5000'], 'batch'],
            [['--class' => ['App\Unknown']], 'No user entity is configured for App\Unknown.'],
        ] as [$input, $message]) {
            $tester = $this->migrate();
            self::assertSame(Command::INVALID, $tester->execute($input), $message);
            self::assertStringContainsString($message, preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '');
        }

        $tester = $this->migrate();
        self::assertSame(Command::FAILURE, $tester->execute(['--report' => '/nonexistent/dir/r.csv']));
        self::assertStringContainsString('cannot be written', $tester->getDisplay());
    }

    public function testTheLegacyReportListsAndExitsOneWhileALegacyHashIsLeft(): void
    {
        $this->source->add(new AppUser(3, null, self::KEYCLOAK_ID));
        $keycloak = self::createStub(KeycloakHttpClientInterface::class);
        $keycloak->method('getUserCredentials')->willReturn([KeycloakUserCredential::fromArray([
            'id' => 'c',
            'type' => 'password',
            'credentialData' => '{"algorithm":"php-bcrypt"}',
        ])]);
        $tester = new CommandTester(new UsersLegacyReportCommand(
            new LegacyCredentialReport($keycloak, $this->source, static fn(): string => 'users'),
            Doctrine::entities(),
        ));

        self::assertSame(Command::FAILURE, $tester->execute(['--list' => true]));
        $display = $tester->getDisplay();
        self::assertStringContainsString(AppUser::class . ":\n  3 " . self::KEYCLOAK_ID . ' php-bcrypt', $display);
        self::assertStringContainsString("\n  users 1, done 0, legacy 1", $display);
        self::assertStringContainsString("\n  php-bcrypt: 1", $display);

        $keycloak = self::createStub(KeycloakHttpClientInterface::class);
        $keycloak->method('getUserCredentials')->willReturn([]);
        $tester = new CommandTester(new UsersLegacyReportCommand(
            new LegacyCredentialReport($keycloak, $this->source, static fn(): string => 'users'),
            Doctrine::entities(),
        ));
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringNotContainsString(self::KEYCLOAK_ID, $tester->getDisplay());
        self::assertSame([null, 100], $this->source->reads[count($this->source->reads) - 1] ?? null);
        self::assertSame(Command::INVALID, $tester->execute(['--batch' => 'x', '--class' => [AppUser::class]]));
        self::assertStringContainsString('--batch must be a positive whole number.', $tester->getDisplay());
    }

    public function testThePreflightPrintsItsChecks(): void
    {
        $keycloak = self::createStub(KeycloakHttpClientInterface::class);
        $keycloak->method('getUsers')->willReturn([]);
        $keycloak->method('getUserProfile')->willReturn(UserProfileDto::fromArray([
            'attributes' => [['name' => 'external-user-id']],
        ]));
        $tester = new CommandTester(new MigrationPreflightCommand($keycloak, $this->migrator(), Doctrine::entities()));

        $exit = $tester->execute(['--batch' => '5000', '--class' => [AppUser::class]]);

        $display = $tester->getDisplay();
        self::assertStringContainsString(AppUser::class . ":\n  [ok] keycloak: realm users answers", $display);
        self::assertStringContainsString("\n  [ok] dry-run: first batch: would-create 2", $display);
        self::assertSame([[null, 1000]], $this->source->reads, 'a batch above 1000 is cut to 1000');
        self::assertStringContainsString(
            "Check by hand: the legacy-hash provider and its self-test, and the realm's duplicate emails and "
            . 'brute-force settings.',
            preg_replace('/\s+/', ' ', $display) ?? '',
        );
        self::assertStringContainsString('[ok] local-id-attribute: external-user-id is declared', $display);
        self::assertSame(Command::SUCCESS, $exit);
        self::assertSame(Command::INVALID, $tester->execute(['--batch' => '-1']));
        self::assertStringContainsString('--batch must be a positive whole number.', $tester->getDisplay());

        $keycloak = self::createStub(KeycloakHttpClientInterface::class);
        $keycloak->method('getUsers')->willReturn([]);
        $keycloak->method('getUserProfile')->willReturn(UserProfileDto::fromArray(['attributes' => []]));
        $tester = new CommandTester(new MigrationPreflightCommand($keycloak, $this->migrator(), Doctrine::entities()));
        $this->source->reads = [];
        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertSame([[null, 100]], $this->source->reads, 'a dry run of 100 by default');
    }

    public function testTheForwardSendsAndExitsOneWhenAPasswordIsRefused(): void
    {
        $store = new class implements PasswordForwardStoreInterface {
            /** @var array<string, PasswordForward> */
            public array $forwards = [];

            #[Override]
            public function add(PasswordForward $forward): void
            {
                $this->forwards[$forward->id] = $forward;
            }

            #[Override]
            public function due(int $limit): iterable
            {
                return array_slice(array_values($this->forwards), 0, $limit);
            }

            #[Override]
            public function remove(string $id): void
            {
                unset($this->forwards[$id]);
            }

            #[Override]
            public function attemptFailed(string $id, int $attempts): void {}
        };
        $store->add(new PasswordForward('a', 'users', self::KEYCLOAK_ID, 'Secret-1', new DateTimeImmutable()));
        $store->add(new PasswordForward('b', 'users', 'not-a-uuid', 'Secret-2', new DateTimeImmutable()));
        $keycloak = self::createStub(KeycloakHttpClientInterface::class);
        $keycloak->method('setPassword')->willReturnCallback(static function (SetUserPasswordDto $dto): void {
            if ($dto->getPassword() === 'Down') {
                throw new KeycloakServerException(new KeycloakErrorContext('PUT', 'http://keycloak.test', 503));
            }
        });
        $forwarder = new PasswordForwarder($keycloak, $store, static fn(): string => 'users');

        $tester = new CommandTester(new PasswordsForwardCommand($forwarder, $this->runner(false)));
        self::assertSame(Command::FAILURE, $tester->execute(['--limit' => '10']));
        self::assertStringContainsString('sent 1, gone 0, rejected 1', $tester->getDisplay());
        self::assertStringContainsString('No lock is configured', $tester->getDisplay());
        self::assertSame([], $store->forwards);

        $store->add(new PasswordForward('c', 'users', self::KEYCLOAK_ID, 'Down', new DateTimeImmutable(), 4));
        self::assertSame(Command::FAILURE, $tester->execute([]), 'a password given up');
        self::assertStringContainsString('given_up 1', $tester->getDisplay());

        for ($i = 0; $i < 101; ++$i) {
            $store->add(new PasswordForward('d' . $i, 'users', self::KEYCLOAK_ID, 'Ok', new DateTimeImmutable()));
        }
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('sent 1, ', $tester->getDisplay());
        self::assertStringContainsString('superseded 99', $tester->getDisplay(), 'at most 100 by default');
        self::assertCount(1, $store->forwards);
        self::assertSame(Command::INVALID, $tester->execute(['--limit' => '0']));
        self::assertStringContainsString('--limit must be a positive whole number.', $tester->getDisplay());

        $this->lockHeld = true;
        $busy = new CommandTester(new PasswordsForwardCommand($forwarder, $this->runner(true)));
        self::assertSame(Command::SUCCESS, $busy->execute([]));
        self::assertStringContainsString('Another run holds the lock; skipped.', $busy->getDisplay());
        self::assertStringNotContainsString('sent', $busy->getDisplay());
        self::assertStringNotContainsString('No lock is configured', $busy->getDisplay());
    }

    private function migrate(bool $lock = false): CommandTester
    {
        return new CommandTester(new UsersMigrateCommand(
            $this->migrator($lock),
            Doctrine::entities(),
            $this->runner($lock),
        ));
    }

    private function migrator(bool $lock = false): UserMigrator
    {
        $keycloak = self::createStub(KeycloakServiceInterface::class);
        $keycloak->method('findUsersByLocalId')->willReturnCallback(fn(): array => $this->matches);

        return new UserMigrator(
            $keycloak,
            $this->source,
            $this->runner($lock),
            new Retry(1, 0, 0, static function (): void {}),
        );
    }

    private function runner(bool $lock): JobRunner
    {
        $jobLock = null;
        if ($lock) {
            $jobLock = self::createStub(JobLockInterface::class);
            $jobLock->method('acquire')->willReturnCallback(
                fn(): ?JobLeaseInterface => $this->lockHeld ? null : self::createStub(JobLeaseInterface::class),
            );
        }

        return new JobRunner(new CacheJobStatusStore(new ArrayAdapter()), $jobLock);
    }

    private static function keycloakUser(string $id = self::KEYCLOAK_ID): KeycloakUser
    {
        return KeycloakUser::fromArray(['id' => $id, 'username' => 'user1', 'createdTimestamp' => 0]);
    }
}
