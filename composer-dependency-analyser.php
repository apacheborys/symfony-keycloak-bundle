<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

return new Configuration()
    // The bundle wires FrameworkBundle services by id (cache.app, the framework configuration), which no class
    // reference shows.
    ->ignoreErrorsOnPackage('symfony/framework-bundle', [ErrorType::PROD_DEPENDENCY_ONLY_IN_DEV])
    // Functions declared inside ContainerConfigurator.php, loaded with it rather than autoloaded.
    ->ignoreUnknownFunctions([
        'Symfony\Component\DependencyInjection\Loader\Configurator\service',
        'Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator',
    ]);
