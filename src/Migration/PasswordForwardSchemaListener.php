<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Migration;

use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;

/**
 * Puts the forward table into the schema Doctrine generates, as Messenger does for its tables.
 *
 * @internal
 */
final readonly class PasswordForwardSchemaListener
{
    public function __construct(private DbalPasswordForwardStore $store) {}

    public function postGenerateSchema(GenerateSchemaEventArgs $event): void
    {
        if ($this->store->usesConnection($event->getEntityManager()->getConnection())) {
            $this->store->configureSchema($event->getSchema());
        }
    }
}
