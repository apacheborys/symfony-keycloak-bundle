<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Event;

use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;

final class RecordingDispatcher implements EventDispatcherInterface
{
    /** @var list<object> */
    public array $events = [];

    public int $failures = 0;

    public function dispatch(object $event): object
    {
        if ($this->failures > 0) {
            --$this->failures;

            throw new RuntimeException('listener failed');
        }

        $this->events[] = $event;

        return $event;
    }
}
