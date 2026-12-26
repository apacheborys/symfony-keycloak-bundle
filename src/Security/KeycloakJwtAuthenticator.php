<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Security;

use Apacheborys\KeycloakPhpClient\Entity\JsonWebToken;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakAuthenticationException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakAuthorizationException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakRateLimitException;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface;
use Apacheborys\SymfonyKeycloakBridgeBundle\Model\UserEntityConfig;
use Apacheborys\SymfonyKeycloakBridgeBundle\Security\Exception\KeycloakJwtAuthenticationException;
use Apacheborys\SymfonyKeycloakBridgeBundle\Service\Internal\CallsignValuePrefixer;
use Override;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

final class KeycloakJwtAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    private const string FALLBACK_REASON = 'authentication_failed';
    private const string KEYCLOAK_JWT_VERIFICATION_FAILED_MESSAGE = 'Keycloak JWT verification failed.';

    /** @var list<string> */
    private readonly array $configuredIdentifierClaimNames;

    /**
     * @param list<string> $allowedIssuers
     * @param list<string> $allowedAudiences
     * @param iterable<UserEntityConfig> $userEntityConfigs
     */
    public function __construct(
        private readonly KeycloakJwtAcceptanceServiceInterface $jwtAcceptanceService,
        private readonly array $allowedIssuers,
        private readonly array $allowedAudiences,
        iterable $userEntityConfigs,
        private readonly CallsignValuePrefixer $callsignValuePrefixer,
        private readonly bool $exposeInfrastructureFailureStatus = true,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $configuredIdentifierClaimNames = [];
        foreach ($userEntityConfigs as $userEntityConfig) {
            foreach ($userEntityConfig->getUserIdentifierJwtClaimNames() as $claimName) {
                $configuredIdentifierClaimNames[$claimName] = true;
            }
        }

        $this->configuredIdentifierClaimNames = array_keys($configuredIdentifierClaimNames);
    }

    #[Override]
    public function supports(Request $request): bool
    {
        // Any bearer token is ours to accept or reject: a malformed one fails in authenticate().
        return $this->extractBearerToken(request: $request) !== null;
    }

    #[Override]
    public function authenticate(Request $request): Passport
    {
        $rawJwt = $this->extractBearerToken(request: $request);
        if ($rawJwt === null) {
            throw KeycloakJwtAuthenticationException::tokenNotProvided();
        }

        try {
            $jwt = JsonWebToken::fromRawToken(rawToken: $rawJwt);
        } catch (\Throwable $exception) {
            throw KeycloakJwtAuthenticationException::malformedToken(previous: $exception);
        }

        if (!in_array($jwt->getPayload()->getIss(), $this->allowedIssuers, true)) {
            $this->logger?->debug('Keycloak JWT acceptance failed: issuer is not allowed.', [
                'jwt_fingerprint' => sha1($rawJwt),
                'reason' => 'issuer_not_allowed',
            ]);

            throw KeycloakJwtAuthenticationException::unsupportedIssuer();
        }

        // Only access tokens. Keycloak signs ID tokens with the same key and issuer; client 0.7 checks this too,
        // and the bundle checks it for older clients.
        if ($jwt->getPayload()->getTyp() !== 'Bearer') {
            $this->logger?->debug('Keycloak JWT acceptance failed: token type is not allowed.', [
                'jwt_fingerprint' => sha1($rawJwt),
                'reason' => 'token_type_not_allowed',
            ]);

            throw KeycloakJwtAuthenticationException::tokenValidationFailed();
        }

        try {
            $verificationResult = $this->verifyTokenAcceptance($rawJwt);
        } catch (KeycloakException $exception) {
            $this->logKeycloakVerificationFailure($exception);

            throw KeycloakJwtAuthenticationException::fromKeycloakException($exception);
        }

        if (!$verificationResult) {
            throw KeycloakJwtAuthenticationException::tokenValidationFailed();
        }

        $userIdentifier = $this->resolveUserIdentifier(jwt: $jwt);
        if ($userIdentifier === null) {
            throw KeycloakJwtAuthenticationException::identifierClaimMissing();
        }

        $roles = $this->extractRoles(jwt: $jwt);

        return new SelfValidatingPassport(
            new UserBadge(
                userIdentifier: $userIdentifier,
                userLoader: static fn(string $_): KeycloakJwtUser => new KeycloakJwtUser(
                    userIdentifier: $userIdentifier,
                    roles: $roles,
                    rawToken: $rawJwt,
                ),
            ),
        );
    }

    #[Override]
    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    #[Override]
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        $statusCode = $exception instanceof KeycloakJwtAuthenticationException
            ? (
                $this->exposeInfrastructureFailureStatus
                    ? $exception->getStatusCode()
                    : Response::HTTP_UNAUTHORIZED
            )
            : Response::HTTP_UNAUTHORIZED;
        $reason = $exception instanceof KeycloakJwtAuthenticationException
            ? $exception->getReasonCode()
            : self::FALLBACK_REASON;

        return new JsonResponse(
            data: [
                'message' => 'Authentication failed.',
                'reason' => $reason,
            ],
            status: $statusCode,
        );
    }

    #[Override]
    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return new JsonResponse(
            data: [
                'message' => 'Authentication required.',
            ],
            status: Response::HTTP_UNAUTHORIZED,
        );
    }

    /**
     * @return ?non-empty-string
     */
    private function resolveUserIdentifier(JsonWebToken $jwt): ?string
    {
        foreach ($this->configuredIdentifierClaimNames as $claimName) {
            if (!$jwt->getPayload()->hasClaim($claimName)) {
                continue;
            }

            $claimValue = $jwt->getPayload()->getClaim($claimName);
            if (is_string($claimValue)) {
                $normalizedClaimValue = trim($claimValue);
                if ($normalizedClaimValue !== '') {
                    $strippedClaimValue = $this->callsignValuePrefixer->strip($normalizedClaimValue);
                    if ($strippedClaimValue !== '') {
                        return $strippedClaimValue;
                    }
                }

                continue;
            }

            if (is_int($claimValue) || is_float($claimValue)) {
                return (string) $claimValue;
            }
        }

        return null;
    }

    /**
     * Realm and client roles as the token carries them. The client checks that both are lists of strings
     * (JwtPayload, 0.5.1); KeycloakJwtUser trims, deduplicates and falls back to ROLE_USER.
     *
     * @return list<string>
     */
    private function extractRoles(JsonWebToken $jwt): array
    {
        $roles = $jwt->getPayload()->getRealmAccess()['roles'];
        foreach ($jwt->getPayload()->getResourceAccess() as $resourceAccess) {
            $roles = [...$roles, ...$resourceAccess['roles']];
        }

        return $roles;
    }

    private function extractBearerToken(Request $request): ?string
    {
        $header = (string) $request->headers->get('Authorization');
        if (preg_match('/^Bearer\s+(.+)$/i', $header, $matches) !== 1) {
            return null;
        }

        $token = trim($matches[1]);
        if ($token === '') {
            return null;
        }

        return $token;
    }

    /**
     * Custom acceptance services can propagate upstream exceptions even though
     * the default client implementation reports verification failures as false
     * (KeycloakException; not declared by the interface, so not as @throws here).
     */
    private function verifyTokenAcceptance(string $rawJwt): bool
    {
        return $this->jwtAcceptanceService->verifyJwt(
            jwt: $rawJwt,
            allowedIssuers: $this->allowedIssuers,
            allowedAudiences: $this->allowedAudiences,
        );
    }

    private function logKeycloakVerificationFailure(KeycloakException $exception): void
    {
        if ($this->logger === null) {
            return;
        }

        $context = $exception->getContext();
        $logContext = [
            'method' => $context->getMethod(),
            'uri' => $context->getUri(),
            'status_code' => $context->getStatusCode(),
            'keycloak_error' => self::sanitizeLogValue($context->getKeycloakError()),
            'keycloak_error_description' => self::sanitizeLogValue($context->getKeycloakErrorDescription()),
            'correlation_id' => self::sanitizeLogValue($context->getCorrelationId()),
            'exception_class' => $exception::class,
        ];

        if (
            $exception instanceof KeycloakAuthenticationException
            || $exception instanceof KeycloakAuthorizationException
            || $exception instanceof KeycloakRateLimitException
        ) {
            $this->logger->warning(self::KEYCLOAK_JWT_VERIFICATION_FAILED_MESSAGE, $logContext);

            return;
        }

        $this->logger->error(self::KEYCLOAK_JWT_VERIFICATION_FAILED_MESSAGE, $logContext);
    }

    private static function sanitizeLogValue(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        $sanitizedValue = $value;
        $patterns = [
            '/Authorization\s*:\s*Bearer\s+\S+/i' => '[redacted credentials]',
            '/\bBearer\s+\S+/i' => '[redacted credentials]',
            '/\b(client_secret|refresh_token|access_token|password)\b\s*[:=]\s*\S+/i' => '$1=[redacted]',
            '/\b[A-Za-z0-9\-_]+\.[A-Za-z0-9\-_]+\.[A-Za-z0-9\-_]+\b/' => '[redacted jwt]',
            '/\bAuthorization\b/i' => 'redacted',
            '/\bBearer\b/i' => 'redacted',
            '/\bclient_secret\b/i' => 'redacted',
            '/\brefresh_token\b/i' => 'redacted',
            '/\baccess_token\b/i' => 'redacted',
            '/\bpassword\b/i' => 'redacted',
        ];

        foreach ($patterns as $pattern => $replacement) {
            $sanitizedValue = (string) preg_replace($pattern, $replacement, $sanitizedValue);
        }

        return $sanitizedValue;
    }
}
