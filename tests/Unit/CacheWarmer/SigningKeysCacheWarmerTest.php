<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\CacheWarmer;

use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\JwksDto;
use Apacheborys\KeycloakPhpClient\Http\Test\TestKeycloakHttpClient;
use Apacheborys\SymfonyKeycloakBridgeBundle\CacheWarmer\SigningKeysCacheWarmer;
use Apacheborys\SymfonyKeycloakBridgeBundle\Service\SigningKeyRefresher;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\InMemoryLogger;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SigningKeysCacheWarmerTest extends TestCase
{
    public function testWarmUpFetchesTheKeysOfEveryConfiguredRealm(): void
    {
        $http = new TestKeycloakHttpClient();
        $http->queueResult('refreshSigningKeys', new JwksDto(keys: []));
        $logger = new InMemoryLogger();

        $warmer = new SigningKeysCacheWarmer(
            new SigningKeyRefresher($http, ['https://sso.example.test/realms/users']),
            $logger,
            poolConfigured: true,
        );

        self::assertTrue($warmer->isOptional(), 'a deploy without Keycloak must still be able to skip it');
        self::assertSame([], $warmer->warmUp('/tmp/cache'));
        self::assertSame([['method' => 'refreshSigningKeys', 'args' => ['users']]], $http->getCalls());
        self::assertSame([], $logger->records);
    }

    public function testUnreachableKeycloakNeverFailsTheWarmUp(): void
    {
        $http = new TestKeycloakHttpClient();
        $http->queueResult('refreshSigningKeys', new RuntimeException('Keycloak unreachable'));
        $logger = new InMemoryLogger();

        $warmer = new SigningKeysCacheWarmer(
            new SigningKeyRefresher($http, ['https://sso.example.test/realms/users']),
            $logger,
            poolConfigured: true,
        );

        self::assertSame([], $warmer->warmUp('/tmp/cache'));
        self::assertSame('warning', $logger->records[0]['level'] ?? null);
        self::assertStringContainsString('users', (string) json_encode($logger->records[0]['context']));
    }

    public function testWithoutASharedPoolTheWarmUpIsSkippedWithAWarning(): void
    {
        $http = new TestKeycloakHttpClient();
        $logger = new InMemoryLogger();

        $warmer = new SigningKeysCacheWarmer(
            new SigningKeyRefresher($http, ['https://sso.example.test/realms/users']),
            $logger,
            poolConfigured: false,
        );

        self::assertSame([], $warmer->warmUp('/tmp/cache'));
        self::assertSame([], $http->getCalls(), 'keys in the console process memory would help nobody');
        self::assertSame('warning', $logger->records[0]['level'] ?? null);
    }
}
