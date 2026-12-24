<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Service;

use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Throwable;

/**
 * Fetches the signing keys of the realms this application accepts tokens from and stores them in the
 * client's cache pool (ADR 0008 rule 10). Shared by the cron command and the cache warmer.
 *
 * Realms are taken from `security.allowed_issuers` at runtime, because those are usually environment
 * placeholders that are unknown while the container is built.
 */
final readonly class SigningKeyRefresher
{
    /**
     * @param list<string> $allowedIssuers
     */
    public function __construct(
        private KeycloakHttpClientInterface $httpClient,
        private array $allowedIssuers,
    ) {
    }

    /**
     * @return list<string> realm names found in the allowed issuers (`.../realms/{name}`), without duplicates
     */
    public function realms(): array
    {
        $realms = [];
        foreach ($this->allowedIssuers as $issuer) {
            $path = parse_url($issuer, PHP_URL_PATH);
            if (is_string($path) && preg_match('~/realms/([^/]+)/?$~', $path, $matches) === 1) {
                $realms[$matches[1]] = true;
            }
        }

        return array_keys($realms);
    }

    /**
     * @param list<string> $realms
     * @return array<string, Throwable|null> per realm: null on success, the failure otherwise
     */
    public function refresh(array $realms): array
    {
        $results = [];
        foreach ($realms as $realm) {
            try {
                $this->httpClient->refreshSigningKeys(realm: $realm);
                $results[$realm] = null;
            } catch (Throwable $exception) {
                $results[$realm] = $exception;
            }
        }

        return $results;
    }
}
