<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Security;

use Apacheborys\KeycloakBridgeCore\Callsign\CallsignValuePrefixer;
use Apacheborys\KeycloakBridgeCore\Config\UserEntityConfig;
use Apacheborys\KeycloakBridgeCore\Jwt\JwtAuthenticationFailure;
use Apacheborys\KeycloakBridgeCore\Jwt\JwtRequestAuthenticator;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface;
use Apacheborys\SymfonyKeycloakBridgeBundle\Security\Exception\KeycloakJwtAuthenticationException;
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

/**
 * The Symfony face of the core's JwtRequestAuthenticator (keycloak-cluster TDD-005 §4.3): the checks, the logs and
 * the reasons are the core's; this class turns them into a passport, the bundle's exception and a JSON answer.
 */
final class KeycloakJwtAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    private const string FALLBACK_REASON = 'authentication_failed';

    private readonly JwtRequestAuthenticator $authenticator;

    /**
     * The constructor of 0.6, kept: apps build this class by hand too.
     *
     * @param list<string> $allowedIssuers
     * @param list<string> $allowedAudiences
     * @param iterable<UserEntityConfig> $userEntityConfigs
     */
    public function __construct(
        KeycloakJwtAcceptanceServiceInterface $jwtAcceptanceService,
        array $allowedIssuers,
        array $allowedAudiences,
        iterable $userEntityConfigs,
        CallsignValuePrefixer $callsignValuePrefixer,
        private readonly bool $exposeInfrastructureFailureStatus = true,
        ?LoggerInterface $logger = null,
    ) {
        $this->authenticator = new JwtRequestAuthenticator(
            jwtAcceptanceService: $jwtAcceptanceService,
            allowedIssuers: $allowedIssuers,
            allowedAudiences: $allowedAudiences,
            userEntityConfigs: $userEntityConfigs,
            callsignValuePrefixer: $callsignValuePrefixer,
            logger: $logger,
        );
    }

    #[Override]
    public function supports(Request $request): bool
    {
        // Any bearer token is ours to accept or reject: a malformed one fails in authenticate().
        return JwtRequestAuthenticator::bearerToken($request->headers->get('Authorization')) !== null;
    }

    #[Override]
    public function authenticate(Request $request): Passport
    {
        try {
            $token = $this->authenticator->authenticate($request->headers->get('Authorization'));
        } catch (JwtAuthenticationFailure $failure) {
            throw KeycloakJwtAuthenticationException::fromFailure($failure);
        }

        $userIdentifier = $token->getIdentifier();
        $roles = $token->getRoles();
        $rawJwt = $token->getRawToken();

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
}
