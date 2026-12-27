<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Event;

/** Envelope v1 bodies and their signatures, for the event tests. */
final class Envelopes
{
    public const string SECRET = 'test-secret-0123456789';

    public static function body(string $id = 'e-1', string $type = 'user.created', string $realm = 'demo'): string
    {
        return json_encode([
            'specversion' => '1',
            'id' => $id,
            'type' => $type,
            'source' => 'keycloak',
            'realm' => $realm,
            'occurredAt' => '2026-12-27T10:00:00.000Z',
            'userId' => 'u-1',
            'origin' => ['kind' => 'admin', 'keycloakType' => 'CREATE:USER'],
        ], JSON_THROW_ON_ERROR);
    }

    public static function signature(string $body, int $time, string $secret = self::SECRET): string
    {
        return sprintf('t=%d,v1=%s', $time, hash_hmac('sha256', $time . '.' . $body, $secret));
    }
}
