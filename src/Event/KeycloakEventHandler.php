<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Event;

use Apacheborys\KeycloakPhpClient\Event\EnvelopeException;
use Apacheborys\KeycloakPhpClient\Event\EnvelopeParser;
use Apacheborys\KeycloakPhpClient\Event\KeycloakEvent;
use Psr\Cache\CacheItemPoolInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Parses, deduplicates and dispatches Keycloak events: the one path for the webhook route, the catch-up
 * command, and consumers of SQS or Pub/Sub that the application runs itself (TDD-004 §4.9).
 *
 * An event is dispatched as the client's typed object (UserCreated, UserUpdated, …): listen to its class with
 * the event dispatcher, or route it with Messenger when a bus is configured. An id is remembered only after its
 * dispatch returned, so an event whose handler failed is dispatched again on the next delivery. Handlers must be
 * idempotent all the same: the dedupe pool can be cleared, and two deliveries can race.
 */
final readonly class KeycloakEventHandler
{
    public const int DEFAULT_DEDUPE_TTL = 345_600;

    private const string KEY_PREFIX = 'keycloak_bridge.event.';

    private EnvelopeParser $parser;

    public function __construct(
        private CacheItemPoolInterface $dedupePool,
        private ?EventDispatcherInterface $dispatcher,
        private ?MessageBusInterface $bus = null,
        private int $dedupeTtl = self::DEFAULT_DEDUPE_TTL,
    ) {
        $this->parser = new EnvelopeParser();
    }

    /**
     * @throws EnvelopeException when the body is not an envelope this version reads
     */
    public function handleBody(string $body): EventHandling
    {
        return $this->handle($this->parser->parse($body));
    }

    public function handle(KeycloakEvent $event): EventHandling
    {
        $key = self::KEY_PREFIX . hash('sha256', $event->getRealm() . "\0" . $event->getId());
        $item = $this->dedupePool->getItem($key);
        if ($item->isHit()) {
            return EventHandling::Duplicate;
        }

        $this->dispatch($event);

        $item->set(true);
        $item->expiresAfter($this->dedupeTtl);
        $this->dedupePool->save($item);

        return EventHandling::Dispatched;
    }

    /**
     * Without deduplication: for events of the bundle's own, such as reconcile results.
     */
    public function dispatch(object $event): void
    {
        if ($this->bus !== null) {
            $this->bus->dispatch($event);

            return;
        }

        $this->dispatcher?->dispatch($event);
    }
}
