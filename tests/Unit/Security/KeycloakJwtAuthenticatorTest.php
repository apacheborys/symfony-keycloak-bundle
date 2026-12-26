<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\Security;

use Apacheborys\KeycloakPhpClient\Exception\KeycloakAuthenticationException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakAuthorizationException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakErrorContext;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakInvalidResponseException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakRateLimitException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakServerException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakTransportException;
use Apacheborys\KeycloakPhpClient\Service\Internal\LocalUserMapperResolver;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtVerificationServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakOidcAuthenticationServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakRealmServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakRoleManagementServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakService;
use Apacheborys\KeycloakPhpClient\Service\KeycloakUserIdentifierAttributeServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakUserManagementServiceInterface;
use Apacheborys\SymfonyKeycloakBridgeBundle\Model\UserEntityConfig;
use Apacheborys\SymfonyKeycloakBridgeBundle\Security\Exception\KeycloakJwtAuthenticationException;
use Apacheborys\SymfonyKeycloakBridgeBundle\Security\KeycloakJwtAuthenticator;
use Apacheborys\SymfonyKeycloakBridgeBundle\Security\KeycloakJwtUser;
use Apacheborys\SymfonyKeycloakBridgeBundle\Service\Internal\CallsignValuePrefixer;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\InMemoryLogger;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\LocalUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

