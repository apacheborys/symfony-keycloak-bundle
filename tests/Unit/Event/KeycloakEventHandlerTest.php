<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\Event;

use Apacheborys\KeycloakPhpClient\Event\MalformedEnvelopeException;
use Apacheborys\KeycloakPhpClient\Event\UserCreated;
use Apacheborys\KeycloakPhpClient\Event\UserDeleted;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\EventHandling;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\KeycloakEventHandler;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Event\Envelopes;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Event\RecordingDispatcher;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class KeycloakEventHandlerTest extends TestCase
{
    public function testDispatchesTheTypedEventOnceAndDropsDuplicates(): void
    {
        $dispatcher = new RecordingDispatcher();
        $handler = new KeycloakEventHandler(new ArrayAdapter(), $dispatcher);

        self::assertSame(EventHandling::Dispatched, $handler->handleBody(Envelopes::body('e-1')));
        self::assertSame(EventHandling::Duplicate, $handler->handleBody(Envelopes::body('e-1')));
        self::assertSame(EventHandling::Dispatched, $handler->handleBody(Envelopes::body('e-2', 'user.deleted')));

        self::assertCount(2, $dispatcher->events);
        self::assertInstanceOf(UserCreated::class, $dispatcher->events[0]);
        self::assertSame('e-1', $dispatcher->events[0]->getId());
        self::assertInstanceOf(UserDeleted::class, $dispatcher->events[1]);
    }

    public function testTheSameIdInAnotherRealmIsAnotherEvent(): void
    {
        $dispatcher = new RecordingDispatcher();
        $handler = new KeycloakEventHandler(new ArrayAdapter(), $dispatcher);

        $handler->handleBody(Envelopes::body('e-1', realm: 'a'));
        $handler->handleBody(Envelopes::body('e-1', realm: 'b'));
        $handler->handleBody(Envelopes::body('bc', realm: 'a'));
        $handler->handleBody(Envelopes::body('c', realm: 'ab'));

        self::assertCount(4, $dispatcher->events);
    }

    public function testAnEventWhoseListenerFailedIsDispatchedAgain(): void
    {
        $dispatcher = new RecordingDispatcher();
        $dispatcher->failures = 1;
        $handler = new KeycloakEventHandler(new ArrayAdapter(), $dispatcher);

        try {
            $handler->handleBody(Envelopes::body());
            self::fail('expected the listener failure');
        } catch (RuntimeException) {
        }

        self::assertSame(EventHandling::Dispatched, $handler->handleBody(Envelopes::body()));
        self::assertCount(1, $dispatcher->events);
    }

    public function testRemembersIdsForTheConfiguredTime(): void
    {
        $pool = new ArrayAdapter();
        $handler = new KeycloakEventHandler($pool, new RecordingDispatcher(), null, 120);

        $handler->handleBody(Envelopes::body());

        $values = $pool->getValues();
        self::assertCount(1, $values);
        $key = (string) array_key_first($values);
        self::assertSame('keycloak_bridge.event.' . hash('sha256', "demo\0e-1"), $key);
        self::assertTrue($pool->getItem($key)->get());
        $expiry = new \ReflectionProperty(ArrayAdapter::class, 'expiries')->getValue($pool);
        self::assertIsArray($expiry);
        self::assertEqualsWithDelta(time() + 120, $expiry[$key], 2);
    }

    public function testUsesTheMessageBusInsteadOfTheDispatcherWhenGiven(): void
    {
        $dispatcher = new RecordingDispatcher();
        $bus = new class implements MessageBusInterface {
            /** @var list<object> */
            public array $messages = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->messages[] = $message;

                return new Envelope($message);
            }
        };
        $handler = new KeycloakEventHandler(new ArrayAdapter(), $dispatcher, $bus);

        $handler->handleBody(Envelopes::body());
        $handler->dispatch(new stdClass());

        self::assertCount(2, $bus->messages);
        self::assertInstanceOf(UserCreated::class, $bus->messages[0]);
        self::assertSame([], $dispatcher->events);
    }

    public function testWorksWithoutADispatcher(): void
    {
        $handler = new KeycloakEventHandler(new ArrayAdapter(), null);

        self::assertSame(EventHandling::Dispatched, $handler->handleBody(Envelopes::body()));
    }

    public function testRefusesWhatIsNotAnEnvelope(): void
    {
        $this->expectException(MalformedEnvelopeException::class);
        new KeycloakEventHandler(new ArrayAdapter(), new RecordingDispatcher())->handleBody('{"specversion":"1"}');
    }
}
