<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\Security;

use Apacheborys\SymfonyKeycloakBridgeBundle\Security\KeycloakJwtUser;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class KeycloakJwtUserTest extends TestCase
{
    public function testTrimsTheIdentifierAndTheRolesAndDropsDuplicates(): void
    {
        $user = new KeycloakJwtUser('  alice  ', [' ROLE_ADMIN ', 'ROLE_ADMIN', ' ', 'ROLE_USER'], 'raw');

        self::assertSame('alice', $user->getUserIdentifier());
        self::assertSame(['ROLE_ADMIN', 'ROLE_USER'], $user->getRoles());
        self::assertSame('raw', $user->getRawToken());
    }

    public function testFallsBackToRoleUser(): void
    {
        self::assertSame(['ROLE_USER'], new KeycloakJwtUser('alice', [' ', ''], 'raw')->getRoles());
    }

    public function testRejectsABlankIdentifier(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new KeycloakJwtUser('   ', [], 'raw');
    }
}
