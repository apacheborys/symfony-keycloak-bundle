<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Migration;

use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\Mapping as ORM;

/** An app user whose hash column is not nullable, with other field names, and no password interface. */
#[ORM\Entity]
#[ORM\Table(name: 'strict_users')]
class StrictAppUser implements KeycloakUserInterface
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'string')]
        public string $uuid,
        #[ORM\Column(type: 'string')]
        public string $hash = '',
        #[ORM\Column(type: 'string', nullable: true)]
        public ?string $kcId = null,
    ) {}

    public function getId(): string
    {
        return $this->uuid;
    }

    public function getKeycloakId(): ?string
    {
        return $this->kcId;
    }

    public function getUsername(): string
    {
        return $this->uuid;
    }

    public function getEmail(): string
    {
        return $this->uuid . '@example.test';
    }

    public function isEmailVerified(): bool
    {
        return false;
    }

    public function getFirstName(): string
    {
        return '';
    }

    public function getLastName(): string
    {
        return '';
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
}
