<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Event;

use Apacheborys\KeycloakBridgeCore\Events\JobLeaseInterface;
use Apacheborys\KeycloakBridgeCore\Events\JobLockInterface;
use Override;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/**
 * The core's job lock on symfony/lock (keycloak-cluster TDD-007 §4.1). A Symfony lock keeps its own key, so the lease
 * releases only itself; its store (`framework.lock`) must be shared by every host that runs the jobs.
 */
final readonly class SymfonyJobLock implements JobLockInterface
{
    public function __construct(private LockFactory $locks) {}

    #[Override]
    public function acquire(string $name, int $ttlSeconds): ?JobLeaseInterface
    {
        $lock = $this->locks->createLock($name, $ttlSeconds);

        return $lock->acquire() ? new readonly class ($lock) implements JobLeaseInterface {
            public function __construct(private LockInterface $lock) {}

            #[Override]
            public function release(): void
            {
                $this->lock->release();
            }
        } : null;
    }
}
