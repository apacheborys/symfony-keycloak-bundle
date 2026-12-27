<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Event;

use Apacheborys\KeycloakPhpClient\Event\EventFeedCursor;

/** Where keycloak:events:catch-up keeps its place between runs. It must survive deploys. */
interface CatchUpCursorStoreInterface
{
    public function load(string $realm): ?EventFeedCursor;

    public function save(string $realm, EventFeedCursor $cursor): void;
}
