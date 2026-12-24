<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\DependencyInjection\Compiler;

use Apacheborys\SymfonyKeycloakBridgeBundle\DependencyInjection\Compiler\SigningKeyCachePoolPass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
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

        $log = implode("\n", $container->getCompiler()->getLog());
        self::assertSame($warns, str_contains($log, SigningKeyCachePoolPass::WARNING));
    }
}
