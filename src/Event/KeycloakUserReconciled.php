<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Event;

use Apacheborys\KeycloakPhpClient\Entity\KeycloakUser;

/**
 * keycloak:events:reconcile found this user in Keycloak. It says what is, not what happened: update the local copy
 * from it, idempotently (ADR 0013).
 */
final readonly class KeycloakUserReconciled
{
    public function __construct(
        private string $realm,
        private KeycloakUser $user,
    ) {}

    public function getRealm(): string
    {
        return $this->realm;
    }

    public function getUser(): KeycloakUser
    {
        return $this->user;
    }
}
