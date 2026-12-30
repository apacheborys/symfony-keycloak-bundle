<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\Command;

use Apacheborys\KeycloakBridgeCore\Events\CacheJobStatusStore;
use Apacheborys\KeycloakBridgeCore\Events\EventsReconciler;
use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakEventHandler;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakUserMissing;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakUserReconciled;
use Apacheborys\KeycloakBridgeCore\Events\LocalUserIteratorInterface;
use Apacheborys\KeycloakBridgeCore\Events\Psr14EventSink;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\GetUserByIdDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\SearchUsersDto;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUser;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakErrorContext;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakNotFoundException;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Apacheborys\SymfonyKeycloakBridgeBundle\Command\EventsReconcileCommand;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Event\RecordingDispatcher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class EventsReconcileCommandTest extends TestCase
{
    private RecordingDispatcher $dispatcher;

    /** @var list<SearchUsersDto> */
    private array $searches = [];

    public function testDispatchesEveryUserAcrossPages(): void
    {
        $users = [];
        for ($i = 0; $i < 250; ++$i) {
            $users[] = self::user(sprintf('00000000-0000-4000-8000-%012d', $i), 1_700_000_000_000 + $i);
        }

        $tester = $this->tester($users);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertCount(250, $this->dispatcher->events);
        self::assertInstanceOf(KeycloakUserReconciled::class, $this->dispatcher->events[0]);
        self::assertSame('demo', $this->dispatcher->events[0]->getRealm());
        $last = $this->dispatcher->events[149];
        self::assertInstanceOf(KeycloakUserReconciled::class, $last);
        self::assertSame('00000000-0000-4000-8000-000000000149', $last->getUser()->getKeycloakId());
        $offsets = array_map(static fn(SearchUsersDto $d): mixed => $d->getQueryParameters()['first'], $this->searches);
        self::assertSame([0, 100, 200], $offsets);
        self::assertSame('demo', $this->searches[0]->getRealm());
        self::assertStringContainsString(
            '250 users reconciled, 0 local users missing in Keycloak (no LocalUserIterator',
            $tester->getDisplay(),
        );
    }

    public function testLimitsToUsersCreatedSinceADate(): void
    {
        $tester = $this->tester([
            self::user('00000000-0000-4000-8000-000000000001', 1_700_000_000_000),
            self::user('00000000-0000-4000-8000-000000000002', 1_800_000_000_000),
            self::user('00000000-0000-4000-8000-000000000003', 1_735_689_600_000),
        ]);

        self::assertSame(Command::SUCCESS, $tester->execute(['--since' => '2025-01-01T00:00:00Z', '--realm' => 'x']));
        self::assertCount(2, $this->dispatcher->events);
        self::assertStringContainsString(' 2 users reconciled', $tester->getDisplay());
        self::assertSame('x', $this->searches[0]->getRealm());
    }

    public function testReportsLocalUsersThatKeycloakNoLongerHas(): void
    {
        $present = '00000000-0000-4000-8000-000000000001';
        $skippedByPaging = '00000000-0000-4000-8000-000000000002';
        $gone = '00000000-0000-4000-8000-000000000003';
        $ids = [$present, $skippedByPaging, $gone, 'f:ldap:jdoe'];
        $local = new readonly class ($ids) implements LocalUserIteratorInterface {
            /** @param list<string> $ids */
            public function __construct(private array $ids) {}

            public function keycloakUserIds(string $realm): iterable
            {
                return $this->ids;
            }
        };

        $tester = $this->tester(
            [self::user($present, 1)],
            [$skippedByPaging => self::user($skippedByPaging, 1)],
            $local,
        );

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        $missing = array_values(array_filter(
            $this->dispatcher->events,
            static fn(object $e): bool => $e instanceof KeycloakUserMissing,
        ));
        self::assertCount(1, $missing);
        self::assertSame($gone, $missing[0]->getUserId());
        self::assertSame('demo', $missing[0]->getRealm());
        self::assertStringContainsString('1 users reconciled, 1 local users missing', $tester->getDisplay());
    }

    public function testRefusesBadOptions(): void
    {
        $tester = $this->tester([]);

        self::assertSame(Command::FAILURE, $tester->execute(['--since' => 'not a date at all']));
        self::assertStringContainsString('--since: "not a date at all" is not a date.', $tester->getDisplay());
        self::assertSame(Command::INVALID, $tester->execute(['--realm' => '']));
        self::assertStringContainsString('--realm must be a name.', $tester->getDisplay());
    }

    /**
     * @param list<KeycloakUser> $users
     * @param array<string, KeycloakUser> $byId users found by id although the walk did not list them
     */
    private function tester(array $users, array $byId = [], ?LocalUserIteratorInterface $local = null): CommandTester
    {
        $this->dispatcher = new RecordingDispatcher();
        $keycloak = self::createStub(KeycloakHttpClientInterface::class);
        $keycloak->method('getUsers')->willReturnCallback(function (SearchUsersDto $dto) use ($users): array {
            $this->searches[] = $dto;
            $query = $dto->getQueryParameters();

            return array_slice($users, (int) $query['first'], (int) $query['max']);
        });
        $keycloak->method('getUserById')->willReturnCallback(static function (GetUserByIdDto $dto) use (
            $byId,
        ): KeycloakUser {
            return $byId[$dto->getUserId()->toString()]
                ?? throw new KeycloakNotFoundException(new KeycloakErrorContext('GET', '/users', 404));
        });

        return new CommandTester(new EventsReconcileCommand(
            new EventsReconciler(
                $keycloak,
                new KeycloakEventHandler(new ArrayAdapter(), new Psr14EventSink($this->dispatcher)),
                $local,
            ),
            'demo',
            new JobRunner(new CacheJobStatusStore(new ArrayAdapter())),
        ));
    }

    private static function user(string $id, int $createdMs): KeycloakUser
    {
        return KeycloakUser::fromArray(
            ['id' => $id, 'username' => 'user-' . substr($id, -3), 'createdTimestamp' => $createdMs],
        );
    }
}