final class KeycloakJwtAuthenticatorTest extends TestCase
{
    public function testSupportsReturnsTrueForJwtFromConfiguredKeycloakIssuer(): void
    {
        $authenticator = $this->createAuthenticator(verificationResult: true);
        $jwt = self::buildJwt(issuer: 'https://example.test/realms/users-realm');

        $request = new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $jwt]);

        self::assertTrue($authenticator->supports($request));
    }

    public function testSupportsReturnsTrueForJwtFromUnexpectedIssuer(): void
    {
        $authenticator = $this->createAuthenticator(verificationResult: true);
        $jwt = self::buildJwt(issuer: 'https://other.example.test/realms/users-realm');

        $request = new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $jwt]);

        self::assertTrue($authenticator->supports($request));
    }

    public function testAuthenticateBuildsSymfonyUserFromJwtClaims(): void
    {
        $authenticator = $this->createAuthenticator(verificationResult: true);
        $jwt = self::buildJwt(
            issuer: 'https://example.test/realms/users-realm',
            preferredUsername: 'alice@example.test',
            realmRoles: ['bridge.payment.ROLE_USER.svc'],
            accountRoles: ['manage-account'],
            additionalPayloadClaims: ['external_user_id' => 'bridge.some-external-user-id'],
        );
        $request = new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $jwt]);

        self::assertTrue($authenticator->supports($request));

        $passport = $authenticator->authenticate($request);

        self::assertInstanceOf(SelfValidatingPassport::class, $passport);
        /** @var UserBadge $badge */
        $badge = $passport->getBadge(UserBadge::class);
        $user = $badge->getUser();

        self::assertInstanceOf(KeycloakJwtUser::class, $user);
        self::assertSame('some-external-user-id', $user->getUserIdentifier());
        self::assertSame(['bridge.payment.ROLE_USER.svc', 'manage-account'], $user->getRoles());
    }

    public function testAuthenticateBuildsSymfonyUserFromConfiguredJwtClaimName(): void
    {
        $authenticator = $this->createAuthenticator(verificationResult: true);
        $jwt = self::buildJwt(
            issuer: 'https://example.test/realms/users-realm',
            preferredUsername: 'alice@example.test',
            additionalPayloadClaims: ['external_user_id_test' => 'bridge.alias-user-id'],
        );
        $request = new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $jwt]);

        self::assertTrue($authenticator->supports($request));

        $passport = $authenticator->authenticate($request);

        self::assertInstanceOf(SelfValidatingPassport::class, $passport);
        /** @var UserBadge $badge */
        $badge = $passport->getBadge(UserBadge::class);
        $user = $badge->getUser();

        self::assertInstanceOf(KeycloakJwtUser::class, $user);
        self::assertSame('alias-user-id', $user->getUserIdentifier());
    }

    public function testAuthenticateThrowsWhenConfiguredIdentifierClaimIsMissing(): void
    {
        $authenticator = $this->createAuthenticator(verificationResult: true);
        $jwt = self::buildJwt(
            issuer: 'https://example.test/realms/users-realm',
            preferredUsername: 'alice@example.test',
        );
        $request = new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $jwt]);

        self::assertTrue($authenticator->supports($request));

        self::assertAuthenticationFailure(
            authenticator: $authenticator,
            request: $request,
            expectedMessage: 'Configured JWT user identifier attribute is missing.',
            expectedReason: KeycloakJwtAuthenticationException::REASON_IDENTIFIER_CLAIM_MISSING,
            expectedStatusCode: Response::HTTP_UNAUTHORIZED,
        );
    }

    public function testAuthenticateThrowsWhenJwtVerificationFails(): void
    {
        $authenticator = $this->createAuthenticator(verificationResult: false);
        $jwt = self::buildJwt(
            issuer: 'https://example.test/realms/users-realm',
            additionalPayloadClaims: ['external_user_id' => 'bridge.some-external-user-id'],
        );
        $request = new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $jwt]);

        self::assertTrue($authenticator->supports($request));

        self::assertAuthenticationFailure(
            authenticator: $authenticator,
            request: $request,
            expectedMessage: 'JWT validation failed.',
            expectedReason: KeycloakJwtAuthenticationException::REASON_TOKEN_VALIDATION_FAILED,
            expectedStatusCode: Response::HTTP_UNAUTHORIZED,
        );
    }

    public function testAuthenticateThrowsWhenJwtIssuerIsUnsupported(): void
    {
        $authenticator = $this->createAuthenticator(verificationResult: true);
        $jwt = self::buildJwt(
            issuer: 'https://other.example.test/realms/users-realm',
            additionalPayloadClaims: ['external_user_id' => 'bridge.some-external-user-id'],
        );
        $request = new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $jwt]);

        self::assertTrue($authenticator->supports($request));

        self::assertAuthenticationFailure(
            authenticator: $authenticator,
            request: $request,
            expectedMessage: 'JWT issuer is not supported.',
            expectedReason: KeycloakJwtAuthenticationException::REASON_UNSUPPORTED_ISSUER,
            expectedStatusCode: Response::HTTP_UNAUTHORIZED,
        );
    }

    public function testAuthenticateRejectsATokenThatIsNotAnAccessToken(): void
    {
        $acceptance = $this->createMock(KeycloakJwtAcceptanceServiceInterface::class);
        $acceptance->expects(self::never())->method('verifyJwt');
        $authenticator = $this->createAuthenticator(verificationResult: true, acceptanceService: $acceptance);
        // An ID token: same issuer and key as an access token, but typ "ID".
        $jwt = self::buildJwt(
            issuer: 'https://example.test/realms/users-realm',
            additionalPayloadClaims: ['typ' => 'ID', 'external_user_id' => 'bridge.some-external-user-id'],
        );
        $request = new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $jwt]);

        self::assertAuthenticationFailure(
            authenticator: $authenticator,
            request: $request,
            expectedMessage: 'JWT validation failed.',
            expectedReason: KeycloakJwtAuthenticationException::REASON_TOKEN_VALIDATION_FAILED,
            expectedStatusCode: Response::HTTP_UNAUTHORIZED,
        );
    }

    public function testAuthenticateThrowsWhenJwtIsMalformed(): void
    {
        $authenticator = $this->createAuthenticator(verificationResult: true);
        $request = new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer not-a-jwt']);

        self::assertTrue($authenticator->supports($request));

        self::assertAuthenticationFailure(
            authenticator: $authenticator,
            request: $request,
            expectedMessage: 'Malformed JWT token.',
            expectedReason: KeycloakJwtAuthenticationException::REASON_MALFORMED_TOKEN,
            expectedStatusCode: Response::HTTP_UNAUTHORIZED,
        );
    }

    public function testTransportExceptionProducesControlledFailureResponseByDefault(): void
    {
        $rawJwt = self::buildJwt(
            issuer: 'https://example.test/realms/users-realm',
            additionalPayloadClaims: ['external_user_id' => 'bridge.some-external-user-id'],
        );
        $authenticator = $this->createAuthenticator(
            verificationResult: new KeycloakTransportException(
                new KeycloakErrorContext(
                    method: 'GET',
                    uri: 'https://example.test/protocol/openid-connect/certs?client_secret=secret&foo=bar',
                    statusCode: 503,
                    responseBody: 'sensitive response body',
                    keycloakError: 'Bearer ' . $rawJwt,
                ),
            ),
        );
        $request = new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $rawJwt]);

        self::assertTrue($authenticator->supports($request));

        $exception = self::catchAuthenticationFailure(
            authenticator: $authenticator,
            request: $request,
        );

        self::assertSame('Keycloak is temporarily unavailable.', $exception->getMessageKey());
        self::assertSame(KeycloakJwtAuthenticationException::REASON_KEYCLOAK_UNAVAILABLE, $exception->getReasonCode());
        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $exception->getStatusCode());
        self::assertStringNotContainsString($rawJwt, $exception->getMessage());
        self::assertStringNotContainsString('Bearer', $exception->getMessage());

        $response = $authenticator->onAuthenticationFailure($request, $exception);

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        self::assertSame(
            [
                'message' => 'Authentication failed.',
                'reason' => KeycloakJwtAuthenticationException::REASON_KEYCLOAK_UNAVAILABLE,
            ],
            json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );

        $content = (string) $response->getContent();
        self::assertStringNotContainsString($rawJwt, $content);
        self::assertStringNotContainsString('Bearer', $content);
        self::assertStringNotContainsString('client_secret', $content);
        self::assertStringNotContainsString('sensitive response body', $content);
    }

    public function testOnAuthenticationFailureUsesBridgeExceptionStatusAndReasonCode(): void
    {
        $authenticator = $this->createAuthenticator(verificationResult: true);
        $response = $authenticator->onAuthenticationFailure(
            new Request(),
            KeycloakJwtAuthenticationException::fromKeycloakException(
                new KeycloakTransportException(
                    new KeycloakErrorContext(
                        method: 'GET',
                        uri: 'https://example.test/protocol/openid-connect/certs?client_secret=secret',
                        statusCode: 503,
                        responseBody: 'sensitive response body',
                    ),
                ),
            ),
        );

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        self::assertSame(
            [
                'message' => 'Authentication failed.',
                'reason' => KeycloakJwtAuthenticationException::REASON_KEYCLOAK_UNAVAILABLE,
            ],
            json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testOnAuthenticationFailureReturns503ForKeycloakServerException(): void
    {
        $response = $this->authenticateAndRenderFailureResponse(
            new KeycloakServerException(
                new KeycloakErrorContext(
                    method: 'GET',
                    uri: 'https://example.test/protocol/openid-connect/certs?client_secret=secret',
                    statusCode: 503,
                    responseBody: 'sensitive response body',
                ),
            ),
        );

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        self::assertSame(
            [
                'message' => 'Authentication failed.',
                'reason' => KeycloakJwtAuthenticationException::REASON_KEYCLOAK_UNAVAILABLE,
            ],
            json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testOnAuthenticationFailureReturns429ForKeycloakRateLimitException(): void
    {
        $response = $this->authenticateAndRenderFailureResponse(
            new KeycloakRateLimitException(
                new KeycloakErrorContext(
                    method: 'GET',
                    uri: 'https://example.test/protocol/openid-connect/certs?client_secret=secret',
                    statusCode: 429,
                    responseBody: 'sensitive response body',
                ),
            ),
        );

        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response->getStatusCode());
        self::assertSame(
            [
                'message' => 'Authentication failed.',
                'reason' => KeycloakJwtAuthenticationException::REASON_KEYCLOAK_RATE_LIMITED,
            ],
            json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testOnAuthenticationFailureReturns502ForKeycloakInvalidResponseException(): void
    {
        $response = $this->authenticateAndRenderFailureResponse(
            new KeycloakInvalidResponseException(
                new KeycloakErrorContext(
                    method: 'GET',
                    uri: 'https://example.test/protocol/openid-connect/certs?client_secret=secret',
                    statusCode: 502,
                    responseBody: 'sensitive response body',
                ),
            ),
        );

        self::assertSame(Response::HTTP_BAD_GATEWAY, $response->getStatusCode());
        self::assertSame(
            [
                'message' => 'Authentication failed.',
                'reason' => KeycloakJwtAuthenticationException::REASON_KEYCLOAK_INVALID_RESPONSE,
            ],
            json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testOnAuthenticationFailureReturns403ForKeycloakAuthorizationException(): void
    {
        $response = $this->authenticateAndRenderFailureResponse(
            new KeycloakAuthorizationException(
                new KeycloakErrorContext(
                    method: 'GET',
                    uri: 'https://example.test/protocol/openid-connect/certs?client_secret=secret',
                    statusCode: 403,
                    responseBody: 'sensitive response body',
                ),
            ),
        );

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(
            [
                'message' => 'Authentication failed.',
                'reason' => KeycloakJwtAuthenticationException::REASON_KEYCLOAK_AUTHORIZATION_FAILED,
            ],
            json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testOnAuthenticationFailureReturns401ForKeycloakAuthenticationException(): void
    {
        $response = $this->authenticateAndRenderFailureResponse(
            new KeycloakAuthenticationException(
                new KeycloakErrorContext(
                    method: 'GET',
                    uri: 'https://example.test/protocol/openid-connect/certs?client_secret=secret',
                    statusCode: 401,
                    responseBody: 'sensitive response body',
                ),
            ),
        );

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(
            [
                'message' => 'Authentication failed.',
                'reason' => KeycloakJwtAuthenticationException::REASON_KEYCLOAK_AUTHENTICATION_FAILED,
            ],
            json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testAuthenticationFailureResponseDoesNotIncludeRawJwt(): void
    {
        $authenticator = $this->createAuthenticator(verificationResult: true);
        $rawJwt = 'header.payload.signature';
        $request = new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $rawJwt]);

        self::assertTrue($authenticator->supports($request));

        $response = $authenticator->onAuthenticationFailure(
            $request,
            self::catchAuthenticationFailure(
                authenticator: $authenticator,
                request: $request,
            ),
        );

        $content = (string) $response->getContent();

        self::assertStringNotContainsString($rawJwt, $content);
        self::assertStringNotContainsString('Bearer', $content);
    }

    public function testAuthenticateLogsSafeContextWhenVerificationThrowsKeycloakServerException(): void
    {
        $logger = new InMemoryLogger();
        $rawJwt = self::buildJwt(
            issuer: 'https://example.test/realms/users-realm',
            additionalPayloadClaims: ['external_user_id' => 'bridge.some-external-user-id'],
        );
        $authenticator = $this->createAuthenticator(
            verificationResult: new KeycloakServerException(
                new KeycloakErrorContext(
                    method: 'GET',
                    uri: 'https://example.test/protocol/openid-connect/certs?client_secret=secret&foo=bar',
                    statusCode: 503,
                    responseBody: 'sensitive response body',
                    keycloakError: 'Bearer ' . $rawJwt,
                    keycloakErrorDescription: 'Authorization: Bearer ' . $rawJwt,
                    correlationId: 'access_token=secret refresh_token=secret client_secret=secret password=secret',
                ),
            ),
            logger: $logger,
        );
        $request = new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $rawJwt]);

        self::assertTrue($authenticator->supports($request));

        $exception = self::catchAuthenticationFailure(
            authenticator: $authenticator,
            request: $request,
        );

        self::assertSame(KeycloakJwtAuthenticationException::REASON_KEYCLOAK_UNAVAILABLE, $exception->getReasonCode());
        self::assertCount(1, $logger->records);
        self::assertSame(LogLevel::ERROR, $logger->records[0]['level']);
        self::assertSame('Keycloak JWT verification failed.', $logger->records[0]['message']);
        self::assertSame('GET', $logger->records[0]['context']['method']);
        self::assertSame(
            'https://example.test/protocol/openid-connect/certs?client_secret=[redacted]&foo=bar',
            $logger->records[0]['context']['uri'],
        );
        self::assertSame(503, $logger->records[0]['context']['status_code']);
        self::assertSame('[redacted credentials]', $logger->records[0]['context']['keycloak_error']);
        self::assertSame('[redacted credentials]', $logger->records[0]['context']['keycloak_error_description']);
        self::assertSame(KeycloakServerException::class, $logger->records[0]['context']['exception_class']);
        self::assertIsString($logger->records[0]['context']['correlation_id']);
        self::assertStringContainsString('[redacted]', $logger->records[0]['context']['correlation_id']);

        $serializedRecord = json_encode($logger->records[0], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($rawJwt, $serializedRecord);
        self::assertStringNotContainsString('Authorization', $serializedRecord);
        self::assertStringNotContainsString('Bearer', $serializedRecord);
        self::assertStringNotContainsString('client_secret=secret', $serializedRecord);
        self::assertStringNotContainsString('access_token=secret', $serializedRecord);
        self::assertStringNotContainsString('refresh_token=secret', $serializedRecord);
        self::assertStringNotContainsString('password=secret', $serializedRecord);
        self::assertStringNotContainsString('sensitive response body', $serializedRecord);
    }

    public function testOnAuthenticationFailureCanHideInfrastructureFailureStatusWhileKeepingReasonAndLogs(): void
    {
        $logger = new InMemoryLogger();
        $rawJwt = self::buildJwt(
            issuer: 'https://example.test/realms/users-realm',
            additionalPayloadClaims: ['external_user_id' => 'bridge.some-external-user-id'],
        );
        $authenticator = $this->createAuthenticator(
            verificationResult: new KeycloakServerException(
                new KeycloakErrorContext(
                    method: 'GET',
                    uri: 'https://example.test/protocol/openid-connect/certs?client_secret=secret&foo=bar',
                    statusCode: 503,
                    responseBody: 'sensitive response body',
                    keycloakError: 'Bearer ' . $rawJwt,
                    keycloakErrorDescription: 'Authorization: Bearer ' . $rawJwt,
                    correlationId: 'access_token=secret refresh_token=secret client_secret=secret password=secret',
                ),
            ),
            logger: $logger,
            exposeInfrastructureFailureStatus: false,
        );
        $request = new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $rawJwt]);

        self::assertTrue($authenticator->supports($request));

        $exception = self::catchAuthenticationFailure(
            authenticator: $authenticator,
            request: $request,
        );
        $response = $authenticator->onAuthenticationFailure($request, $exception);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(
            [
                'message' => 'Authentication failed.',
                'reason' => KeycloakJwtAuthenticationException::REASON_KEYCLOAK_UNAVAILABLE,
            ],
            json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR),
        );
        self::assertCount(1, $logger->records);
        self::assertSame(LogLevel::ERROR, $logger->records[0]['level']);
        self::assertSame('GET', $logger->records[0]['context']['method']);
        self::assertSame(
            'https://example.test/protocol/openid-connect/certs?client_secret=[redacted]&foo=bar',
            $logger->records[0]['context']['uri'],
        );
        self::assertSame(503, $logger->records[0]['context']['status_code']);
    }

    public function testForwardsExplicitAllowlistsToAcceptanceService(): void
    {
        $jwt = self::buildJwt(
            issuer: 'https://example.test/realms/users-realm',
            additionalPayloadClaims: ['external_user_id' => 'bridge.user-id'],
        );
        $service = $this->createMock(KeycloakJwtAcceptanceServiceInterface::class);
        $service->expects(self::once())->method('verifyJwt')->with(
            $jwt,
            ['https://example.test/realms/users-realm'],
            ['bridge-api'],
        )->willReturn(true);
        $authenticator = $this->createAuthenticator(true, acceptanceService: $service);

        self::assertSame('user-id', $authenticator->authenticate(
            new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $jwt]),
        )->getUser()->getUserIdentifier());
    }

    public function testRejectsAndLogsAnotherRealmOnTrustedHostBeforeCallingAcceptanceService(): void
    {
        $service = $this->createMock(KeycloakJwtAcceptanceServiceInterface::class);
        $service->expects(self::never())->method('verifyJwt');
        $logger = new InMemoryLogger();
        $authenticator = $this->createAuthenticator(true, logger: $logger, acceptanceService: $service);
        $jwt = self::buildJwt(issuer: 'https://example.test/realms/other-realm');

        self::assertAuthenticationFailure(
            authenticator: $authenticator,
            request: new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $jwt]),
            expectedMessage: 'JWT issuer is not supported.',
            expectedReason: KeycloakJwtAuthenticationException::REASON_UNSUPPORTED_ISSUER,
            expectedStatusCode: Response::HTTP_UNAUTHORIZED,
        );
        self::assertSame([
            [
                'level' => LogLevel::DEBUG,
                'message' => 'Keycloak JWT acceptance failed: issuer is not allowed.',
                'context' => [
                    'jwt_fingerprint' => sha1($jwt),
                    'reason' => 'issuer_not_allowed',
                ],
            ],
        ], $logger->records);
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[DataProvider('audienceCases')]
    public function testAuthenticationUsesClientAudiencePolicy(array $claims, bool $accepted): void
    {
        $verification = $this->createMock(KeycloakJwtVerificationServiceInterface::class);
        $verification->expects($accepted ? self::once() : self::never())->method('verifyJwt')->willReturn(true);
        $service = new KeycloakService(
            userManagementService: self::createStub(KeycloakUserManagementServiceInterface::class),
            roleManagementService: self::createStub(KeycloakRoleManagementServiceInterface::class),
            userIdentifierAttributeService: self::createStub(KeycloakUserIdentifierAttributeServiceInterface::class),
            oidcAuthenticationService: self::createStub(KeycloakOidcAuthenticationServiceInterface::class),
            jwtVerificationService: $verification,
            realmService: self::createStub(KeycloakRealmServiceInterface::class),
            mapperResolver: new LocalUserMapperResolver([]),
        );
        $authenticator = $this->createAuthenticator(true, acceptanceService: $service);
        $jwt = self::buildJwt(
            issuer: 'https://example.test/realms/users-realm',
            additionalPayloadClaims: [...$claims, 'external_user_id' => 'bridge.user-id'],
        );
        $request = new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $jwt]);

        if ($accepted) {
            self::assertSame('user-id', $authenticator->authenticate($request)->getUser()->getUserIdentifier());

            return;
        }

        $exception = self::catchAuthenticationFailure($authenticator, $request);
        $response = $authenticator->onAuthenticationFailure($request, $exception);
        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertStringNotContainsString($jwt, (string) $response->getContent());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function audienceCases(): iterable
    {
        yield 'string audience, different requesting client' => [['aud' => 'bridge-api', 'azp' => 'frontend'], true];
        yield 'multiple audiences with a match' => [['aud' => ['account', 'bridge-api']], true];
        yield 'azp cannot replace wrong audience' => [['aud' => 'account', 'azp' => 'bridge-api'], false];
        yield 'azp cannot replace null audience' => [['aud' => null, 'azp' => 'bridge-api'], false];
        yield 'case-sensitive audience' => [['aud' => 'Bridge-Api'], false];
        yield 'empty audiences' => [['aud' => []], false];
        yield 'invalid audience type' => [['aud' => 42], false];
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function authorizationHeaders(): iterable
    {
        yield 'Bearer' => ['Bearer a.b.c', true];
        yield 'scheme in lower case (RFC 9110: case-insensitive)' => ['bearer a.b.c', true];
        yield 'several spaces' => ['Bearer    a.b.c', true];
        yield 'another scheme' => ['Basic dXNlcjpwYXNz', false];
        yield 'scheme not at the start' => ['xBearer a.b.c', false];
        yield 'no token' => ['Bearer ', false];
        yield 'blank token' => ['Bearer     ', false];
        yield 'a line break inside' => ["Bearer a.b.c\nX-Injected: 1", false];
        yield 'empty header' => ['', false];
    }

    #[DataProvider('authorizationHeaders')]
    public function testSupportsOnlyABearerToken(string $header, bool $supported): void
    {
        $request = new Request(server: ['HTTP_AUTHORIZATION' => $header]);

        self::assertSame($supported, $this->createAuthenticator(verificationResult: true)->supports($request));
    }

    public function testAuthenticateVerifiesTheTokenWithoutTheSurroundingSpaces(): void
    {
        $jwt = self::buildJwt(
            issuer: 'https://example.test/realms/users-realm',
            additionalPayloadClaims: ['external_user_id_test' => '  bridge.alice  '],
        );
        $verified = new \ArrayObject();
        $acceptance = new readonly class ($verified) implements KeycloakJwtAcceptanceServiceInterface {
            /** @param \ArrayObject<int, string> $verified */
            public function __construct(private \ArrayObject $verified) {}

            public function verifyJwt(string $jwt, array $allowedIssuers, array $allowedAudiences): bool
            {
                $this->verified[] = $jwt;

                return true;
            }
        };
        $request = new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $jwt . '   ']);

        $passport = $this->createAuthenticator(verificationResult: true, acceptanceService: $acceptance)
            ->authenticate($request);

        self::assertSame([$jwt], $verified->getArrayCopy());
        $user = $passport->getBadge(UserBadge::class);
        self::assertInstanceOf(UserBadge::class, $user);
        self::assertSame('alice', $user->getUserIdentifier(), 'trimmed, then the callsign stripped');
    }

    public function testAnIdentifierThatIsOnlyTheCallsignCountsAsMissing(): void
    {
        $request = new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer ' . self::buildJwt(
            issuer: 'https://example.test/realms/users-realm',
            additionalPayloadClaims: ['external_user_id_test' => 'bridge. '],
        )]);

        $exception = self::catchAuthenticationFailure($this->createAuthenticator(verificationResult: true), $request);

        self::assertSame(
            KeycloakJwtAuthenticationException::identifierClaimMissing()->getReasonCode(),
            $exception->getReasonCode(),
        );
    }

    public function testInfrastructureFailuresExposeTheirStatusByDefault(): void
    {
        $authenticator = new KeycloakJwtAuthenticator(
            jwtAcceptanceService: new readonly class implements KeycloakJwtAcceptanceServiceInterface {
                public function verifyJwt(string $jwt, array $allowedIssuers, array $allowedAudiences): bool
                {
                    throw new KeycloakServerException(
                        new KeycloakErrorContext(method: 'GET', uri: 'https://example.test', statusCode: 500),
                    );
                }
            },
            allowedIssuers: ['https://example.test/realms/users-realm'],
            allowedAudiences: ['bridge-api'],
            userEntityConfigs: [],
            callsignValuePrefixer: new CallsignValuePrefixer('bridge'),
        );
        $request = new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer ' . self::buildJwt(
            issuer: 'https://example.test/realms/users-realm',
        )]);

        $failure = self::catchAuthenticationFailure($authenticator, $request);
        $response = $authenticator->onAuthenticationFailure($request, $failure);

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
    }

    /**
     * @return iterable<string, array{\Throwable, string}>
     */
    public static function keycloakFailuresAndLogLevels(): iterable
    {
        $context = new KeycloakErrorContext(method: 'GET', uri: 'https://example.test', statusCode: 400);

        yield 'authentication' => [new KeycloakAuthenticationException($context), LogLevel::WARNING];
        yield 'authorization' => [new KeycloakAuthorizationException($context), LogLevel::WARNING];
        yield 'rate limit' => [new KeycloakRateLimitException($context), LogLevel::WARNING];
        yield 'server' => [new KeycloakServerException($context), LogLevel::ERROR];
        yield 'transport' => [new KeycloakTransportException($context), LogLevel::ERROR];
        yield 'invalid response' => [new KeycloakInvalidResponseException($context), LogLevel::ERROR];
    }

    /**
     * A rejected or throttled client is a warning; Keycloak or the network failing is an error.
     */
    #[DataProvider('keycloakFailuresAndLogLevels')]
    public function testLogsAKeycloakFailureAtItsLevel(\Throwable $failure, string $level): void
    {
        $logger = new InMemoryLogger();
        $request = new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer ' . self::buildJwt(
            issuer: 'https://example.test/realms/users-realm',
        )]);

        $authenticator = $this->createAuthenticator(verificationResult: $failure, logger: $logger);
        self::catchAuthenticationFailure($authenticator, $request);

        self::assertSame([$level], array_column($logger->records, 'level'));
    }

    private function createAuthenticator(
        bool|\Throwable $verificationResult,
        ?LoggerInterface $logger = null,
        bool $exposeInfrastructureFailureStatus = true,
        ?KeycloakJwtAcceptanceServiceInterface $acceptanceService = null,
    ): KeycloakJwtAuthenticator {
        return new KeycloakJwtAuthenticator(
            jwtAcceptanceService: $acceptanceService ?? new readonly class ($verificationResult) implements
                KeycloakJwtAcceptanceServiceInterface {
                public function __construct(
                    private bool|\Throwable $verificationResult,
                ) {}

                /**
                 * @param list<string> $allowedIssuers
                 * @param list<string> $allowedAudiences
                 */
                public function verifyJwt(string $jwt, array $allowedIssuers, array $allowedAudiences): bool
                {
                    if ($this->verificationResult instanceof \Throwable) {
                        throw $this->verificationResult;
                    }

                    return $this->verificationResult;
                }
            },
            allowedIssuers: ['https://example.test/realms/users-realm'],
            allowedAudiences: ['bridge-api'],
            userEntityConfigs: [
                new UserEntityConfig(
                    realm: 'users-realm',
                    className: LocalUser::class,
                    attributesMap: [
                        [
                            'property' => 'id',
                            'attribute_name' => 'external_user_id',
                            'jwt_claim_name' => 'external_user_id_test',
                            'create_if_missing' => true,
                        ],
                    ],
                ),
            ],
            callsignValuePrefixer: new CallsignValuePrefixer('bridge'),
            exposeInfrastructureFailureStatus: $exposeInfrastructureFailureStatus,
            logger: $logger,
        );
    }

    /**
     * @param list<string> $realmRoles
     * @param list<string> $accountRoles
     * @param array<string, mixed> $additionalPayloadClaims
     */
    private static function buildJwt(
        string $issuer,
        string $preferredUsername = 'local-user',
        array $realmRoles = ['ROLE_USER'],
        array $accountRoles = ['view-profile'],
        array $additionalPayloadClaims = [],
    ): string {
        $header = [
            'alg' => 'RS256',
            'typ' => 'JWT',
            'kid' => 'test-key-id',
        ];

        $now = time();
        $payload = [
            'exp' => $now + 3600,
            'iat' => $now - 60,
            'jti' => '6ed6bdad-4a6f-4e4e-a2b9-8ebf6f354be1',
            'iss' => $issuer,
            'aud' => ['bridge-api'],
            'sub' => '8fb97efd-f1f8-4728-a8e7-84037d2bc688',
            'typ' => 'Bearer',
            'azp' => 'bridge-client',
            'acr' => 1,
            'realm_access' => [
                'roles' => $realmRoles,
            ],
            'resource_access' => [
                'account' => [
                    'roles' => $accountRoles,
                ],
            ],
            'scope' => 'openid profile email',
            'email_verified' => true,
            'preferred_username' => $preferredUsername,
            'clientHost' => '127.0.0.1',
            'clientAddress' => '127.0.0.1',
            'client_id' => 'bridge-client',
        ];
        $payload = [...$payload, ...$additionalPayloadClaims];

        return self::encodeSegment(data: $header)
            . '.'
            . self::encodeSegment(data: $payload)
            . '.signature';
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function encodeSegment(array $data): string
    {
        $encoded = base64_encode(json_encode($data, JSON_THROW_ON_ERROR));

        return rtrim(strtr($encoded, '+/', '-_'), '=');
    }

    private static function assertAuthenticationFailure(
        KeycloakJwtAuthenticator $authenticator,
        Request $request,
        string $expectedMessage,
        string $expectedReason,
        int $expectedStatusCode,
    ): void {
        try {
            $authenticator->authenticate($request);
            self::fail('Expected KeycloakJwtAuthenticationException to be thrown.');
        } catch (KeycloakJwtAuthenticationException $exception) {
            self::assertSame($expectedMessage, $exception->getMessageKey());
            self::assertSame($expectedReason, $exception->getReasonCode());
            self::assertSame($expectedStatusCode, $exception->getStatusCode());
        }
    }

    private function authenticateAndRenderFailureResponse(\Throwable $verificationResult): Response
    {
        $authenticator = $this->createAuthenticator(
            verificationResult: $verificationResult,
        );
        $request = new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer ' . self::buildJwt(
            issuer: 'https://example.test/realms/users-realm',
            additionalPayloadClaims: ['external_user_id' => 'bridge.some-external-user-id'],
        )]);

        self::assertTrue($authenticator->supports($request));

        return $authenticator->onAuthenticationFailure(
            $request,
            self::catchAuthenticationFailure(
                authenticator: $authenticator,
                request: $request,
            ),
        );
    }

    private static function catchAuthenticationFailure(
        KeycloakJwtAuthenticator $authenticator,
        Request $request,
    ): KeycloakJwtAuthenticationException {
        try {
            $authenticator->authenticate($request);
        } catch (KeycloakJwtAuthenticationException $exception) {
            return $exception;
        }

        self::fail('Expected KeycloakJwtAuthenticationException to be thrown.');
    }
}
