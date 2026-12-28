<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Integration;

use Apacheborys\KeycloakBridgeCore\Mapper\LocalEntityMapper;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Kernel\TestKernel;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\LocalUser;
use PHPUnit\Framework\TestCase;

/**
 * A 0.6 configuration that names the bundle's mapper by its old class name still gets that mapper, not an attempt
 * to autowire it as a custom one.
 */
final class DeprecatedNamesContainerTest extends TestCase
{
    public function testTheOldMapperNameMeansTheCoreMapper(): void
    {
        $kernel = new TestKernel('test', false, true, [
            'user_entities' => [
                LocalUser::class => [
                    'realm' => 'users-realm',
                    'mapper' => \Apacheborys\SymfonyKeycloakBridgeBundle\Mapper\LocalEntityMapper::class,
                ],
            ],
        ]);
        $kernel->boot();

        $mapper = $kernel->getContainer()->get(LocalEntityMapper::class);

        self::assertInstanceOf(LocalEntityMapper::class, $mapper);
        self::assertSame('users-realm', $mapper->getRealm(new LocalUser()));
        $kernel->shutdown();
    }
}
