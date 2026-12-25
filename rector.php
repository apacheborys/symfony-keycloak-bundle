<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
        __DIR__ . '/scripts',
    ])
    ->withPhpSets(php84: true)
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        typeDeclarations: true,
        privatization: true,
        codingStyle: true,
        phpunitCodeQuality: true,
        symfonyCodeQuality: true,
    )
    ->withImportNames(importShortClasses: false, removeUnusedImports: true)
    ->withSkip([
        // Fights PHPStan's strict rule (staticMethod.dynamicCall): tests call PHPUnit's static methods as self::.
        \Rector\PHPUnit\CodeQuality\Rector\Class_\PreferPHPUnitThisCallRector::class,
        // `=== null` says what it means; an instanceof against the declared type adds nothing.
        \Rector\CodeQuality\Rector\If_\ExplicitNullableObjectInstanceRector::class,
        \Rector\Instanceof_\Rector\Ternary\FlipNegatedTernaryInstanceofRector::class,
        // A cast inside an assertion hides the value's real type.
        \Rector\PHPUnit\CodeQuality\Rector\MethodCall\StringCastAssertStringContainsStringRector::class,
        // Narrowing a return type away from the implemented interface's type adds nothing.
        \Rector\DeadCode\Rector\FunctionLike\NarrowWideUnionReturnTypeRector::class,
        // Named arguments are ordered for the reader, not by the signature.
        \Rector\CodeQuality\Rector\FuncCall\SortCallLikeNamedArgsRector::class,
        // Public authenticator methods keep the interface's return types.
        \Rector\TypeDeclaration\Rector\ClassMethod\NarrowObjectReturnTypeRector::class,
        // eraseCredentials() is declared by UserInterface on Symfony 7.4.
        \Rector\DeadCode\Rector\ClassMethod\RemoveEmptyClassMethodRector::class => [__DIR__ . '/src/Security/KeycloakJwtUser.php'],
    ]);
