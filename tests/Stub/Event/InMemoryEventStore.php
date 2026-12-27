<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Event;

use Apacheborys\KeycloakPhpClient\DTO\Request\Event\GetStoredEventsDto;
use Apacheborys\KeycloakPhpClient\Http\EventStoreHttpClientInterface;
use Throwable;

/** Keycloak 26.8's stored user events in memory: dateFrom (ms, inclusive), oldest first, first/max. */
final class InMemoryEventStore implements EventStoreHttpClientInterface
{
    /** @var list<array{id: string, time: int, type: string, userId: string}> */
    public array $events = [];

    public ?Throwable $failure = null;

    public function add(string $id, int $time, string $type = 'REGISTER'): void
    {
        $this->events[] = ['id' => $id, 'time' => $time, 'type' => $type, 'userId' => 'u-' . $id];
    }

    public function getUserEvents(GetStoredEventsDto $dto): array
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        parse_str($dto->getQuery('type'), $query);
        $from = $dto->getDateFromMs();
        $first = is_numeric($query['first'] ?? null) ? (int) $query['first'] : 0;
        $max = is_numeric($query['max'] ?? null) ? (int) $query['max'] : 100;
        $matching = array_values(array_filter($this->events, static fn(array $e): bool => $e['time'] >= $from));
        usort($matching, static fn(array $a, array $b): int => $a['time'] <=> $b['time']);

        return array_slice($matching, $first, $max);
    }

    public function getAdminEvents(GetStoredEventsDto $dto): array
    {
        return [];
    }
}
