<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\Event;

use Apacheborys\KeycloakPhpClient\Event\EventFeedCursor;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\CacheCatchUpCursorStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class CacheCatchUpCursorStoreTest extends TestCase
{
    public function testKeepsOneCursorPerRealm(): void
    {
        $store = new CacheCatchUpCursorStore(new ArrayAdapter());
        $cursor = new EventFeedCursor(1_000, ['e-1' => 990]);

        self::assertNull($store->load('demo'));
        $store->save('demo', $cursor);

        self::assertEquals($cursor, $store->load('demo'));
        self::assertNull($store->load('other'));
    }

    public function testIgnoresWhatIsNotACursor(): void
    {
        $pool = new ArrayAdapter();
        $store = new CacheCatchUpCursorStore($pool);
        $store->save('demo', new EventFeedCursor(5));
        $key = (string) array_key_first($pool->getValues());
        self::assertSame('keycloak_bridge.catch_up.' . hash('sha256', 'demo'), $key);

        foreach (['text', ['time' => 'x']] as $junk) {
            $item = $pool->getItem($key);
            $item->set($junk);
            $pool->save($item);

            self::assertNull($store->load('demo'));
        }
    }
}
