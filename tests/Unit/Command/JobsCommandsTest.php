<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\Command;

use Apacheborys\KeycloakBridgeCore\Events\CacheJobStatusStore;
use Apacheborys\KeycloakBridgeCore\Events\EventsCatchUp;
use Apacheborys\KeycloakBridgeCore\Events\EventsReconciler;
use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakEventHandler;
use Apacheborys\KeycloakBridgeCore\Events\Psr14EventSink;
use Apacheborys\KeycloakPhpClient\Event\KeycloakEventFeed;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakErrorContext;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakTransportException;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Apacheborys\SymfonyKeycloakBridgeBundle\Command\EventsCatchUpCommand;
use Apacheborys\SymfonyKeycloakBridgeBundle\Command\EventsReconcileCommand;
use Apacheborys\SymfonyKeycloakBridgeBundle\Command\EventsStatusCommand;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\JobRunnerFactory;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\SymfonyJobLock;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Event\InMemoryCursorStore;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Event\InMemoryEventStore;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Event\RecordingDispatcher;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * The commands on a schedule (keycloak-cluster TDD-007): the lock, the last run, keycloak:events:status.
 */
final class JobsCommandsTest extends TestCase
{
    private const int T = 1_798_279_200_000;

    private InMemoryEventStore $store;
    private CacheJobStatusStore $status;
    private LockFactory $locks;
    private RecordingDispatcher $dispatcher;

    protected function setUp(): void
    {
        $this->store = new InMemoryEventStore();
        $this->status = new CacheJobStatusStore(new ArrayAdapter());
        $this->locks = new LockFactory(new InMemoryStore());
        $this->dispatcher = new RecordingDispatcher();
    }

    public function testACatchUpIsRecordedAndTheStatusSaysSo(): void
    {
        $this->store->add('e1', self::T);
        $status = $this->statusCommand();

        self::assertSame(Command::FAILURE, $status->execute([]));
        self::assertStringContainsString('catch-up, realm demo: no successful run recorded.', $status->getDisplay());
        self::assertStringContainsString('STALE: no run succeeded within 30m.', $status->getDisplay());

        $run = $this->catchUp();
        self::assertSame(Command::SUCCESS, $run->execute(['--from-start' => true]));
        self::assertStringNotContainsString('No lock is configured', $run->getDisplay());

        self::assertSame(Command::SUCCESS, $status->execute([]));
        self::assertStringContainsString('(dispatched 1, duplicates 0, pages 1).', $status->getDisplay());
        self::assertStringContainsString('OK: a run succeeded within 30m.', $status->getDisplay());
        $lock = $this->locks->createLock('keycloak_bridge.lock.catch-up.' . hash('sha256', 'demo'));
        self::assertTrue($lock->acquire(), 'released after the run');
    }

    public function testAFailedStartIsRecordedAsAFailure(): void
    {
        self::assertSame(Command::FAILURE, $this->catchUp()->execute([]));

        $status = $this->statusCommand();
        self::assertSame(Command::FAILURE, $status->execute([]));
        self::assertStringContainsString('NoStartingPoint: No cursor is stored for realm demo.', $status->getDisplay());
    }

    public function testAnOlderKeycloakIsRecordedAsAFailure(): void
    {
        $this->store->failure = new KeycloakTransportException(new KeycloakErrorContext('GET', '/x', 400));

        $run = $this->catchUp();
        self::assertSame(Command::FAILURE, $run->execute(['--since' => 'now']));
        $display = (string) preg_replace('/\s+/', ' ', $run->getDisplay());
        self::assertMatchesRegularExpression(
            '/Use the full reconcile instead\. Run keycloak:events:reconcile instead\./',
            $display,
        );
        self::assertStringContainsString('EventFeedUnsupportedException', $this->statusDisplay([]));
    }

    public function testASecondRunWhileTheFirstHoldsTheLockIsSkipped(): void
    {
        $this->store->add('e1', self::T);
        $held = $this->locks->createLock('keycloak_bridge.lock.catch-up.' . hash('sha256', 'demo'));
        self::assertTrue($held->acquire());

        $run = $this->catchUp();
        self::assertSame(Command::SUCCESS, $run->execute(['--from-start' => true]));
        self::assertStringContainsString('Realm demo: another run holds the lock; skipped.', $run->getDisplay());
        self::assertSame([], $this->dispatcher->events);
    }

    public function testTheReconcileIsLockedAndRecorded(): void
    {
        $keycloak = self::createStub(KeycloakHttpClientInterface::class);
        $keycloak->method('getUsers')->willReturn([]);

        $run = $this->reconcile($keycloak);
        self::assertSame(Command::SUCCESS, $run->execute([]));
        self::assertStringContainsString('Realm demo: 0 users reconciled', $run->getDisplay());
        self::assertStringContainsString('(reconciled 0, missing 0).', $this->statusDisplay(['--job' => 'reconcile']));

        $held = $this->locks->createLock('keycloak_bridge.lock.reconcile.' . hash('sha256', 'demo'));
        self::assertTrue($held->acquire());
        self::assertSame(Command::SUCCESS, $run->execute([]));
        self::assertStringContainsString('Realm demo: another run holds the lock; skipped.', $run->getDisplay());
    }

