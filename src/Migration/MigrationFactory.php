<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Migration;

use Apacheborys\KeycloakBridgeCore\Migration\LegacyCredentialReport;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationUserSourceInterface;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForwarder;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForwardStoreInterface;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Builds the core's migration services with the realm of each user entity.
 *
 * @internal
 */
final class MigrationFactory
{
    public static function passwordForwarder(
        KeycloakHttpClientInterface $keycloak,
        PasswordForwardStoreInterface $store,
        MigrationEntities $entities,
        int $maxAttempts,
        ?ClockInterface $clock = null,
        ?LoggerInterface $logger = null,
    ): PasswordForwarder {
        return new PasswordForwarder(
            $keycloak,
            $store,
            static fn(KeycloakUserInterface $user): string => $entities->realmOf($user::class),
            $clock,
            $logger ?? new NullLogger(),
            $maxAttempts,
        );
    }

    public static function legacyCredentialReport(
        KeycloakHttpClientInterface $keycloak,
        MigrationUserSourceInterface $source,
        MigrationEntities $entities,
    ): LegacyCredentialReport {
        return new LegacyCredentialReport($keycloak, $source, $entities->realmOf(...));
    }
}
