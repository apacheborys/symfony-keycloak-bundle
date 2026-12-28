<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Compatibility;

use Apacheborys\SymfonyKeycloakBridgeBundle\Service\Internal\CallsignValuePrefixer;

/**
 * An app service written for 0.6: it type-hints a moved class by its old name.
 */
final readonly class OldNameConsumer
{
    public function __construct(private CallsignValuePrefixer $prefixer) {}

    public function prefixer(): CallsignValuePrefixer
    {
        return $this->prefixer;
    }
}
