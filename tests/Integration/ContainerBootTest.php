<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Integration;

use Apacheborys\KeycloakBridgeCore\Bootstrap\KeycloakBootstrapper;
use Apacheborys\KeycloakBridgeCore\Config\UserEntityConfig;
use Apacheborys\KeycloakBridgeCore\Jwt\JwtRequestAuthenticator;
use Apacheborys\KeycloakBridgeCore\Mapper\LocalEntityMapper;
use Apacheborys\KeycloakPhpClient\DTO\RoleDto;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtVerificationService;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtVerificationServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakService;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakUserIdentifierAttributeServiceInterface;
use Apacheborys\SymfonyKeycloakBridgeBundle\Security\KeycloakJwtAuthenticator;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Kernel\TestKernel;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\CustomMappedUser;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\InMemoryLogger;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\LocalUser;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Mapper\CustomMappedUserMapper;
use Override;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Throwable;

final class ContainerBootTest extends KernelTestCase
{
    /**
     * @var (callable(Throwable): void)|null
     */
    private mixed $previousExceptionHandler = null;

    protected function setUp(): void
    {
        $this->previousExceptionHandler = set_exception_handler(
            static function (Throwable $exception): never {
                throw $exception;
            },
        );
        restore_exception_handler();
        parent::setUp();
    }

    protected function tearDown(): void
    {
        if ($this->previousExceptionHandler !== null) {
            set_exception_handler($this->previousExceptionHandler);
        } else {
            restore_exception_handler();
        }
        parent::tearDown();
    }

    /**
     * @param array<mixed> $options
     */
    #[Override]
    protected static function createKernel(array $options = []): TestKernel
    {
        return new TestKernel(
            'test',
            true,
            (bool) ($options['expose_infrastructure_failure_status'] ?? true),
        );
    }

    public function testContainerProvidesKeycloakService(): void
    {
        self::bootKernel();

        $container = self::getContainer();
        $service = $container->get(KeycloakServiceInterface::class);

        self::assertInstanceOf(KeycloakService::class, $service);
        self::assertSame($container->get(KeycloakService::class), $service);

        self::assertTrue($container->has(KeycloakServiceInterface::class));
        self::assertTrue($container->has(KeycloakHttpClientInterface::class));
        self::assertTrue($container->has(KeycloakJwtVerificationServiceInterface::class));
        self::assertTrue($container->has(KeycloakUserIdentifierAttributeServiceInterface::class));
        self::assertTrue($container->has(KeycloakJwtAuthenticator::class));
        self::assertTrue($container->has(KeycloakBootstrapper::class));
        self::assertInstanceOf(KeycloakJwtAuthenticator::class, $container->get(KeycloakJwtAuthenticator::class));
        self::assertInstanceOf(KeycloakBootstrapper::class, $container->get(KeycloakBootstrapper::class));
    }

    public function testBootstrapCommandIsRegistered(): void
    {
        $application = new Application(self::bootKernel());

        self::assertSame('keycloak:bootstrap', $application->find('keycloak:bootstrap')->getName());
    }

    public function testContainerSeparatesAcceptanceAndTechnicalVerificationContracts(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $acceptance = $container->get(KeycloakJwtAcceptanceServiceInterface::class);
        $verification = $container->get(KeycloakJwtVerificationServiceInterface::class);

        self::assertSame($container->get(KeycloakServiceInterface::class), $acceptance);
        self::assertInstanceOf(KeycloakJwtVerificationService::class, $verification);
        self::assertNotSame($acceptance, $verification);
        $authenticator = self::coreAuthenticator($container->get(KeycloakJwtAuthenticator::class));
        $acceptanceProperty = new \ReflectionProperty($authenticator, 'jwtAcceptanceService');
        $issuerProperty = new \ReflectionProperty($authenticator, 'allowedIssuers');
        $audienceProperty = new \ReflectionProperty($authenticator, 'allowedAudiences');
        self::assertSame($acceptance, $acceptanceProperty->getValue($authenticator));
        self::assertSame(['https://example.test/realms/users-realm'], $issuerProperty->getValue($authenticator));
        self::assertSame(['bridge-api'], $audienceProperty->getValue($authenticator));
    }

    public function testContainerInjectsConfiguredLoggerIntoAuthenticator(): void
    {
        self::bootKernel();

        $container = self::getContainer();
        $authenticator = self::coreAuthenticator($container->get(KeycloakJwtAuthenticator::class));
        $reflectionProperty = new \ReflectionProperty($authenticator, 'logger');
        $logger = $reflectionProperty->getValue($authenticator);

        self::assertInstanceOf(InMemoryLogger::class, $logger);
        self::assertSame($container->get('test.logger'), $logger);
    }

