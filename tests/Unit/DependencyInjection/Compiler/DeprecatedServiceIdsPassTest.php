<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\DependencyInjection\Compiler;

use Apacheborys\KeycloakBridgeCore\Bootstrap\KeycloakBootstrapper;
use Apacheborys\KeycloakBridgeCore\Callsign\CallsignValuePrefixer;
use Apacheborys\SymfonyKeycloakBridgeBundle\DependencyInjection\Compiler\DeprecatedServiceIdsPass;
use Apacheborys\SymfonyKeycloakBridgeBundle\Service\Internal\CallsignValuePrefixer as DeprecatedCallsignValuePrefixer;
use Apacheborys\SymfonyKeycloakBridgeBundle\Service\KeycloakBootstrapper as DeprecatedKeycloakBootstrapper;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Compatibility\OldNameConsumer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * Found by the stand (TASK-071): its 0.6 commands autowire CallsignValuePrefixer by the old name.
 */
final class DeprecatedServiceIdsPassTest extends TestCase
{
    private const string OLD_PREFIXER = DeprecatedCallsignValuePrefixer::class;

    public function testAServiceTypeHintingAnOldNameIsAutowiredWithTheCoreService(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition(CallsignValuePrefixer::class, new Definition(CallsignValuePrefixer::class, ['app']));
        $container->register(OldNameConsumer::class)->setAutowired(true)->setPublic(true);
        $container->addCompilerPass(new DeprecatedServiceIdsPass());

        $container->compile();

        $consumer = $container->get(OldNameConsumer::class);
        self::assertInstanceOf(OldNameConsumer::class, $consumer);
        self::assertSame('app.x', $consumer->prefixer()->prefix('x'));
    }

    public function testTheOldIdsAreDeprecatedAliases(): void
    {
        $container = new ContainerBuilder();
        $container->register(CallsignValuePrefixer::class);

        new DeprecatedServiceIdsPass()->process($container);

        $alias = $container->getAlias(self::OLD_PREFIXER);
        self::assertSame(CallsignValuePrefixer::class, (string) $alias);
        self::assertTrue($alias->isDeprecated());
        self::assertSame(
            ['package' => 'apacheborys/symfony-keycloak-bundle', 'version' => '0.7', 'message' => 'The "'
                . self::OLD_PREFIXER . '" service id is deprecated, use "' . CallsignValuePrefixer::class
                . '" (keycloak-bridge-core). It is removed in 0.8.0.'],
            $alias->getDeprecation(self::OLD_PREFIXER),
        );
    }

    public function testOnlyDefinedServicesGetAnAliasAndAnAppsOwnIdWins(): void
    {
        $container = new ContainerBuilder();
        $container->register(CallsignValuePrefixer::class);
        $container->register(self::OLD_PREFIXER, \stdClass::class);

        new DeprecatedServiceIdsPass()->process($container);

        self::assertFalse($container->hasAlias(self::OLD_PREFIXER), 'the app defined that id itself');
        self::assertSame(\stdClass::class, $container->getDefinition(self::OLD_PREFIXER)->getClass());
        self::assertFalse($container->has(DeprecatedKeycloakBootstrapper::class));
        self::assertFalse($container->has(KeycloakBootstrapper::class));
    }

    public function testEveryOldIdIsAClassAliasToo(): void
    {
        foreach (DeprecatedServiceIdsPass::IDS as $oldId => $newId) {
            self::assertTrue(class_exists($oldId) || interface_exists($oldId), $oldId);
            self::assertSame($newId, new \ReflectionClass($oldId)->getName());
        }
    }
}
