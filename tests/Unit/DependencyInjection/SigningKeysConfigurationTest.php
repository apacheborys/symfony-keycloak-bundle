<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\DependencyInjection;

use Apacheborys\SymfonyKeycloakBridgeBundle\KeycloakBridgeBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Loader\DefinitionFileLoader;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\FileLocator;

/**
 * ADR 0008 rule 7 and Addendum 1: a shared pool by default, signing-key options validated at build.
 */
final class SigningKeysConfigurationTest extends TestCase
{
    public function testDefaultsUseTheApplicationPoolAndTheAdrValues(): void
    {
        $config = self::process([]);

        self::assertSame('cache.app', $config['cache_pool']);
        self::assertSame([
            'ttl' => 600,
            'refresh_interval' => 30,
            'stale_grace' => 3600,
            'discovery_ttl' => 3600,
            'refresh_ahead_ratio' => 0.2,
            'cold_start_wait_ms' => 1000,
            'warm_up' => true,
        ], $config['signing_keys']);
    }

    public function testPoolCanBeDisabledExplicitly(): void
    {
        self::assertNull(self::process(['cache_pool' => null])['cache_pool']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidSigningKeys(): iterable
    {
        yield 'ttl below 1 min' => [['ttl' => 59]];
        yield 'ttl above 24 h' => [['ttl' => 86401]];
        yield 'interval zero' => [['refresh_interval' => 0]];
        yield 'negative grace' => [['stale_grace' => -1]];
        yield 'discovery below 1 min' => [['discovery_ttl' => 59]];
        yield 'ratio above half' => [['refresh_ahead_ratio' => 0.6]];
        yield 'negative wait' => [['cold_start_wait_ms' => -1]];
        yield 'wait above 5 s' => [['cold_start_wait_ms' => 5001]];
        yield 'unknown option' => [['ttl_seconds' => 600]];
    }

    /**
     * @param array<string, mixed> $signingKeys
     */
    #[DataProvider('invalidSigningKeys')]
    public function testOutOfRangeOptionsFailAtBuild(array $signingKeys): void
    {
        $this->expectException(InvalidConfigurationException::class);

        self::process(['signing_keys' => $signingKeys]);
    }

    public function testIntervalLongerThanTheTtlFailsAtBuild(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        self::process(['signing_keys' => ['ttl' => 60, 'refresh_interval' => 61]]);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function process(array $overrides): array
    {
        $tree = new TreeBuilder('keycloak_bridge');
        $bundle = new KeycloakBridgeBundle();
        $bundle->configure(new DefinitionConfigurator(
            $tree,
            new DefinitionFileLoader($tree, new FileLocator()),
            __FILE__,
            __FILE__,
        ));

        return (new Processor())->process($tree->buildTree(), [[
            'base_url' => 'https://example.test',
            'client_realm' => 'master',
            'client_id' => 'bridge',
            'client_secret' => 'test-only',
            'callsign' => 'bridge',
            'security' => [
                'allowed_issuers' => ['https://example.test/realms/users'],
                'allowed_audiences' => ['api'],
            ],
            ...$overrides,
        ]]);
    }
}