    public function testWarnsWithoutALock(): void
    {
        $this->locks = new LockFactory(new InMemoryStore());
        $runner = new JobRunner($this->status);
        $keycloak = self::createStub(KeycloakHttpClientInterface::class);
        $keycloak->method('getUsers')->willReturn([]);

        $reconcile = $this->reconcile($keycloak, $runner);
        $reconcile->execute([]);
        self::assertStringContainsString(
            'No lock is configured: overlapping runs of reconcile are not kept apart.',
            (string) preg_replace('/\s+/', ' ', $reconcile->getDisplay()),
        );
        $catchUp = $this->catchUp($runner);
        $catchUp->execute(['--since' => 'now']);
        self::assertStringContainsString(
            'No lock is configured: overlapping runs of catch-up are not kept apart.',
            (string) preg_replace('/\s+/', ' ', $catchUp->getDisplay()),
        );
    }

    public function testTheStatusChecksItsOptions(): void
    {
        $status = $this->statusCommand();

        self::assertSame(Command::INVALID, $status->execute(['--job' => 'refresh']));
        self::assertStringContainsString('--job must be catch-up or reconcile.', $status->getDisplay());
        self::assertSame(Command::INVALID, $status->execute(['--max-age' => 'soon']));
        self::assertStringContainsString('"soon" is not a duration such as 90s, 30m, 2h or 7d.', $status->getDisplay());
        self::assertSame(Command::INVALID, $status->execute(['--realm' => '']));
        self::assertStringContainsString('--realm must be a name.', $status->getDisplay());
    }

    public function testTheStatusDefaultsToTheJobsRealmAndReadsTheRequestedOne(): void
    {
        $this->status->recordSuccess('catch-up', 'other', new DateTimeImmutable('-5 minutes'), ['pages' => 3]);
        $status = new CommandTester(new EventsStatusCommand($this->runner(), 'events-realm', 'users-realm'));

        $status->execute([]);
        self::assertStringContainsString('catch-up, realm events-realm:', $status->getDisplay());
        $status->execute(['--job' => 'reconcile']);
        self::assertStringContainsString('reconcile, realm users-realm:', $status->getDisplay());
        self::assertSame(Command::SUCCESS, $status->execute(['--realm' => 'other', '--max-age' => '600']));
        self::assertStringContainsString('(pages 3).', $status->getDisplay());
        self::assertSame(Command::FAILURE, $status->execute(['--realm' => 'other', '--max-age' => '1m']));
    }

    public function testTheLockAdapterHoldsAndReleases(): void
    {
        $lock = new SymfonyJobLock($this->locks);

        $lease = $lock->acquire('job', 60);
        self::assertNotNull($lease);
        self::assertNull($lock->acquire('job', 60), 'held');
        $lease->release();
        self::assertNotNull($lock->acquire('job', 60), 'released');
    }

    public function testTheFactoryBuildsARunnerWithOrWithoutALock(): void
    {
        self::assertTrue(JobRunnerFactory::create($this->status, $this->locks, 60)->hasLock());
        self::assertFalse(JobRunnerFactory::create($this->status, null, 60)->hasLock());
    }

    private function runner(): JobRunner
    {
        return JobRunnerFactory::create($this->status, $this->locks, 900);
    }

    private function catchUp(?JobRunner $runner = null): CommandTester
    {
        return new CommandTester(new EventsCatchUpCommand(
            new EventsCatchUp(
                new KeycloakEventFeed($this->store),
                new InMemoryCursorStore(),
                new KeycloakEventHandler(new ArrayAdapter(), new Psr14EventSink($this->dispatcher)),
            ),
            'demo',
            $runner ?? $this->runner(),
        ));
    }

    private function reconcile(KeycloakHttpClientInterface $keycloak, ?JobRunner $runner = null): CommandTester
    {
        return new CommandTester(new EventsReconcileCommand(
            new EventsReconciler(
                $keycloak,
                new KeycloakEventHandler(new ArrayAdapter(), new Psr14EventSink($this->dispatcher)),
            ),
            'demo',
            $runner ?? $this->runner(),
        ));
    }

    private function statusCommand(): CommandTester
    {
        return new CommandTester(new EventsStatusCommand($this->runner(), 'demo', 'demo'));
    }

    /**
     * @param array<string, string> $input
     */
    private function statusDisplay(array $input): string
    {
        $status = $this->statusCommand();
        $status->execute($input);

        return $status->getDisplay();
    }
}
