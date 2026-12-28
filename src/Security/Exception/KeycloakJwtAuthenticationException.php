<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Security\Exception;

use Apacheborys\KeycloakBridgeCore\Jwt\JwtAuthenticationFailure;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakAuthenticationException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakAuthorizationException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakInvalidResponseException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakRateLimitException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakServerException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakTransportException;
use Override;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Throwable;

final class KeycloakJwtAuthenticationException extends AuthenticationException
{
    public const string REASON_TOKEN_NOT_PROVIDED = 'token_not_provided';
    public const string REASON_MALFORMED_TOKEN = 'malformed_token';
    public const string REASON_UNSUPPORTED_ISSUER = 'unsupported_issuer';
    public const string REASON_TOKEN_VALIDATION_FAILED = 'token_validation_failed';
    /** @deprecated since 0.5.3, not emitted (see signatureValidationFailed()). Removed in 0.8.0. */
    public const string REASON_SIGNATURE_VALIDATION_FAILED = 'signature_validation_failed';
    public const string REASON_IDENTIFIER_CLAIM_MISSING = 'identifier_claim_missing';
    public const string REASON_KEYCLOAK_AUTHENTICATION_FAILED = 'keycloak_authentication_failed';
    public const string REASON_KEYCLOAK_AUTHORIZATION_FAILED = 'keycloak_authorization_failed';
    public const string REASON_KEYCLOAK_UNAVAILABLE = 'keycloak_unavailable';
    public const string REASON_KEYCLOAK_RATE_LIMITED = 'keycloak_rate_limited';
    public const string REASON_KEYCLOAK_INVALID_RESPONSE = 'keycloak_invalid_response';

    private readonly string $messageKey;

    public function __construct(
        string $messageKey,
        private readonly string $reasonCode,
        private readonly int $statusCode,
        ?Throwable $previous = null,
    ) {
        parent::__construct(message: $messageKey, previous: $previous);

        $this->messageKey = $messageKey;
    }

    public static function tokenNotProvided(): self
    {
        return new self(
            messageKey: 'JWT bearer token was not provided.',
            reasonCode: self::REASON_TOKEN_NOT_PROVIDED,
            statusCode: Response::HTTP_UNAUTHORIZED,
        );
    }

    public static function malformedToken(?Throwable $previous = null): self
    {
        return new self(
            messageKey: 'Malformed JWT token.',
            reasonCode: self::REASON_MALFORMED_TOKEN,
            statusCode: Response::HTTP_UNAUTHORIZED,
            previous: $previous,
        );
    }

    public static function unsupportedIssuer(): self
    {
        return new self(
            messageKey: 'JWT issuer is not supported.',
            reasonCode: self::REASON_UNSUPPORTED_ISSUER,
            statusCode: Response::HTTP_UNAUTHORIZED,
        );
    }

    public static function tokenValidationFailed(): self
    {
        return new self(
            messageKey: 'JWT validation failed.',
            reasonCode: self::REASON_TOKEN_VALIDATION_FAILED,
            statusCode: Response::HTTP_UNAUTHORIZED,
        );
    }

    /**
     * @deprecated since 0.5.3, not emitted: a bad signature is reported as token_validation_failed. Removed in 0.8.0.
     */
    public static function signatureValidationFailed(): self
    {
        return new self(
            messageKey: 'JWT signature validation failed.',
            reasonCode: self::REASON_SIGNATURE_VALIDATION_FAILED,
            statusCode: Response::HTTP_UNAUTHORIZED,
        );
    }

    public static function identifierClaimMissing(): self
    {
        return new self(
            messageKey: 'Configured JWT user identifier attribute is missing.',
            reasonCode: self::REASON_IDENTIFIER_CLAIM_MISSING,
            statusCode: Response::HTTP_UNAUTHORIZED,
        );
    }

    /**
     * The core's failure as this exception: the same message, reason and status. The previous exception is the
     * failure's own (the client's exception or the parse error), as when the bundle raised it itself.
     */
    public static function fromFailure(JwtAuthenticationFailure $failure): self
    {
        return new self(
            messageKey: $failure->getReason()->message(),
            reasonCode: $failure->getReason()->value,
            statusCode: $failure->statusCode(),
            previous: $failure->getPrevious(),
        );
    }

    public static function fromKeycloakException(KeycloakException $exception): self
    {
        return match (true) {
            $exception instanceof KeycloakAuthenticationException => new self(
                messageKey: 'Keycloak authentication failed.',
                reasonCode: self::REASON_KEYCLOAK_AUTHENTICATION_FAILED,
                statusCode: Response::HTTP_UNAUTHORIZED,
                previous: $exception,
            ),
            $exception instanceof KeycloakAuthorizationException => new self(
                messageKey: 'Keycloak authorization failed.',
                reasonCode: self::REASON_KEYCLOAK_AUTHORIZATION_FAILED,
                statusCode: Response::HTTP_FORBIDDEN,
                previous: $exception,
            ),
            $exception instanceof KeycloakRateLimitException => new self(
                messageKey: 'Keycloak rate limit exceeded.',
                reasonCode: self::REASON_KEYCLOAK_RATE_LIMITED,
                statusCode: Response::HTTP_TOO_MANY_REQUESTS,
                previous: $exception,
            ),
            $exception instanceof KeycloakInvalidResponseException => new self(
                messageKey: 'Keycloak returned an invalid response.',
                reasonCode: self::REASON_KEYCLOAK_INVALID_RESPONSE,
                statusCode: Response::HTTP_BAD_GATEWAY,
                previous: $exception,
            ),
            $exception instanceof KeycloakTransportException,
            $exception instanceof KeycloakServerException => new self(
                messageKey: 'Keycloak is temporarily unavailable.',
                reasonCode: self::REASON_KEYCLOAK_UNAVAILABLE,
                statusCode: Response::HTTP_SERVICE_UNAVAILABLE,
                previous: $exception,
            ),
            default => new self(
                messageKey: 'Keycloak is temporarily unavailable.',
                reasonCode: self::REASON_KEYCLOAK_UNAVAILABLE,
                statusCode: Response::HTTP_SERVICE_UNAVAILABLE,
                previous: $exception,
            ),
        };
    }

    #[Override]
    public function getMessageKey(): string
    {
        return $this->messageKey;
    }

    public function getReasonCode(): string
    {
        return $this->reasonCode;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    #[Override]
    public function __serialize(): array
    {
        return [
            $this->messageKey,
            $this->reasonCode,
            $this->statusCode,
            parent::__serialize(),
        ];
    }

    /**
     * @param array<mixed> $data what __serialize() wrote
     */
    #[Override]
    public function __unserialize(array $data): void
    {
        [$messageKey, $reasonCode, $statusCode, $parentData] = $data + [null, null, null, null];
        if (!is_string($messageKey) || !is_string($reasonCode) || !is_int($statusCode) || !is_array($parentData)) {
            throw new \UnexpectedValueException('Malformed serialized KeycloakJwtAuthenticationException.');
        }

        $this->messageKey = $messageKey;
        $this->reasonCode = $reasonCode;
        $this->statusCode = $statusCode;
        parent::__unserialize($parentData);
    }
}
