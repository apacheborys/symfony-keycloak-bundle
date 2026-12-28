<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\Compatibility;

use Apacheborys\KeycloakBridgeCore\Events\KeycloakUserMissing;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\CacheCatchUpCursorStore;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\CatchUpCursorStoreInterface;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\EventHandling;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\KeycloakEventHandler;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\KeycloakUserMissing as DeprecatedKeycloakUserMissing;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\KeycloakUserReconciled;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\LocalUserIteratorInterface;
use Apacheborys\SymfonyKeycloakBridgeBundle\Factory\UserEntityConfigFactory;
use Apacheborys\SymfonyKeycloakBridgeBundle\Mapper\CallsignedLocalUserMapper;
use Apacheborys\SymfonyKeycloakBridgeBundle\Mapper\LocalEntityMapper;
use Apacheborys\SymfonyKeycloakBridgeBundle\Model\UserEntityAttributeConfig;
use Apacheborys\SymfonyKeycloakBridgeBundle\Model\UserEntityConfig;
use Apacheborys\SymfonyKeycloakBridgeBundle\Service\Internal\CallsignValuePrefixer;
use Apacheborys\SymfonyKeycloakBridgeBundle\Service\KeycloakBootstrapper;
use Apacheborys\SymfonyKeycloakBridgeBundle\Service\SigningKeyRefresher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The names of 0.6.0 that moved to the core keep working until 0.8.0 (TDD-005 §4.3).
 */
final class DeprecatedAliasesTest extends TestCase
{
    /**
     * @param class-string $coreName
     */
    #[DataProvider('moved')]
    public function testTheOldNameIsTheCoreClass(string $oldName, string $coreName): void
    {
        self::assertTrue(
            class_exists($oldName, false) || interface_exists($oldName, false),
            $oldName . ' is declared when the autoloader loads, not on first use',
        );
        self::assertSame($coreName, new ReflectionClass($oldName)->getName());
    }

    /**
     * An app's listener, catch or type hint with the old name, given an object the core made: the reason the
     * aliases are declared eagerly.
     */
    public function testAnOldTypeCheckAcceptsTheCoreObject(): void
    {
        $event = new KeycloakUserMissing('demo', '8fb97efd-f1f8-4728-a8e7-84037d2bc688');
        $listener = static fn(DeprecatedKeycloakUserMissing $missing): string => $missing->getUserId();

        self::assertInstanceOf(DeprecatedKeycloakUserMissing::class, $event);
        self::assertSame('8fb97efd-f1f8-4728-a8e7-84037d2bc688', $listener($event));
    }

    public function testEveryMovedClassHasAnAlias(): void
    {
        $file = (string) file_get_contents(__DIR__ . '/../../../src/deprecated-aliases.php');

        self::assertSame(15, substr_count($file, "=> \$bundle . '"));
        self::assertCount(15, iterator_to_array(self::moved()));
    }

    /**
     * @return iterable<string, array{string, class-string}>
     */
    public static function moved(): iterable
    {
        yield 'CacheCatchUpCursorStore' => [
            CacheCatchUpCursorStore::class,
            \Apacheborys\KeycloakBridgeCore\Events\CacheCatchUpCursorStore::class,
        ];
        yield 'CatchUpCursorStoreInterface' => [
            CatchUpCursorStoreInterface::class,
            \Apacheborys\KeycloakBridgeCore\Events\CatchUpCursorStoreInterface::class,
        ];
        yield 'EventHandling' => [
            EventHandling::class,
            \Apacheborys\KeycloakBridgeCore\Events\EventHandling::class,
        ];
        yield 'KeycloakEventHandler' => [
            KeycloakEventHandler::class,
            \Apacheborys\KeycloakBridgeCore\Events\KeycloakEventHandler::class,
        ];
        yield 'KeycloakUserMissing' => [
            \Apacheborys\SymfonyKeycloakBridgeBundle\Event\KeycloakUserMissing::class,
            KeycloakUserMissing::class,
        ];
        yield 'KeycloakUserReconciled' => [
            KeycloakUserReconciled::class,
            \Apacheborys\KeycloakBridgeCore\Events\KeycloakUserReconciled::class,
        ];
        yield 'LocalUserIteratorInterface' => [
            LocalUserIteratorInterface::class,
            \Apacheborys\KeycloakBridgeCore\Events\LocalUserIteratorInterface::class,
        ];
        yield 'UserEntityConfigFactory' => [
            UserEntityConfigFactory::class,
            \Apacheborys\KeycloakBridgeCore\Config\UserEntityConfigFactory::class,
        ];
        yield 'CallsignedLocalUserMapper' => [
            CallsignedLocalUserMapper::class,
            \Apacheborys\KeycloakBridgeCore\Mapper\CallsignedLocalUserMapper::class,
        ];
        yield 'LocalEntityMapper' => [
            LocalEntityMapper::class,
            \Apacheborys\KeycloakBridgeCore\Mapper\LocalEntityMapper::class,
        ];
        yield 'UserEntityAttributeConfig' => [
            UserEntityAttributeConfig::class,
            \Apacheborys\KeycloakBridgeCore\Config\UserEntityAttributeConfig::class,
        ];
        yield 'UserEntityConfig' => [
            UserEntityConfig::class,
            \Apacheborys\KeycloakBridgeCore\Config\UserEntityConfig::class,
        ];
        yield 'CallsignValuePrefixer' => [
            CallsignValuePrefixer::class,
            \Apacheborys\KeycloakBridgeCore\Callsign\CallsignValuePrefixer::class,
        ];
        yield 'KeycloakBootstrapper' => [
            KeycloakBootstrapper::class,
            \Apacheborys\KeycloakBridgeCore\Bootstrap\KeycloakBootstrapper::class,
        ];
        yield 'SigningKeyRefresher' => [
            SigningKeyRefresher::class,
            \Apacheborys\KeycloakBridgeCore\SigningKeys\SigningKeyRefresher::class,
        ];
    }
}
