<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Event;

use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakBridgeCore\Events\JobStatusStoreInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;

/**
 * Builds the core's JobRunner with the app's lock factory when it has one (`framework.lock`), else without a lock.
 *
 * @internal
 */
final class JobRunnerFactory
{
    public static function create(
        JobStatusStoreInterface $status,
        ?LockFactory $locks,
        int $lockTtl,
        ?ClockInterface $clock = null,
        ?LoggerInterface $logger = null,
    ): JobRunner {
        return new JobRunner(
            $status,
            $locks === null ? null : new SymfonyJobLock($locks),
            $lockTtl,
            $clock,
            $logger ?? new NullLogger(),
        );
    }
}