    public function testContainerDefaultsToExposingInfrastructureFailureStatus(): void
    {
        self::bootKernel();

        $container = self::getContainer();
        $authenticator = $container->get(KeycloakJwtAuthenticator::class);
        $reflectionProperty = new \ReflectionProperty($authenticator, 'exposeInfrastructureFailureStatus');

        self::assertTrue($reflectionProperty->getValue($authenticator));
    }

    public function testUserEntityRealmMapping(): void
    {
        self::bootKernel();

        $container = self::getContainer();
        /**
         * @var LocalEntityMapper $mapper
         */
        $mapper = $container->get(LocalEntityMapper::class);

        $user = new LocalUser(roles: ['ROLE_USER', 'ROLE_ADMIN']);
        self::assertTrue($mapper->support($user));

        $dto = $mapper->prepareLocalUserForKeycloakUserCreation($user);
        self::assertSame('users-realm', $dto->getRealm());
        self::assertSame(
            [
                'local-user-id' => ['bridge.58f5b67f-bcf4-4d12-86a3-a54f7704f326'],
                'profile-first-name' => ['bridge.Local'],
            ],
            $dto->getAttributes(),
        );

        $rolesDto = $mapper->prepareLocalUserRolesForKeycloakUserCreation(
            $user,
            [
                new RoleDto(
                    name: 'bridge.payment.ROLE_USER.svc',
                    id: Uuid::fromString('a7d9fd61-1f20-4d69-9f8f-af72784b9a02'),
                ),
                new RoleDto(
                    name: 'bridge.payment.ROLE_ADMIN.svc',
                    id: Uuid::fromString('7ae8eba6-f101-45a5-9f9e-a77032410cc5'),
                ),
            ],
        );

        self::assertSame('users-realm', $rolesDto->getRealm());
        self::assertNotNull($rolesDto->getRoles());
        self::assertCount(2, $rolesDto->getRoles());
        self::assertSame('bridge.payment.ROLE_USER.svc', $rolesDto->getRoles()[0]->getName());
        self::assertSame('bridge.payment.ROLE_ADMIN.svc', $rolesDto->getRoles()[1]->getName());
    }

    public function testMapperReturnsConfiguredLocalUserIdAttribute(): void
    {
        self::bootKernel();

        $container = self::getContainer();
        /**
         * @var LocalEntityMapper $mapper
         */
        $mapper = $container->get(LocalEntityMapper::class);

        $attribute = $mapper->getLocalUserIdAttribute(new LocalUser());

        self::assertSame('local-user-id', $attribute->getAttributeName());
        self::assertSame(['bridge.58f5b67f-bcf4-4d12-86a3-a54f7704f326'], $attribute->getNormalizedValues());
    }

    public function testCustomMapperConfigurationOverridesDefaultMapperSupport(): void
    {
        self::bootKernel();

        $container = self::getContainer();
        /**
         * @var LocalEntityMapper $localEntityMapper
         */
        $localEntityMapper = $container->get(LocalEntityMapper::class);
        /**
         * @var CustomMappedUserMapper $customMapper
         */
        $customMapper = $container->get(CustomMappedUserMapper::class);

        $customUser = new CustomMappedUser();
        $defaultUser = new LocalUser();

        self::assertFalse($localEntityMapper->support($customUser));
        self::assertTrue($customMapper->support($customUser));
        self::assertTrue($localEntityMapper->support($defaultUser));
    }

    public function testUserEntityConfigResolvesConfiguredIdentifierField(): void
    {
        $userEntityConfig = new UserEntityConfig(
            realm: 'users-realm',
            className: LocalUser::class,
            attributesMap: [
                [
                    'property' => 'id',
                    'attribute_name' => 'local-user-id',
                    'jwt_claim_name' => null,
                    'create_if_missing' => true,
                    'required' => [
                        'roles' => ['admin'],
                        'scopes' => ['openid'],
                    ],
                ],
                [
                    'property' => 'firstName',
                    'attribute_name' => 'profile-first-name',
                    'jwt_claim_name' => null,
                    'create_if_missing' => true,
                    'required' => false,
                ],
            ],
        );

        self::assertCount(2, $userEntityConfig->getAttributeConfigs());
        self::assertSame(['local-user-id', 'local_user_id'], $userEntityConfig->getUserIdentifierJwtClaimNames());
        self::assertSame(
            ['roles' => ['admin'], 'scopes' => ['openid']],
            $userEntityConfig->getUserIdentifierAttributeConfig()->getRequirement()?->getRule()?->toArray(),
        );
        self::assertSame(
            'local-user-id',
            $userEntityConfig->buildEnsureUserIdentifierAttributeDto()->getAttributeName(),
        );
        self::assertSame(
            [
                'local-user-id' => '58f5b67f-bcf4-4d12-86a3-a54f7704f326',
                'profile-first-name' => 'Local',
            ],
            $userEntityConfig->resolveMappedAttributes(new LocalUser()),
        );
    }

