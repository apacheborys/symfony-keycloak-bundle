<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\Command;

use Apacheborys\KeycloakPhpClient\DTO\Response\Oidc\JwksDto;
use Apacheborys\KeycloakPhpClient\Http\Test\TestKeycloakHttpClient;
use Apacheborys\SymfonyKeycloakBridgeBundle\Command\RefreshSigningKeysCommand;
use Apacheborys\SymfonyKeycloakBridgeBundle\Service\SigningKeyRefresher;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class RefreshSigningKeysCommandTest extends TestCase
{
    public function testRefreshesEveryConfiguredRealm(): void
    {
        $http = new TestKeycloakHttpClient();
        $http->queueResult('refreshSigningKeys', new JwksDto(keys: []));
        $tester = self::tester($http, ['https://sso.example.test/realms/users'], poolConfigured: true);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('users', $tester->getDisplay());
        self::assertSame(['users'], array_merge(...array_column($http->getCalls(), 'args')));
    }

    public function testExplicitRealmsReplaceTheConfiguredOnes(): void
    {
        $http = new TestKeycloakHttpClient();
        $http->queueResult('refreshSigningKeys', new JwksDto(keys: []));
        $http->queueResult('refreshSigningKeys', new JwksDto(keys: []));
        $tester = self::tester($http, ['https://sso.example.test/realms/users'], poolConfigured: true);

        self::assertSame(Command::SUCCESS, $tester->execute(['--realm' => ['a', 'b']]));
        self::assertSame(['a', 'b'], array_merge(...array_column($http->getCalls(), 'args')));
    }

    public function testFailureMakesTheExitCodeNonZeroSoCronReportsIt(): void
    {
        $http = new TestKeycloakHttpClient();
        $http->queueResult('refreshSigningKeys', new RuntimeException('Keycloak unreachable'));
        $tester = self::tester($http, ['https://sso.example.test/realms/users'], poolConfigured: true);

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('Keycloak unreachable', $tester->getDisplay());
    }

    public function testNoRealmIsAFailure(): void
    {
        $tester = self::tester(
            new TestKeycloakHttpClient(),
            ['https://not-keycloak.example.test/issuer'],
            poolConfigured: true,
        );

        self::assertSame(Command::FAILURE, $tester->execute([]));
    }

    public function testWarnsThatWithoutAPoolTheRefreshDoesNotReachWebProcesses(): void
    {
        $http = new TestKeycloakHttpClient();
        $http->queueResult('refreshSigningKeys', new JwksDto(keys: []));
        $tester = self::tester($http, ['https://sso.example.test/realms/users'], poolConfigured: false);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('cache_pool', $tester->getDisplay());
    }

    /**
     * @param list<string> $issuers
     */
    private static function tester(TestKeycloakHttpClient $http, array $issuers, bool $poolConfigured): CommandTester
    {
        return new CommandTester(
            new RefreshSigningKeysCommand(new SigningKeyRefresher($http, $issuers), $poolConfigured),
        );
    }
}
