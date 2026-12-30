<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Integration;

use Apacheborys\KeycloakBridgeCore\Events\CacheJobStatusStore;
use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakBridgeCore\Events\JobStatusStoreInterface;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Kernel\EventsKernel;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * The catch-up and the reconcile on a schedule (keycloak-cluster TDD-007): the lock comes from framework.lock, the
 * last runs go to the cache, and keycloak:events:status reads them.
 */
final class JobsContainerTest extends TestCase
{
    private const array EVENTS = [
        'enabled' => true,
        'catch_up' => ['enabled' => true, 'client_id' => 'events-reader', 'client_secret' => 'reader-secret'],
    ];

    public function testTheFrameworksLockFactoryIsUsedWhenThereIsOne(): void
    {
        // Symfony 8 turns framework.lock on once symfony/lock is installed; Symfony 7.4 needs it set.
        $kernel = new EventsKernel(self::EVENTS);
        $kernel->boot();

        self::assertSame(
            $this->testContainer($kernel)->has('lock.factory'),
            $this->runner($kernel)->hasLock(),
        );
        $kernel->shutdown();
    }

    public function testWithoutFrameworkLockTheRunnerHasNoLockAndTheCommandsSaySo(): void
    {
        $kernel = new EventsKernel(self::EVENTS, lock: false);
        $kernel->boot();

        self::assertFalse($this->runner($kernel)->hasLock());
        $application = new Application($kernel);
        self::assertTrue($application->has('keycloak:events:status'));

        $status = new CommandTester($application->find('keycloak:events:status'));
        self::assertSame(1, $status->execute([]));
        self::assertStringContainsString('catch-up, realm demo: no successful run recorded.', $status->getDisplay());
        $kernel->shutdown();
    }

    public function testFrameworkLockKeepsRunsApart(): void
    {
        $kernel = new EventsKernel(self::EVENTS, lock: 'flock');
        $kernel->boot();
        $runner = $this->runner($kernel);
        self::assertTrue($runner->hasLock());

        $locks = $this->testContainer($kernel)->get('lock.factory');
        self::assertInstanceOf(LockFactory::class, $locks);
        $held = $locks->createLock('keycloak_bridge.lock.reconcile.' . hash('sha256', 'demo'));
        self::assertTrue($held->acquire());

        $called = false;
        $run = $runner->run(JobRunner::RECONCILE, 'demo', static function () use (&$called): array {
            $called = true;

            return [];
        });

        self::assertFalse($run->ran);
        self::assertFalse($called);
        $held->release();
        self::assertTrue($runner->run(JobRunner::RECONCILE, 'demo', static fn(): array => ['reconciled' => 2])->ran);
        $kernel->shutdown();
    }

    public function testTheStatusReadsTheJobsRealmsAndTheLastRuns(): void
    {
        $kernel = new EventsKernel([
            ...self::EVENTS,
            'catch_up' => [...self::EVENTS['catch_up'], 'realm' => 'events-realm'],
            'reconcile' => ['realm' => 'users-realm'],
        ]);
        $kernel->boot();
        $store = $this->testContainer($kernel)->get(JobStatusStoreInterface::class);
        self::assertInstanceOf(CacheJobStatusStore::class, $store);
        $store->recordSuccess('reconcile', 'users-realm', new DateTimeImmutable('-1 minute'), ['reconciled' => 4]);
        $application = new Application($kernel);

        $catchUp = new CommandTester($application->find('keycloak:events:status'));
        self::assertSame(1, $catchUp->execute([]));
        self::assertStringContainsString('catch-up, realm events-realm:', $catchUp->getDisplay());

        $reconcile = new CommandTester($application->find('keycloak:events:status'));
        self::assertSame(0, $reconcile->execute(['--job' => 'reconcile']));
        self::assertStringContainsString('reconcile, realm users-realm: last success ', $reconcile->getDisplay());
        self::assertStringContainsString('(reconciled 4).', $reconcile->getDisplay());
        $kernel->shutdown();
    }

    public function testTheAppsLockFactoryAndStatusStoreAndTtlAreUsed(): void
    {
        $kernel = new EventsKernel(
            [...self::EVENTS, 'lock_factory' => 'lock.factory', 'lock_ttl' => 60, 'status_pool' => 'cache.app'],
            lock: 'flock',
        );
        $kernel->boot();

        self::assertTrue($this->runner($kernel)->hasLock());
        $kernel->shutdown();
    }

    private function testContainer(EventsKernel $kernel): ContainerInterface
    {
        $container = $kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);

        return $container;
    }

    private function runner(EventsKernel $kernel): JobRunner
    {
        $runner = $this->testContainer($kernel)->get(JobRunner::class);
        self::assertInstanceOf(JobRunner::class, $runner);

        return $runner;
    }
}
