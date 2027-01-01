<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\Migration;

use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Migration\AppUser;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Migration\Doctrine;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Migration\PlainUser;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Migration\StrictAppUser;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class MigrationEntitiesTest extends TestCase
{
    public function testEachClassHasItsRealmAndFields(): void
    {
        $entities = Doctrine::entities(
            [StrictAppUser::class => ['keycloak_id_field' => 'kcId', 'password_field' => 'hash']],
            strict: true,
        );
        $subclass = new class (1) extends AppUser {};

        self::assertSame([AppUser::class, StrictAppUser::class], $entities->classes());
        self::assertSame('users', $entities->realmOf($subclass::class), 'a proxy or subclass');
        self::assertSame(AppUser::class, $entities->resolve($subclass::class));
        self::assertSame('keycloakId', $entities->keycloakIdField(AppUser::class));
        self::assertSame('password', $entities->passwordField(AppUser::class));
        self::assertSame('kcId', $entities->keycloakIdField(StrictAppUser::class));
        self::assertSame('hash', $entities->passwordField(StrictAppUser::class));
        self::assertSame('staff', $entities->config(StrictAppUser::class)->getRealm());
    }

    public function testAClassDoctrineDoesNotMapIsLeftOut(): void
    {
        $entities = Doctrine::entities(plain: true);

        self::assertSame([AppUser::class], $entities->classes());
        self::assertSame('users', $entities->realmOf(PlainUser::class));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(
            PlainUser::class . ' is not a Doctrine entity: the migration reads and marks Doctrine entities only.',
        );
        $entities->resolve(PlainUser::class);
    }

    public function testAnUnknownClassIsNamed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('No user entity is configured for stdClass.');
        Doctrine::entities()->realmOf(\stdClass::class);
    }
}
