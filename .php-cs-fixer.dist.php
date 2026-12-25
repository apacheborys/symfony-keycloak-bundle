<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;
use PhpCsFixer\Runner\Parallel\ParallelConfigFactory;

// The same file in keycloak-php-client and symfony-keycloak-bundle (keycloak-cluster TASK-042).
return (new Config())
    ->setRiskyAllowed(true)
    // CI also runs on PHP versions newer than the fixer supports. `check` never writes;
    // run `composer cs:fix` on a supported version (8.4 or 8.5).
    ->setUnsupportedPhpVersionAllowed(true)
    ->setParallelConfig(ParallelConfigFactory::detect())
    ->setRules([
        '@PER-CS2.0' => true,
        '@PER-CS2.0:risky' => true,
        'declare_strict_types' => true,
        'ordered_imports' => ['imports_order' => ['class', 'function', 'const'], 'sort_algorithm' => 'alpha'],
        'no_unused_imports' => true,
        'single_quote' => true,
        'no_extra_blank_lines' => true,
        'no_whitespace_in_blank_line' => true,
        'phpdoc_trim' => true,
        'phpdoc_separation' => ['skip_unlisted_annotations' => true],
        'no_empty_phpdoc' => true,
        'strict_comparison' => true,
    ])
    ->setFinder(
        Finder::create()
            ->in([__DIR__ . '/src', __DIR__ . '/tests', __DIR__ . '/scripts'])
            ->append([__FILE__, __DIR__ . '/rector.php']),
    );
