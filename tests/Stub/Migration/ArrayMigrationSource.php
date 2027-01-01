<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Migration;

use Apacheborys\KeycloakBridgeCore\Migration\MigrationCandidate;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationUserSourceInterface;
use Override;

/** App users in memory, for the commands' tests. */
final class ArrayMigrationSource implements MigrationUserSourceInterface
{
    /** @var array<string, MigrationCandidate> */
    public array $pending = [];

    /** @var array<string, MigrationCandidate> */
    public array $migrated = [];

    /** @var list<array{?string, int}> each read: the cursor and the batch */
    public array $reads = [];

    public function add(AppUser $user): void
    {
        $candidate = new MigrationCandidate($user, (string) $user->id, null, 'no hash');
        if ($user->keycloakId === null) {
            $this->pending[$candidate->key] = $candidate;
        } else {
            $this->migrated[$candidate->key] = $candidate;
        }
    }

    #[Override]
    public function pending(string $className, ?string $afterKey, int $batch): iterable
    {
        $this->reads[] = [$afterKey, $batch];

        return self::slice($this->pending, $afterKey, $batch);
    }

    #[Override]
    public function countPending(string $className): int
    {
        return count($this->pending);
    }

    #[Override]
    public function migrated(string $className, ?string $afterKey, int $batch): iterable
    {
        $this->reads[] = [$afterKey, $batch];

        return self::slice($this->migrated, $afterKey, $batch);
    }

    #[Override]
    public function markMigrated(MigrationCandidate $candidate, string $keycloakId): bool
    {
        unset($this->pending[$candidate->key]);

        return true;
    }

    /**
     * @param array<string, MigrationCandidate> $candidates
     *
     * @return list<MigrationCandidate>
     */
    private static function slice(array $candidates, ?string $afterKey, int $batch): array
    {
        return array_slice(array_values(array_filter(
            $candidates,
            static fn(MigrationCandidate $c): bool => $afterKey === null || (int) $c->key > (int) $afterKey,
        )), 0, $batch);
    }
}
