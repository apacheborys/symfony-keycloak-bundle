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
    public static function because(string $hasher, string $reason): self
    {
        return new self(sprintf('Cannot export the password hash of hasher "%s": %s.', $hasher, $reason));
    }
}
