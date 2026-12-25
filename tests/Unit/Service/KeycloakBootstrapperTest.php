<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\Service;

use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\EnsureUserIdentifierAttributeDto;
use Apacheborys\KeycloakPhpClient\Service\KeycloakUserIdentifierAttributeServiceInterface;
use Apacheborys\SymfonyKeycloakBridgeBundle\Model\UserEntityConfig;
use Apacheborys\SymfonyKeycloakBridgeBundle\Service\KeycloakBootstrapper;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\LocalUser;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\Service\Stub\CapturingUserIdentifierAttributeService;
use LogicException;
use PHPUnit\Framework\TestCase;

final class KeycloakBootstrapperTest extends TestCase
{
    public function testEnsureUserIdentifierAttributeDelegatesToServiceLayerWithResolvedRealm(): void
    {
        $serviceSpy = new CapturingUserIdentifierAttributeService();

        $bootstrapper = new KeycloakBootstrapper(
            userIdentifierAttributeService: $serviceSpy,
            userEntityConfigs: [$this->buildUserEntityConfig()],
        );

        $bootstrapper->ensureUserIdentifierAttribute(LocalUser::class);

        self::assertSame('users-realm', $serviceSpy->capturedRealm);
        self::assertInstanceOf(EnsureUserIdentifierAttributeDto::class, $serviceSpy->capturedDto);
        self::assertTrue($serviceSpy->capturedDto->shouldCreateIfMissing());
        self::assertTrue($serviceSpy->capturedDto->shouldExposeInJwt());
        self::assertSame('local-user-id', $serviceSpy->capturedDto->getAttributeName());
        self::assertSame('local_user_id', $serviceSpy->capturedDto->getJwtClaimName());
    }

    public function testEnsureConfiguredAttributesDelegatesForEachAttributeThatNeedsBootstrapSync(): void
    {
        $serviceSpy = new CapturingUserIdentifierAttributeService();
        $bootstrapper = new KeycloakBootstrapper(
            userIdentifierAttributeService: $serviceSpy,
            userEntityConfigs: [
                new UserEntityConfig(
                    realm: 'users-realm',
                    className: LocalUser::class,
                    attributesMap: [
                        [
                            'property' => 'id',
                            'attribute_name' => 'local-user-id',
                            'jwt_claim_name' => null,
                            'create_if_missing' => false,
                        ],
                        [
                            'property' => 'firstName',
                            'attribute_name' => 'profile-first-name',
                            'jwt_claim_name' => 'profile_first_name',
                            'create_if_missing' => true,
                        ],
                    ],
                ),
            ],
        );

        $bootstrapper->ensureConfiguredAttributes(LocalUser::class);

        self::assertCount(2, $serviceSpy->calls);
        self::assertSame(
            ['local-user-id', 'profile-first-name'],
            array_map(
                static fn (array $call): string => $call['dto']->getAttributeName(),
                $serviceSpy->calls,
            ),
        );
    }

    public function testEnsureUserIdentifierAttributeLeavesTheDeclaredRequirementToTheClientInOneCall(): void
    {
        $serviceSpy = new CapturingUserIdentifierAttributeService();
        $bootstrapper = new KeycloakBootstrapper(
            userIdentifierAttributeService: $serviceSpy,
            userEntityConfigs: [
                new UserEntityConfig(
                    realm: 'users-realm',
                    className: LocalUser::class,
                    attributesMap: [
                        [
                            'property' => 'id',
                            'attribute_name' => 'local-user-id',
                            'jwt_claim_name' => null,
                            'create_if_missing' => false,
                            'required' => false,
                        ],
                    ],
                ),
            ],
        );

        $bootstrapper->ensureUserIdentifierAttribute(LocalUser::class);

        self::assertCount(1, $serviceSpy->calls);
        $requirement = $serviceSpy->calls[0]['dto']->getRequirement();
        self::assertNotNull($requirement);
        self::assertNull($requirement->getRule());
    }

    public function testEnsureUserIdentifierAttributeRejectsUnknownUserEntityClass(): void
    {
        $bootstrapper = new KeycloakBootstrapper(
            userIdentifierAttributeService: new class implements KeycloakUserIdentifierAttributeServiceInterface {
                #[\Override]
                public function ensureUserIdentifierAttribute(
                    string $realm,
                    EnsureUserIdentifierAttributeDto $dto
                ): void {
                }
            },
            userEntityConfigs: [],
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('does not have configuration for user entity');
        $bootstrapper->ensureUserIdentifierAttribute(LocalUser::class);
    }

    public function testBootstrapCreatesTheIdentifierOnceThenSyncsTheOtherAttributes(): void
    {
        $serviceSpy = new CapturingUserIdentifierAttributeService();
        $bootstrapper = new KeycloakBootstrapper(
            userIdentifierAttributeService: $serviceSpy,
            userEntityConfigs: [
                new UserEntityConfig(
                    realm: 'users-realm',
                    className: LocalUser::class,
                    attributesMap: [
                        [
                            'property' => 'id',
                            'attribute_name' => 'local-user-id',
                            'jwt_claim_name' => null,
                            'create_if_missing' => false,
                        ],
                        [
                            'property' => 'firstName',
                            'attribute_name' => 'profile-first-name',
                            'jwt_claim_name' => 'profile_first_name',
                            'create_if_missing' => true,
                        ],
                        [
                            'property' => 'lastName',
                            'attribute_name' => 'profile-last-name',
                            'jwt_claim_name' => null,
                            'create_if_missing' => false,
                        ],
                    ],
                ),
            ],
        );

        $bootstrapper->bootstrap(LocalUser::class);

        self::assertSame([LocalUser::class], $bootstrapper->userEntityClasses());
        self::assertSame(
            [['local-user-id', true], ['profile-first-name', true]],
            array_map(
                static fn (array $call): array => [
                    $call['dto']->getAttributeName(),
                    $call['dto']->shouldCreateIfMissing(),
                ],
                $serviceSpy->calls,
            ),
        );
    }

    private function buildUserEntityConfig(): UserEntityConfig
    {
        return new UserEntityConfig(
            realm: 'users-realm',
            className: LocalUser::class,
            attributesMap: [
                [
                    'property' => 'id',
                    'attribute_name' => 'local-user-id',
                    'jwt_claim_name' => null,
                    'create_if_missing' => false,
                ],
            ],
        );
    }
}