    public function testUserEntityDeletionMapping(): void
    {
        self::bootKernel();

        $container = self::getContainer();
        /**
         * @var LocalEntityMapper $mapper
         */
        $mapper = $container->get(LocalEntityMapper::class);

        $user = new LocalUser();
        $dto = $mapper->prepareLocalUserForKeycloakUserDeletion($user);

        self::assertSame('users-realm', $dto->getRealm());
        self::assertNotNull($dto->getUserId());
        self::assertSame($user->getKeycloakId(), $dto->getUserId()->toString());
        self::assertSame($user->getId(), $dto->getLocalUserId());
    }

    public function testUserEntityDeletionMappingWithoutKeycloakIdStillCarriesLocalUserId(): void
    {
        self::bootKernel();

        $container = self::getContainer();
        /**
         * @var LocalEntityMapper $mapper
         */
        $mapper = $container->get(LocalEntityMapper::class);

        $user = new LocalUser(keycloakId: null);
        $dto = $mapper->prepareLocalUserForKeycloakUserDeletion($user);

        self::assertSame('users-realm', $dto->getRealm());
        self::assertNull($dto->getUserId());
        self::assertSame($user->getId(), $dto->getLocalUserId());
    }

    public function testUserEntityLoginMapping(): void
    {
        self::bootKernel();

        $container = self::getContainer();
        /**
         * @var LocalEntityMapper $mapper
         */
        $mapper = $container->get(LocalEntityMapper::class);
        $user = new LocalUser();

        $dto = $mapper->prepareLocalUserForKeycloakLoginUser($user, 'secret-password');
        $formParams = $dto->toFormParams();

        self::assertSame('password', $formParams['grant_type']);
        self::assertSame('bridge-client', $formParams['client_id']);
        self::assertSame('bridge-secret', $formParams['client_secret']);
        self::assertSame($user->getUsername(), $formParams['username']);
        self::assertSame('secret-password', $formParams['password']);
    }

    public function testUserEntityUpdateDiffMapping(): void
    {
        self::bootKernel();

        $container = self::getContainer();
        /**
         * @var LocalEntityMapper $mapper
         */
        $mapper = $container->get(LocalEntityMapper::class);

        $oldUser = new LocalUser(
            email: 'before@example.test',
            firstName: 'Before',
            roles: ['ROLE_USER'],
        );
        $newUser = new LocalUser(
            email: 'after@example.test',
            firstName: 'After',
            localIdentifier: 'updated-local-user-reference',
            roles: ['ROLE_USER', 'ROLE_ADMIN'],
        );

        $dto = $mapper->prepareLocalUserDiffForKeycloakUserUpdate(
            oldUserVersion: $oldUser,
            newUserVersion: $newUser,
        );

        self::assertSame('users-realm', $dto->getRealm());
        self::assertNotNull($dto->getUserId());
        self::assertSame($newUser->getKeycloakId(), $dto->getUserId()->toString());
        self::assertSame($newUser->getId(), $dto->getLocalUserId());
        self::assertSame('after@example.test', $dto->getProfile()->getEmail());
        self::assertSame(
            [
                'local-user-id' => ['bridge.58f5b67f-bcf4-4d12-86a3-a54f7704f326'],
                'profile-first-name' => ['bridge.After'],
            ],
            $dto->getProfile()->getAttributes(),
        );

        $rolesDto = $mapper->prepareLocalUserRolesForKeycloakUserUpdate(
            oldUserVersion: $oldUser,
            newUserVersion: $newUser,
            availableRoles: [
                new RoleDto(
                    name: 'bridge.payment.ROLE_USER.svc',
                    id: Uuid::fromString('ebec7392-12ea-4d6a-b55a-6d17644f17c2'),
                ),
                new RoleDto(
                    name: 'bridge.payment.ROLE_ADMIN.svc',
                    id: Uuid::fromString('2af3f4de-0251-4be3-9f33-ce4f3ce69a01'),
                ),
            ],
        );

        self::assertSame('users-realm', $rolesDto->getRealm());
        self::assertNotNull($rolesDto->getRoles());
        self::assertCount(2, $rolesDto->getRoles());
        self::assertSame('bridge.payment.ROLE_USER.svc', $rolesDto->getRoles()[0]->getName());
        self::assertSame('bridge.payment.ROLE_ADMIN.svc', $rolesDto->getRoles()[1]->getName());
    }

    /**
     * The bundle's authenticator wraps the core's, which holds the acceptance settings (TDD-005 §4.3).
     */
    private static function coreAuthenticator(mixed $authenticator): JwtRequestAuthenticator
    {
        self::assertInstanceOf(KeycloakJwtAuthenticator::class, $authenticator);
        $core = new \ReflectionProperty($authenticator, 'authenticator')->getValue($authenticator);
        self::assertInstanceOf(JwtRequestAuthenticator::class, $core);

        return $core;
    }
}
