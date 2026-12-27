<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Routing;

use Apacheborys\SymfonyKeycloakBridgeBundle\Controller\KeycloakEventWebhookController;
use Override;
use RuntimeException;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Adds the webhook route at the configured path. Import it in config/routes:
 *
 *     keycloak_bridge_events:
 *         resource: .
 *         type: keycloak_bridge_events
 */
final class EventsRouteLoader extends Loader
{
    public const string TYPE = 'keycloak_bridge_events';
    public const string ROUTE = 'keycloak_bridge.events.webhook';

    private bool $loaded = false;

    public function __construct(private readonly string $path)
    {
        parent::__construct();
    }

    #[Override]
    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        if ($this->loaded) {
            throw new RuntimeException('The keycloak_bridge_events routes are imported twice.');
        }

        $this->loaded = true;
        $routes = new RouteCollection();
        $routes->add(self::ROUTE, new Route(
            path: $this->path,
            defaults: ['_controller' => KeycloakEventWebhookController::class],
            methods: ['POST'],
        ));

        return $routes;
    }

    #[Override]
    public function supports(mixed $resource, ?string $type = null): bool
    {
        return $type === self::TYPE;
    }
}
