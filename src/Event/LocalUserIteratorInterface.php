<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Event;

/**
 * Optional, implemented by the application: the Keycloak user ids it holds locally, so that
 * keycloak:events:reconcile can report the ones missing in Keycloak.
 */
interface LocalUserIteratorInterface
{
    /**
     * @return iterable<string> Keycloak user ids of the realm's local users
     */
    public function keycloakUserIds(string $realm): iterable;
}
