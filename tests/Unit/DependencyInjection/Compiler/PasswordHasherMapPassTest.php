<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\DependencyInjection\Compiler;

use Apacheborys\SymfonyKeycloakBridgeBundle\DependencyInjection\Compiler\PasswordHasherMapPass;
use Apacheborys\SymfonyKeycloakBridgeBundle\Password\PasswordHashExporter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\PasswordHasher\Hasher\Pbkdf2PasswordHasher;

final class PasswordHasherMapPassTest extends TestCase
{
    public function testCopiesTheMapAndReplacesServiceReferences(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition(PasswordHashExporter::class, new Definition(PasswordHashExporter::class, [[]]));
        $container->setDefinition('security.password_hasher_factory', new Definition('Factory', [[
            'App\User' => ['algorithm' => 'auto', 'migrate_from' => ['legacy']],
            'legacy' => ['class' => Pbkdf2PasswordHasher::class, 'arguments' => ['sha512', true, 1000, 40]],
            'custom' => new Reference('app.hasher'),
            'custom_migrating' => ['instance' => new Reference('app.hasher'), 'migrate_from' => ['legacy']],
        ]]));

        (new PasswordHasherMapPass())->process($container);

        self::assertSame([
            'App\User' => ['algorithm' => 'auto', 'migrate_from' => ['legacy']],
            'legacy' => ['class' => Pbkdf2PasswordHasher::class, 'arguments' => ['sha512', true, 1000, 40]],
            'custom' => ['custom' => 'app.hasher'],
            'custom_migrating' => ['migrate_from' => ['legacy'], 'custom' => 'app.hasher'],
        ], $container->getDefinition(PasswordHashExporter::class)->getArgument(0));
    }

    public function testWithoutSecurityBundleTheMapStaysEmpty(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition(PasswordHashExporter::class, new Definition(PasswordHashExporter::class, [[]]));

        (new PasswordHasherMapPass())->process($container);

        self::assertSame([], $container->getDefinition(PasswordHashExporter::class)->getArgument(0));
    }
}
