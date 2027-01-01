<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

return new Configuration()
    // The bundle wires FrameworkBundle services by id (cache.app, the framework configuration), which no class
    // reference shows.
    ->ignoreErrorsOnPackage('symfony/framework-bundle', [ErrorType::PROD_DEPENDENCY_ONLY_IN_DEV])
    // Optional: used only when keycloak_bridge.events.messenger_bus is set (composer.json "suggest").
    ->ignoreErrorsOnPackage('symfony/messenger', [ErrorType::DEV_DEPENDENCY_IN_PROD])
    // Optional: used only when the app has a lock factory (framework.lock, events.lock_factory) (composer.json "suggest").
    ->ignoreErrorsOnPackage('symfony/lock', [ErrorType::DEV_DEPENDENCY_IN_PROD])
    // Optional: used only when keycloak_bridge.migration is enabled (composer.json "suggest").
    ->ignoreErrorsOnPackage('doctrine/orm', [ErrorType::DEV_DEPENDENCY_IN_PROD])
    ->ignoreErrorsOnPackage('doctrine/dbal', [ErrorType::DEV_DEPENDENCY_IN_PROD])
    // Functions declared inside ContainerConfigurator.php, loaded with it rather than autoloaded.
    ->ignoreUnknownFunctions([
        'Symfony\Component\DependencyInjection\Loader\Configurator\inline_service',
        'Symfony\Component\DependencyInjection\Loader\Configurator\service',
        'Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator',
    ]);
