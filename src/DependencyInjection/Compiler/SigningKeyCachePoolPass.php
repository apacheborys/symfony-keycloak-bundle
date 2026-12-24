<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\DependencyInjection\Compiler;

use Override;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Warns in the container build log when signing keys will not be cached in a shared pool (ADR 0008
 * rule 7): either `cache_pool` is null, or the default `cache.app` does not exist.
 */
final class SigningKeyCachePoolPass implements CompilerPassInterface
{
    public const string WARNING = 'keycloak_bridge: no shared cache pool for signing keys. They are cached per '
        . 'process; under PHP-FPM that is one request, so every request fetches them from Keycloak. '
        . 'Set keycloak_bridge.cache_pool (ADR 0008).';

    #[Override]
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('keycloak_bridge.cache_pool')) {
            return;
        }

        $pool = $container->getParameter('keycloak_bridge.cache_pool');
        if (!is_string($pool) || !$container->has($pool)) {
            $container->log($this, self::WARNING);
        }
    }
}
