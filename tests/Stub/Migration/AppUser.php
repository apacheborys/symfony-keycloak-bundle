<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Migration;

use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;

/** An app's Doctrine user, as the migration reads it. */
#[ORM\Entity]
#[ORM\Table(name: 'app_users')]
class AppUser implements KeycloakUserInterface, PasswordAuthenticatedUserInterface
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'integer')]
        public int $id,
        #[ORM\Column(type: 'string', nullable: true)]
        public ?string $password = null,
        #[ORM\Column(name: 'keycloak_id', type: 'string', nullable: true)]
        public ?string $keycloakId = null,
    ) {}

    public function getId(): int
    {
        return $this->id;
    }

    public function getKeycloakId(): ?string
    {
        return $this->keycloakId;
    }

    public function getUsername(): string
    {
        return 'user' . $this->id;
    }

    public function getEmail(): string
    {
        return sprintf('user%d@example.test', $this->id);
    }

    public function isEmailVerified(): bool
    {
        return true;
    }

    public function getFirstName(): string
    {
        return 'Ada';
    }

    public function getLastName(): string
    {
        return 'Lovelace';
    }

    public function getRoles(): array
    {
        return [];
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return new DateTimeImmutable('2026-01-01');
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }
}
