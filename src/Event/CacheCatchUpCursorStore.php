<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Event;

use Apacheborys\KeycloakPhpClient\Event\EventFeedCursor;
use InvalidArgumentException;
use Override;
use Psr\Cache\CacheItemPoolInterface;

/**
 * The default cursor store: one item per realm, without expiry, in a cache pool. Use a pool that persists (Redis,
 * a database), not one that cache:clear empties; otherwise the command stops and asks for a starting point.
 */
final readonly class CacheCatchUpCursorStore implements CatchUpCursorStoreInterface
{
    private const string KEY_PREFIX = 'keycloak_bridge.catch_up.';

    public function __construct(private CacheItemPoolInterface $pool) {}

    #[Override]
    public function load(string $realm): ?EventFeedCursor
    {
        $value = $this->pool->getItem(self::key($realm))->get();
        if (!is_array($value)) {
            return null;
        }

        try {
            return EventFeedCursor::fromArray($value);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    #[Override]
    public function save(string $realm, EventFeedCursor $cursor): void
    {
        $item = $this->pool->getItem(self::key($realm));
        $item->set($cursor->toArray());
        $this->pool->save($item);
    }

    private static function key(string $realm): string
    {
        return self::KEY_PREFIX . hash('sha256', $realm);
    }
}
