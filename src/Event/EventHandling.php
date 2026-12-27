<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Event;

/** What KeycloakEventHandler did with an event. */
enum EventHandling: string
{
    /** Passed to the listeners (or the message bus) for the first time. */
    case Dispatched = 'dispatched';

    /** Already handled under this id: not dispatched again. */
    case Duplicate = 'duplicate';
}
