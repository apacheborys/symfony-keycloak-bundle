<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\Command;

use Apacheborys\KeycloakBridgeCore\Events\CacheJobStatusStore;
use Apacheborys\KeycloakBridgeCore\Events\EventsCatchUp;
use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakEventHandler;
use Apacheborys\KeycloakBridgeCore\Events\Psr14EventSink;
use Apacheborys\KeycloakPhpClient\Event\EventFeedCursor;
use Apacheborys\KeycloakPhpClient\Event\KeycloakEventFeed;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakErrorContext;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakTransportException;
use Apacheborys\SymfonyKeycloakBridgeBundle\Command\EventsCatchUpCommand;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Event\Envelopes;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Event\InMemoryCursorStore;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Event\InMemoryEventStore;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Event\RecordingDispatcher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class EventsCatchUpCommandTest extends TestCase
{
    private const int T = 1_798_279_200_000;

    private InMemoryEventStore $store;
    private InMemoryCursorStore $cursors;
    private RecordingDispatcher $dispatcher;
    private KeycloakEventHandler $handler;

    protected function setUp(): void
    {
        $this->store = new InMemoryEventStore();
        $this->cursors = new InMemoryCursorStore();
        $this->dispatcher = new RecordingDispatcher();
        $this->handler = new KeycloakEventHandler(new ArrayAdapter(), new Psr14EventSink($this->dispatcher));
    }

    public function testAsksForAStartingPointWhenNoCursorIsStored(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute([]));
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertIsString($display);
        self::assertMatchesRegularExpression(
            '/No cursor is stored for realm demo\..*its store was emptied: run keycloak:events:reconcile too\./',
            $display,
        );
        self::assertSame(0, $this->cursors->saves);
    }

    public function testReadsFromTheStartDispatchesAndStoresTheCursor(): void
    {
        $this->store->add('e1', self::T);
        $this->store->add('e2', self::T + 10);
        $this->store->add('login', self::T + 20, 'LOGIN');
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute(['--from-start' => true]));
        self::assertStringContainsString('Realm demo: 2 dispatched, 0 duplicates', $tester->getDisplay());
        self::assertCount(2, $this->dispatcher->events);
        self::assertSame(self::T + 20, $this->cursors->cursors['demo']->getTimeMs());

        // Next run: nothing new.
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('0 dispatched, 0 duplicates', $tester->getDisplay());
    }

    public function testDropsEventsAlreadyReceivedByPush(): void
    {
        $this->handler->handleBody(Envelopes::body('e1'));
        $this->store->add('e1', self::T);
        $this->store->add('e2', self::T + 10);
        $this->cursors->cursors['demo'] = EventFeedCursor::fromTheStart();

        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('1 dispatched, 1 duplicates', $tester->getDisplay());
    }

    public function testStartsAtTheGivenTime(): void
    {
        $this->store->add('old', self::T - 1_000);
        $this->store->add('new', self::T + 120_000);
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute(['--since' => '2026-12-26T10:01:00Z']));
        self::assertCount(1, $this->dispatcher->events);
        self::assertStringContainsString('cursor at 2026-12-26T10:02:00+00:00', $tester->getDisplay());
    }

    public function testReadsAllPagesUnlessToldToStop(): void
    {
        // A read stops once it has 500 new events, at the end of a Keycloak page (100).
        for ($i = 0; $i < 2_500; ++$i) {
            $this->store->add('e' . $i, self::T + $i);
        }

        $this->cursors->cursors['demo'] = EventFeedCursor::fromTheStart();
        $feed = new KeycloakEventFeed($this->store, 0);

        self::assertSame(Command::SUCCESS, $this->tester($feed)->execute(['--max-pages' => '1']));
        self::assertSame(1, $this->cursors->saves);
        self::assertCount(500, $this->dispatcher->events);

        self::assertSame(Command::SUCCESS, $this->tester($feed)->execute(['--max-pages' => '2']));
        self::assertSame(3, $this->cursors->saves);
        self::assertGreaterThanOrEqual(1_500, count($this->dispatcher->events));
        self::assertLessThan(2_500, count($this->dispatcher->events));

        self::assertSame(Command::SUCCESS, $this->tester($feed)->execute([]));
        self::assertCount(2_500, $this->dispatcher->events);
        self::assertGreaterThan(4, $this->cursors->saves);
    }

    public function testAStoredCursorWinsOverSince(): void
    {
        $this->store->add('e1', self::T);
        $this->cursors->cursors['demo'] = EventFeedCursor::fromTheStart();

        self::assertSame(Command::SUCCESS, $this->tester()->execute(['--since' => 'now']));
        self::assertCount(1, $this->dispatcher->events);
    }

    public function testUsesTheRealmOption(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute(['--realm' => 'other', '--since' => 'now']));
        self::assertArrayHasKey('other', $this->cursors->cursors);
    }

    public function testRefusesBadOptions(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['--since' => 'not a date at all']));
        self::assertStringContainsString('is not a date', $tester->getDisplay());
        self::assertSame(Command::INVALID, $tester->execute(['--max-pages' => 'x', '--since' => 'now']));
        self::assertStringContainsString('--max-pages a whole number', $tester->getDisplay());
        self::assertSame(Command::INVALID, $tester->execute(['--realm' => '', '--since' => 'now']));
    }

    public function testPointsToTheReconcileOnAnOlderKeycloak(): void
    {
        $this->store->failure = new KeycloakTransportException(new KeycloakErrorContext('GET', '/x', 400));
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['--since' => 'now']));
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertIsString($display);
        self::assertMatchesRegularExpression('/stored event feed.*Run keycloak:events:reconcile instead\./', $display);
    }

    private function tester(?KeycloakEventFeed $feed = null): CommandTester
    {
        return new CommandTester(new EventsCatchUpCommand(
            new EventsCatchUp($feed ?? new KeycloakEventFeed($this->store), $this->cursors, $this->handler),
            'demo',
            new JobRunner(new CacheJobStatusStore(new ArrayAdapter())),
        ));
    }
}
