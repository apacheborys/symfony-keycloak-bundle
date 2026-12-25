<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\Command;

use Apacheborys\SymfonyKeycloakBridgeBundle\Command\BootstrapCommand;
use Apacheborys\SymfonyKeycloakBridgeBundle\Model\UserEntityConfig;
use Apacheborys\SymfonyKeycloakBridgeBundle\Service\KeycloakBootstrapper;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\CustomMappedUser;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\LocalUser;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\Service\Stub\CapturingUserIdentifierAttributeService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class BootstrapCommandTest extends TestCase
{
    public function testBootstrapsEveryConfiguredUserEntityInConfigOrder(): void
    {
        $service = new CapturingUserIdentifierAttributeService();
        $tester = self::tester(
            $service,
            self::config(LocalUser::class, 'users'),
            self::config(CustomMappedUser::class, 'staff'),
        );

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame(['users', 'users', 'staff', 'staff'], array_column($service->calls, 'realm'));
        self::assertSame(
            ['local-user-id', 'profile-first-name', 'local-user-id', 'profile-first-name'],
            array_map(static fn (array $call): string => $call['dto']->getAttributeName(), $service->calls),
        );
        self::assertStringContainsString(LocalUser::class, $tester->getDisplay());
        self::assertStringContainsString(CustomMappedUser::class, $tester->getDisplay());
    }

    public function testEntityOptionLimitsTheRun(): void
    {
        $service = new CapturingUserIdentifierAttributeService();
        $tester = self::tester(
            $service,
            self::config(LocalUser::class, 'users'),
            self::config(CustomMappedUser::class, 'staff'),
        );

        self::assertSame(Command::SUCCESS, $tester->execute(['--entity' => [CustomMappedUser::class]]));
        self::assertSame(['staff', 'staff'], array_column($service->calls, 'realm'));
    }

    public function testUnknownEntityFailsBeforeAnyCall(): void
    {
        $service = new CapturingUserIdentifierAttributeService();
        $tester = self::tester($service, self::config(LocalUser::class, 'users'));

        self::assertSame(Command::FAILURE, $tester->execute(['--entity' => ['App\\Entity\\Nope']]));
        self::assertSame([], $service->calls);
        self::assertStringContainsString('App\\Entity\\Nope', $tester->getDisplay());
    }

    public function testFailureIsReportedOtherEntitiesStillRunAndTheExitCodeIsNonZero(): void
    {
        $service = new CapturingUserIdentifierAttributeService();
        $service->failingRealms = ['users'];
        $tester = self::tester(
            $service,
            self::config(LocalUser::class, 'users'),
            self::config(CustomMappedUser::class, 'staff'),
        );

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('HTTP 403 in realm "users"', $tester->getDisplay());
        self::assertSame(['users', 'staff', 'staff'], array_column($service->calls, 'realm'));
    }

    public function testNoConfiguredUserEntityIsAFailure(): void
    {
        $tester = self::tester(new CapturingUserIdentifierAttributeService());

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('user_entities', $tester->getDisplay());
    }

    private static function tester(
        CapturingUserIdentifierAttributeService $service,
        UserEntityConfig ...$configs,
    ): CommandTester {
        return new CommandTester(new BootstrapCommand(new KeycloakBootstrapper($service, $configs)));
    }

    /**
     * @param class-string $className
     */
    private static function config(string $className, string $realm): UserEntityConfig
    {
        return new UserEntityConfig(
            realm: $realm,
            className: $className,
            attributesMap: [
                self::attribute('id', 'local-user-id', null, false),
                self::attribute('firstName', 'profile-first-name', 'profile_first_name', true),
            ],
        );
    }

    /**
     * @return array{property: string, attribute_name: string, jwt_claim_name: ?string, create_if_missing: bool}
     */
    private static function attribute(string $property, string $name, ?string $claim, bool $create): array
    {
        return [
            'property' => $property,
            'attribute_name' => $name,
            'jwt_claim_name' => $claim,
            'create_if_missing' => $create,
        ];
    }
}
