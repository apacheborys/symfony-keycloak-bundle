<?php

declare(strict_types=1);

/*
 * The classes that moved to apacheborys/keycloak-bridge-core in 0.7.0 keep their old names here until 0.8.0
 * (keycloak-cluster ADR 0016, TDD-005 §4.3). New code uses the core names.
 *
 * The aliases are declared when Composer's autoloader loads, not on first use: instanceof, catch and parameter
 * types never trigger autoloading, so a lazy alias would let an app's old type checks fail without a word.
 */

use Apacheborys\KeycloakBridgeCore\Bootstrap\KeycloakBootstrapper;
use Apacheborys\KeycloakBridgeCore\Callsign\CallsignValuePrefixer;
use Apacheborys\KeycloakBridgeCore\Config\UserEntityAttributeConfig;
use Apacheborys\KeycloakBridgeCore\Config\UserEntityConfig;
use Apacheborys\KeycloakBridgeCore\Config\UserEntityConfigFactory;
use Apacheborys\KeycloakBridgeCore\Events\CacheCatchUpCursorStore;
use Apacheborys\KeycloakBridgeCore\Events\CatchUpCursorStoreInterface;
use Apacheborys\KeycloakBridgeCore\Events\EventHandling;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakEventHandler;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakUserMissing;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakUserReconciled;
use Apacheborys\KeycloakBridgeCore\Events\LocalUserIteratorInterface;
use Apacheborys\KeycloakBridgeCore\Mapper\CallsignedLocalUserMapper;
use Apacheborys\KeycloakBridgeCore\Mapper\LocalEntityMapper;
use Apacheborys\KeycloakBridgeCore\SigningKeys\SigningKeyRefresher;

(static function (): void {
    $bundle = 'Apacheborys\\SymfonyKeycloakBridgeBundle\\';
    foreach ([
        CacheCatchUpCursorStore::class => $bundle . 'Event\\CacheCatchUpCursorStore',
        CatchUpCursorStoreInterface::class => $bundle . 'Event\\CatchUpCursorStoreInterface',
        EventHandling::class => $bundle . 'Event\\EventHandling',
        KeycloakEventHandler::class => $bundle . 'Event\\KeycloakEventHandler',
        KeycloakUserMissing::class => $bundle . 'Event\\KeycloakUserMissing',
        KeycloakUserReconciled::class => $bundle . 'Event\\KeycloakUserReconciled',
        LocalUserIteratorInterface::class => $bundle . 'Event\\LocalUserIteratorInterface',
        UserEntityConfigFactory::class => $bundle . 'Factory\\UserEntityConfigFactory',
        CallsignedLocalUserMapper::class => $bundle . 'Mapper\\CallsignedLocalUserMapper',
        LocalEntityMapper::class => $bundle . 'Mapper\\LocalEntityMapper',
        UserEntityAttributeConfig::class => $bundle . 'Model\\UserEntityAttributeConfig',
        UserEntityConfig::class => $bundle . 'Model\\UserEntityConfig',
        CallsignValuePrefixer::class => $bundle . 'Service\\Internal\\CallsignValuePrefixer',
        KeycloakBootstrapper::class => $bundle . 'Service\\KeycloakBootstrapper',
        SigningKeyRefresher::class => $bundle . 'Service\\SigningKeyRefresher',
    ] as $class => $deprecatedName) {
        if (!class_exists($deprecatedName, false) && !interface_exists($deprecatedName, false)) {
            class_alias($class, $deprecatedName);
        }
    }
})();
