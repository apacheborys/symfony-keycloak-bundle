<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\DependencyInjection;

use Apacheborys\SymfonyKeycloakBridgeBundle\KeycloakBridgeBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\BaseNode;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Loader\DefinitionFileLoader;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\FileLocator;

final class JwtSecurityConfigurationTest extends TestCase
{
    /**
     * @param array<string, mixed>|null $security
     */
    #[DataProvider('invalidPolicies')]
    public function testRejectsMissingOrInvalidAllowlists(?array $security): void
    {
        $this->expectException(InvalidConfigurationException::class);

        self::process($security);
    }

    /**
     * @return iterable<string, array{array<string, mixed>|null}>
     */
    public static function invalidPolicies(): iterable
    {
        yield 'missing security' => [null];
        foreach (['allowed_issuers', 'allowed_audiences'] as $name) {
            $policy = [
                'allowed_issuers' => ['https://example.test/realms/users'],
                'allowed_audiences' => ['api'],
            ];
            $missing = $policy;
            unset($missing[$name]);
            yield $name . ' missing' => [$missing];
            foreach ([[], [''], ['  '], [42], [false], [null], ['named' => 'api'], 'api'] as $index => $value) {
                yield $name . ' invalid ' . $index => [[...$policy, $name => $value]];
            }
        }
    }

    public function testPreservesExactMultipleIssuerAndAudienceValues(): void
    {
        $policy = [
            'allowed_issuers' => ['https://example.test/realms/users', 'https://other.test/realms/admins'],
            'allowed_audiences' => ['orders-api', 'billing-api'],
        ];

        self::assertSame([
            ...$policy,
            'expose_infrastructure_failure_status' => true,
        ], self::process($policy)['security']);
    }

    public function testAcceptsStringEnvironmentPlaceholders(): void
    {
        BaseNode::setPlaceholder('__env_test_issuer__', ['string' => '']);
        BaseNode::setPlaceholder('__env_test_audience__', ['string' => '']);
        $policy = [
            'allowed_issuers' => ['__env_test_issuer__'],
            'allowed_audiences' => ['__env_test_audience__'],
        ];
        try {
            self::assertSame([
                ...$policy,
                'expose_infrastructure_failure_status' => true,
            ], self::process($policy)['security']);
        } finally {
            BaseNode::resetPlaceholders();
        }
    }

    public function testRejectsNonStringEnvironmentPlaceholders(): void
    {
        BaseNode::setPlaceholder('__env_test_issuer__', ['int' => 42]);
        try {
            $this->expectException(InvalidConfigurationException::class);
            self::process([
                'allowed_issuers' => ['__env_test_issuer__'],
                'allowed_audiences' => ['api'],
            ]);
        } finally {
            BaseNode::resetPlaceholders();
        }
    }

    /**
     * @param array<string, mixed>|null $security
     * @return array<string, mixed>
     */
    private static function process(?array $security): array
    {
        $tree = new TreeBuilder('keycloak_bridge');
        $loader = new DefinitionFileLoader($tree, new FileLocator());
        $bundle = new KeycloakBridgeBundle();
        $bundle->configure(new DefinitionConfigurator($tree, $loader, __FILE__, __FILE__));
        $config = [
            'base_url' => 'https://example.test',
            'client_realm' => 'master',
            'client_id' => 'bridge',
            'client_secret' => 'test-only',
            'callsign' => 'bridge',
        ];
        if ($security !== null) {
            $config['security'] = $security;
        }

        $processor = new Processor();

        return $processor->process($tree->buildTree(), [$config]);
    }
}
