<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Event;

use Apacheborys\KeycloakPhpClient\Event\EventFeedCursor;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\CatchUpCursorStoreInterface;

final class InMemoryCursorStore implements CatchUpCursorStoreInterface
{
    /** @var array<string, EventFeedCursor> */
    public array $cursors = [];

    public int $saves = 0;

    public function load(string $realm): ?EventFeedCursor
    {
        return $this->cursors[$realm] ?? null;
    }

    public function save(string $realm, EventFeedCursor $cursor): void
    {
        $this->cursors[$realm] = $cursor;
        ++$this->saves;
    }
}
