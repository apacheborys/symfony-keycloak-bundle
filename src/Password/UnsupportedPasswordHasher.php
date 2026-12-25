<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Password;

use RuntimeException;

/**
 * The user's password hash cannot be exported for keycloak-legacy-hash. The message names the hasher and the reason,
 * never the hash. Create such a user without a password and let Keycloak ask for a new one.
 */
final class UnsupportedPasswordHasher extends RuntimeException
{
    /**
     * @param string $hasherKey the key in security.password_hashers: a hasher name or a user class
     */
    public static function because(string $hasherKey, string $reason): self
    {
        return new self(sprintf(
            'Cannot export the password hash (security.password_hashers entry "%s"): %s.',
            $hasherKey,
            $reason,
        ));
    }

    public static function forUserClass(string $userClass, string $reason): self
    {
        return new self(sprintf('Cannot export the password hash of a "%s" user: %s.', $userClass, $reason));
    }
}
