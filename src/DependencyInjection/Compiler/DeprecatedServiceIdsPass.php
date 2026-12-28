<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\DependencyInjection\Compiler;

use Apacheborys\KeycloakBridgeCore\Bootstrap\KeycloakBootstrapper;
use Apacheborys\KeycloakBridgeCore\Callsign\CallsignValuePrefixer;
use Apacheborys\KeycloakBridgeCore\Config\UserEntityConfigFactory;
use Apacheborys\KeycloakBridgeCore\Events\CacheCatchUpCursorStore;
use Apacheborys\KeycloakBridgeCore\Events\CatchUpCursorStoreInterface;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakEventHandler;
use Apacheborys\KeycloakBridgeCore\Mapper\LocalEntityMapper;
use Apacheborys\KeycloakBridgeCore\SigningKeys\SigningKeyRefresher;
use Override;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The 0.6 service ids of the classes that moved to the core, as deprecated aliases of the new ids, until 0.8.0.
 *
 * The class aliases (src/deprecated-aliases.php) are not enough on their own. A constructor that type-hints an old
 * name is autowired by that name, and without these aliases the container has no service under it. Symfony reports
 * each use as a deprecation.
 */
final class DeprecatedServiceIdsPass implements CompilerPassInterface
{
    private const string BUNDLE = 'Apacheborys\\SymfonyKeycloakBridgeBundle\\';

    public const array IDS = [
        self::BUNDLE . 'Event\\CacheCatchUpCursorStore' => CacheCatchUpCursorStore::class,
        self::BUNDLE . 'Event\\CatchUpCursorStoreInterface' => CatchUpCursorStoreInterface::class,
        self::BUNDLE . 'Event\\KeycloakEventHandler' => KeycloakEventHandler::class,
        self::BUNDLE . 'Factory\\UserEntityConfigFactory' => UserEntityConfigFactory::class,
        self::BUNDLE . 'Mapper\\LocalEntityMapper' => LocalEntityMapper::class,
        self::BUNDLE . 'Service\\Internal\\CallsignValuePrefixer' => CallsignValuePrefixer::class,
        self::BUNDLE . 'Service\\KeycloakBootstrapper' => KeycloakBootstrapper::class,
        self::BUNDLE . 'Service\\SigningKeyRefresher' => SigningKeyRefresher::class,
    ];

    #[Override]
    public function process(ContainerBuilder $container): void
    {
        foreach (self::IDS as $oldId => $newId) {
            // Only what this configuration defines (events and user entities are optional), and never over an
            // app's own service of that id.
            if (!$container->has($newId) || $container->has($oldId)) {
                continue;
            }

            $container->setAlias($oldId, $newId)->setDeprecated(
                'apacheborys/symfony-keycloak-bundle',
                '0.7',
                'The "%alias_id%" service id is deprecated, use "' . $newId . '" (keycloak-bridge-core). '
                . 'It is removed in 0.8.0.',
            );
        }
    }
}
