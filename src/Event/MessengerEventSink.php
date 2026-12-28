<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Event;

use Apacheborys\KeycloakBridgeCore\Events\EventSinkInterface;
use Override;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Sends Keycloak events to a Messenger bus (events.messenger_bus), so handlers can run asynchronously.
 */
final readonly class MessengerEventSink implements EventSinkInterface
{
    public function __construct(private MessageBusInterface $bus) {}

    #[Override]
    public function dispatch(object $event): void
    {
        $this->bus->dispatch($event);
    }
}
