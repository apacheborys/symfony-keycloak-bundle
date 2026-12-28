<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\Event;

use Apacheborys\KeycloakBridgeCore\Events\KeycloakUserMissing;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\EventDispatcherSink;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Found by the stand (TASK-071): its reconcile listener, written for 0.6, listens to the old class name.
 */
final class EventDispatcherSinkTest extends TestCase
{
    private const string OLD_MISSING = \Apacheborys\SymfonyKeycloakBridgeBundle\Event\KeycloakUserMissing::class;

    /** @var list<string> */
    private array $deprecations = [];

    public function testAListenerOnTheOldNameIsCalledOnceWithADeprecation(): void
    {
        $dispatcher = new EventDispatcher();
        $calls = [];
        $dispatcher->addListener(self::OLD_MISSING, static function (object $event) use (&$calls): void {
            $calls[] = ['old', $event];
        });
        $dispatcher->addListener(KeycloakUserMissing::class, static function (object $event) use (&$calls): void {
            $calls[] = ['new', $event];
        });
        $event = new KeycloakUserMissing('demo', '8fb97efd-f1f8-4728-a8e7-84037d2bc688');

        $this->capturingDeprecations(static fn() => new EventDispatcherSink($dispatcher)->dispatch($event));

        self::assertSame([['new', $event], ['old', $event]], $calls);
        self::assertSame([
            'Since apacheborys/symfony-keycloak-bundle 0.7: Listening to "' . self::OLD_MISSING . '" is deprecated, '
            . 'listen to "' . KeycloakUserMissing::class . '" (keycloak-bridge-core). It stops working in 0.8.0.',
        ], $this->deprecations);
    }

    public function testWithoutOldListenersOrForOtherEventsItDispatchesOnce(): void
    {
        $dispatcher = new EventDispatcher();
        $calls = 0;
        $dispatcher->addListener(KeycloakUserMissing::class, static function () use (&$calls): void {
            ++$calls;
        });
        $dispatcher->addListener(self::OLD_MISSING, static function () use (&$calls): void {
            $calls += 100;
        });
        $dispatcher->addListener(\stdClass::class, static function () use (&$calls): void {
            $calls += 10;
        });
        $sink = new EventDispatcherSink($dispatcher);
        $dispatcher->removeListener(self::OLD_MISSING, $dispatcher->getListeners(self::OLD_MISSING)[0]);

        $this->capturingDeprecations(static function () use ($sink): void {
            $sink->dispatch(new KeycloakUserMissing('demo', '8fb97efd-f1f8-4728-a8e7-84037d2bc688'));
            $sink->dispatch(new \stdClass());
        });

        self::assertSame(11, $calls);
        self::assertSame([], $this->deprecations);
    }

    private function capturingDeprecations(callable $run): void
    {
        set_error_handler(function (int $level, string $message): bool {
            $this->deprecations[] = $message;

            return true;
        }, E_USER_DEPRECATED);
        try {
            $run();
        } finally {
            restore_error_handler();
        }
    }
}
