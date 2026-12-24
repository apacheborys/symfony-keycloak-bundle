<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\CacheWarmer;

use Apacheborys\SymfonyKeycloakBridgeBundle\Service\SigningKeyRefresher;
use Override;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;

/**
 * Fetches the signing keys during `cache:warmup` / `cache:clear`, so the first requests after a deploy
 * find them in the pool instead of fetching or waiting (ADR 0008 Addendum 1).
 *
 * Optional and never failing: a build or deploy without access to Keycloak must still succeed. Failures
 * are logged; requests then fetch the keys themselves.
 */
final readonly class SigningKeysCacheWarmer implements CacheWarmerInterface
{
    public function __construct(
        private SigningKeyRefresher $refresher,
        private ?LoggerInterface $logger,
        private bool $poolConfigured,
    ) {
    }

    #[Override]
    public function isOptional(): bool
    {
        return true;
    }

    /**
     * @return list<string>
     */
    #[Override]
    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        if (!$this->poolConfigured) {
            $this->logger?->warning(
                'Keycloak signing keys are not warmed up: keycloak_bridge.cache_pool is null, so keys are cached '
                . 'per process and every PHP-FPM request fetches them. Configure a shared pool.',
            );

            return [];
        }

        foreach ($this->refresher->refresh($this->refresher->realms()) as $realm => $failure) {
            if ($failure !== null) {
                $this->logger?->warning(
                    'Keycloak signing keys could not be warmed up; requests will fetch them.',
                    [
                        'realm' => $realm,
                        'exception_class' => $failure::class,
                        'exception_message' => $failure->getMessage(),
                    ],
                );
            }
        }

        return [];
    }
}
