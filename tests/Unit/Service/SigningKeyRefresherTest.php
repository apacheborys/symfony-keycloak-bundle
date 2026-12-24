<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\Service;

use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\JwksDto;
use Apacheborys\KeycloakPhpClient\Http\Test\TestKeycloakHttpClient;
use Apacheborys\SymfonyKeycloakBridgeBundle\Service\SigningKeyRefresher;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SigningKeyRefresherTest extends TestCase
{
    public function testRealmsComeFromTheAllowedIssuersWithoutDuplicates(): void
    {
        $refresher = new SigningKeyRefresher(new TestKeycloakHttpClient(), [
            'https://sso.example.test/realms/users',
            'https://sso.example.test/realms/admins/',
            'https://internal.example.test/auth/realms/users',
            'https://not-keycloak.example.test/issuer',
        ]);

        self::assertSame(['users', 'admins'], $refresher->realms());
    }

    public function testRefreshReportsEachRealmAndContinuesAfterAFailure(): void
    {
        $http = new TestKeycloakHttpClient();
        $failure = new RuntimeException('Keycloak unreachable');
        $http->queueResult('refreshSigningKeys', $failure);
        $http->queueResult('refreshSigningKeys', new JwksDto(keys: []));

        $results = (new SigningKeyRefresher($http, []))->refresh(['users', 'admins']);

        self::assertSame(['users' => $failure, 'admins' => null], $results);
        self::assertSame(
            [
                ['method' => 'refreshSigningKeys', 'args' => ['users']],
                ['method' => 'refreshSigningKeys', 'args' => ['admins']],
            ],
            $http->getCalls(),
        );
    }
}
