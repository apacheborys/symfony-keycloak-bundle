<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\DependencyInjection\Compiler;

use Apacheborys\SymfonyKeycloakBridgeBundle\Password\PasswordHashExporter;
use Override;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Copies the hasher map that SecurityBundle resolved from security.yaml (argument 0 of
 * security.password_hasher_factory) into PasswordHashExporter, so that the bundle never parses security.yaml
 * itself (TDD-003 §4.7). A custom hasher service becomes `['custom' => id]`, so the exporter never instantiates it.
 */
final class PasswordHasherMapPass implements CompilerPassInterface
{
    private const string FACTORY = 'security.password_hasher_factory';

    #[Override]
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(PasswordHashExporter::class) || !$container->hasDefinition(self::FACTORY)) {
            return;
        }

        $map = $container->getDefinition(self::FACTORY)->getArgument(0);
        if (!is_array($map)) {
            return;
        }

        $hashers = [];
        foreach ($map as $key => $hasher) {
            if ($hasher instanceof Reference) {
                $hasher = [PasswordHashExporter::CUSTOM => (string) $hasher];
            } elseif (is_array($hasher) && ($hasher['instance'] ?? null) instanceof Reference) {
                $hasher[PasswordHashExporter::CUSTOM] = (string) $hasher['instance'];
                unset($hasher['instance']);
            }
            if (is_array($hasher)) {
                $hashers[(string) $key] = $hasher;
            }
        }

        $container->getDefinition(PasswordHashExporter::class)->setArgument(0, $hashers);
    }
}
