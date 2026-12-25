<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\Service\Stub;

use Apacheborys\KeycloakPhpClient\DTO\Request\Realm\UserProfile\EnsureUserIdentifierAttributeDto;
use Apacheborys\KeycloakPhpClient\Service\KeycloakUserIdentifierAttributeServiceInterface;

final class CapturingUserIdentifierAttributeService implements KeycloakUserIdentifierAttributeServiceInterface
{
    /**
     * @var list<array{realm: string, dto: EnsureUserIdentifierAttributeDto}>
     */
    public array $calls = [];

    public ?string $capturedRealm = null;

    public ?EnsureUserIdentifierAttributeDto $capturedDto = null;

    /**
     * Realms whose calls throw, to simulate a realm the service account cannot manage.
     *
     * @var list<string>
     */
    public array $failingRealms = [];

    #[\Override]
    public function ensureUserIdentifierAttribute(
        string $realm,
        EnsureUserIdentifierAttributeDto $dto,
    ): void {
        $this->capturedRealm = $realm;
        $this->capturedDto = $dto;
        $this->calls[] = [
            'realm' => $realm,
            'dto' => $dto,
        ];

        if (in_array($realm, $this->failingRealms, true)) {
            throw new \RuntimeException(sprintf('HTTP 403 in realm "%s"', $realm));
        }
    }
}
