<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\Event;

use Apacheborys\KeycloakBridgeCore\Events\KeycloakUserMissing;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\MessengerEventSink;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * events.messenger_bus: the bundle 0.6 tested this inside KeycloakEventHandler, which moved to the core.
 */
final class MessengerEventSinkTest extends TestCase
{
    public function testSendsTheEventToTheBusAsItIs(): void
    {
        $bus = new class implements MessageBusInterface {
            /** @var list<object> */
            public array $sent = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->sent[] = $message;

                return new Envelope($message, $stamps);
            }
        };
        $event = new KeycloakUserMissing('demo', '8fb97efd-f1f8-4728-a8e7-84037d2bc688');

        new MessengerEventSink($bus)->dispatch($event);

        self::assertSame([$event], $bus->sent);
    }
}
