<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\DependencyInjection\Compiler;

use Override;
use Symfony\Component\Cache\Adapter\ApcuAdapter;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Warns in the container build log when signing keys will not be cached in a pool that all processes
 * share (ADR 0008 rule 7): `cache_pool` is null, the default `cache.app` does not exist, or the pool is
 * APCu, whose memory the CLI (cron command, cache warmer) and PHP-FPM do not share.
 */
final class SigningKeyCachePoolPass implements CompilerPassInterface
{
    public const string WARNING = 'keycloak_bridge: no shared cache pool for signing keys. They are cached per '
        . 'process; under PHP-FPM that is one request, so every request fetches them from Keycloak. '
        . 'Set keycloak_bridge.cache_pool (ADR 0008).';

    public const string APCU_WARNING = 'keycloak_bridge: the signing-key cache pool is APCu. The CLI and PHP-FPM do '
        . 'not share APCu memory, so keycloak:signing-keys:refresh and the cache warmer cannot reach the web '
        . 'processes. Point keycloak_bridge.cache_pool at a filesystem, Redis or Memcached pool (ADR 0008).';

    #[Override]
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('keycloak_bridge.cache_pool')) {
            return;
        }

        $pool = $container->getParameter('keycloak_bridge.cache_pool');
        if (!is_string($pool) || !$container->has($pool)) {
            $container->log($this, self::WARNING);

            return;
        }

        if ($this->isApcu($container, $pool)) {
            $container->log($this, self::APCU_WARNING);
        }
    }

    private function isApcu(ContainerBuilder $container, string $id): bool
    {
        $seen = [];
        while (!isset($seen[$id]) && $container->has($id)) {
            $seen[$id] = true;
            $definition = $container->findDefinition($id);
            $class = $definition->getClass();
            if ($id === 'cache.adapter.apcu' || (is_string($class) && is_a($class, ApcuAdapter::class, true))) {
                return true;
            }

            if (!$definition instanceof ChildDefinition) {
                return false;
            }

            $id = $definition->getParent();
        }

        return false;
    }
}
