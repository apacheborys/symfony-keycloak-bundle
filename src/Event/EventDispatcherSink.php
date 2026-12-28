<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Event;

use Apacheborys\KeycloakBridgeCore\Events\EventSinkInterface;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakUserMissing;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakUserReconciled;
use Override;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Sends Keycloak events to Symfony's event dispatcher, under their class name as before.
 *
 * Symfony names an event after its object's class, and two classes moved to the core in 0.7.0. A listener written
 * for 0.6 listens to the old name (`event: KeycloakUserReconciled::class` with the old `use` line), and the class
 * alias does not change which name is dispatched, so that listener would not be called and would not say so. Until
 * 0.8.0, such an event is dispatched under its old name too, but only when someone listens there, with a
 * deprecation.
 */
final readonly class EventDispatcherSink implements EventSinkInterface
{
    private const array DEPRECATED_NAMES = [
        KeycloakUserReconciled::class => \Apacheborys\SymfonyKeycloakBridgeBundle\Event\KeycloakUserReconciled::class,
        KeycloakUserMissing::class => \Apacheborys\SymfonyKeycloakBridgeBundle\Event\KeycloakUserMissing::class,
    ];

    public function __construct(private EventDispatcherInterface $dispatcher) {}

    #[Override]
    public function dispatch(object $event): void
    {
        $this->dispatcher->dispatch($event);

        $deprecatedName = self::DEPRECATED_NAMES[$event::class] ?? null;
        if ($deprecatedName === null || !$this->dispatcher->hasListeners($deprecatedName)) {
            return;
        }

        // Symfony's own form of a deprecation, without requiring symfony/deprecation-contracts.
        @trigger_error(sprintf(
            'Since apacheborys/symfony-keycloak-bundle 0.7: Listening to "%s" is deprecated, listen to "%s" '
            . '(keycloak-bridge-core). It stops working in 0.8.0.',
            $deprecatedName,
            $event::class,
        ), E_USER_DEPRECATED);
        $this->dispatcher->dispatch($event, $deprecatedName);
    }
}
