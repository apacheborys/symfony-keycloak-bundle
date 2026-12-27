<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\Routing;

use Apacheborys\SymfonyKeycloakBridgeBundle\Controller\KeycloakEventWebhookController;
use Apacheborys\SymfonyKeycloakBridgeBundle\Routing\EventsRouteLoader;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class EventsRouteLoaderTest extends TestCase
{
    public function testAddsOnePostRouteAtTheConfiguredPath(): void
    {
        $loader = new EventsRouteLoader('/hooks/keycloak');

        self::assertTrue($loader->supports('.', 'keycloak_bridge_events'));
        self::assertFalse($loader->supports('.', 'annotation'));
        self::assertFalse($loader->supports('.'));

        $route = $loader->load('.')->get('keycloak_bridge.events.webhook');
        self::assertNotNull($route);
        self::assertSame('/hooks/keycloak', $route->getPath());
        self::assertSame(['POST'], $route->getMethods());
        self::assertSame(KeycloakEventWebhookController::class, $route->getDefault('_controller'));
    }

    public function testRefusesToBeImportedTwice(): void
    {
        $loader = new EventsRouteLoader('/keycloak/events');
        $loader->load('.');

        $this->expectException(RuntimeException::class);
        $loader->load('.');
    }
}
