<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Command;

use RuntimeException;

/**
 * The catch-up has no stored cursor and no --since or --from-start.
 *
 * @internal
 */
final class NoStartingPoint extends RuntimeException {}
