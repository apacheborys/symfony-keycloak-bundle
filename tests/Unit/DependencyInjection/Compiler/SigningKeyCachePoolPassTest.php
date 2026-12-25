<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\DependencyInjection\Compiler;

use Apacheborys\SymfonyKeycloakBridgeBundle\DependencyInjection\Compiler\SigningKeyCachePoolPass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ApcuAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class SigningKeyCachePoolPassTest extends TestCase
{
    /**
     * @return iterable<string, array{string|null, bool, bool}>
     */
    public static function pools(): iterable
    {
        yield 'existing pool' => ['cache.app', true, false];
        yield 'pool disabled' => [null, false, true];
        yield 'default pool missing' => ['cache.app', false, true];
    }

    #[DataProvider('pools')]
    public function testWarnsInTheBuildLogWhenThereIsNoSharedPool(?string $pool, bool $defined, bool $warns): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('keycloak_bridge.cache_pool', $pool);
        if ($defined) {
            $container->register('cache.app', \stdClass::class);
        }

        (new SigningKeyCachePoolPass())->process($container);

        $log = self::compilerLog($container);
        self::assertSame($warns, str_contains($log, SigningKeyCachePoolPass::WARNING));
    }

    public function testWarnsWhenThePoolIsApcuBecauseCliAndFpmDoNotShareIt(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('keycloak_bridge.cache_pool', 'cache.app');
        $container->register('cache.adapter.apcu', ApcuAdapter::class)->setAbstract(true);
        $container->setDefinition('cache.app', new ChildDefinition('cache.adapter.apcu'));

        (new SigningKeyCachePoolPass())->process($container);

        $log = self::compilerLog($container);
        self::assertStringContainsString(SigningKeyCachePoolPass::APCU_WARNING, $log);
        self::assertStringNotContainsString(SigningKeyCachePoolPass::WARNING, $log);
    }

    public function testFilesystemPoolDoesNotTriggerTheApcuWarning(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('keycloak_bridge.cache_pool', 'cache.app');
        $container->register('cache.adapter.filesystem', FilesystemAdapter::class)->setAbstract(true);
        $container->setDefinition('cache.app', new ChildDefinition('cache.adapter.filesystem'));

        (new SigningKeyCachePoolPass())->process($container);

        self::assertSame([], $container->getCompiler()->getLog());
    }

    private static function compilerLog(ContainerBuilder $container): string
    {
        return implode("\n", array_filter($container->getCompiler()->getLog(), is_string(...)));
    }
}
