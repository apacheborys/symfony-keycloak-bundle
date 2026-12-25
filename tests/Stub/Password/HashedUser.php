<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Password;

use Symfony\Component\PasswordHasher\Hasher\PasswordHasherAwareInterface;
use Symfony\Component\Security\Core\User\LegacyPasswordAuthenticatedUserInterface;

/**
 * A legacy Symfony user: a stored hash, an optional salt, and optionally a named hasher.
 */
class HashedUser implements LegacyPasswordAuthenticatedUserInterface, PasswordHasherAwareInterface
{
    public function __construct(
        private readonly ?string $password,
        private readonly ?string $salt = null,
        private readonly ?string $hasherName = null,
    ) {
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function getSalt(): ?string
    {
        return $this->salt;
    }

    public function getPasswordHasherName(): ?string
    {
        return $this->hasherName;
    }
}
