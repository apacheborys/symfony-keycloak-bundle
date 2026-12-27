<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Event;

/**
 * keycloak:events:reconcile did not find this user in Keycloak, although the application's LocalUserIterator
 * lists it: it was deleted while no event reached the application, or it was never created there.
 */
final readonly class KeycloakUserMissing
{
    public function __construct(
        private string $realm,
        private string $userId,
    ) {}

    public function getRealm(): string
    {
        return $this->realm;
    }

    public function getUserId(): string
    {
        return $this->userId;
    }
}
