<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Integration;

use Apacheborys\KeycloakPhpClient\ValueObject\KeycloakClientConfig;
use Apacheborys\SymfonyKeycloakBridgeBundle\CacheWarmer\SigningKeysCacheWarmer;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Kernel\TestKernel;
use Override;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * ADR 0008 rule 7 and Addendum 1 at the container level (EPIC-003 AC6).
 */
final class SigningKeyCacheContainerTest extends KernelTestCase
{
    /**
     * @param array<mixed> $options
     */
    #[Override]
    protected static function createKernel(array $options = []): TestKernel
    {
        /** @var array<string, mixed> $overrides */
        $overrides = $options['keycloak'] ?? [];

        return new TestKernel('test', true, true, $overrides);
    }

    public function testSigningKeysUseTheApplicationPoolByDefault(): void
    {
        self::bootKernel();

        self::assertSame('cache.app', static::getContainer()->getParameter('test.signing_key_cache_pool'));
    }

    public function testThePoolCanBeDisabled(): void
    {
        self::bootKernel(['keycloak' => ['cache_pool' => null]]);

        self::assertNull(static::getContainer()->getParameter('test.signing_key_cache_pool'));
    }

    public function testOptionsReachTheClientPolicy(): void
    {
        self::bootKernel();

        $config = static::getContainer()->get(KeycloakClientConfig::class);
        self::assertInstanceOf(KeycloakClientConfig::class, $config);
        $policy = $config->getSigningKeyCachePolicy();
        self::assertSame(300, $policy->getJwksTtl());
        self::assertSame(0, $policy->getColdStartWaitMs());
        self::assertSame(30, $policy->getRefreshInterval());
    }

    public function testRefreshCommandAndWarmerAreRegistered(): void
    {
        $kernel = self::bootKernel();

        self::assertTrue((new Application($kernel))->has('keycloak:signing-keys:refresh'));
        self::assertTrue(static::getContainer()->has(SigningKeysCacheWarmer::class));
    }

    public function testWarmerCanBeTurnedOff(): void
    {
        self::bootKernel(['keycloak' => ['signing_keys' => ['warm_up' => false]]]);

        self::assertFalse(static::getContainer()->has(SigningKeysCacheWarmer::class));
    }
}
