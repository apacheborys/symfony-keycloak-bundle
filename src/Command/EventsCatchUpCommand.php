<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Command;

use Apacheborys\KeycloakBridgeCore\Events\EventsCatchUp;
use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakPhpClient\Event\EventFeedCursor;
use Apacheborys\KeycloakPhpClient\Event\EventFeedUnsupportedException;
use DateTimeImmutable;
use Exception;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Reads Keycloak's stored events from the stored cursor and handles them like webhook deliveries (ADR 0015):
 * events already received by push are dropped as duplicates. Runs through the core's JobRunner (keycloak-cluster
 * TDD-007): one run per realm at a time under the app's lock, the outcome kept for keycloak:events:status. The cursor
 * is read under the lock, so two runs never start from the same one.
 */
#[AsCommand(
    name: 'keycloak:events:catch-up',
    description: "Handle the Keycloak events stored since the last run (Keycloak's stored events, Keycloak 26.8+).",
)]
final class EventsCatchUpCommand extends Command
{
    public function __construct(
        private readonly EventsCatchUp $catchUp,
        private readonly string $defaultRealm,
        private readonly JobRunner $runner,
    ) {
        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this
            ->addOption('realm', null, InputOption::VALUE_REQUIRED, 'The realm to read.', $this->defaultRealm)
            ->addOption(
                'since',
                null,
                InputOption::VALUE_REQUIRED,
                'Where to start when no cursor is stored, for example "now" or "2026-12-20T00:00:00Z".',
            )
            ->addOption(
                'from-start',
                null,
                InputOption::VALUE_NONE,
                'Start from the oldest stored event when no cursor is stored.',
            )
            ->addOption('max-pages', null, InputOption::VALUE_REQUIRED, 'Stop after this many reads (0: all).', '0');
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $realm = $input->getOption('realm');
        $maxPages = $input->getOption('max-pages');
        if (!is_string($realm) || $realm === '' || !is_string($maxPages) || preg_match('/^\d+$/D', $maxPages) !== 1) {
            $io->error('--realm must be a name and --max-pages a whole number.');

            return Command::INVALID;
        }

        if (!$this->runner->hasLock()) {
            $io->warning(sprintf(JobRunner::NO_LOCK_WARNING, JobRunner::CATCH_UP));
        }

        try {
            $job = function () use ($input, $io, $realm, $maxPages): array {
                $cursor = $this->catchUp->storedCursor($realm) ?? $this->startingPoint($input, $realm);
                $result = $this->catchUp->run($realm, $cursor, (int) $maxPages);
                $io->writeln(sprintf(
                    'Realm %s: %d dispatched, %d duplicates, cursor at %s.',
                    $realm,
                    $result->getDispatched(),
                    $result->getDuplicates(),
                    new DateTimeImmutable('@' . intdiv($result->getCursor()->getTimeMs(), 1000))->format(DATE_ATOM),
                ));

                return $result->toCounts();
            };
            $run = $this->runner->run(JobRunner::CATCH_UP, $realm, $job);
        } catch (EventFeedUnsupportedException $exception) {
            $io->error($exception->getMessage() . ' Run keycloak:events:reconcile instead.');

            return Command::FAILURE;
        } catch (NoStartingPoint $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        if (!$run->ran) {
            $io->writeln(sprintf(JobRunner::BUSY_MESSAGE, $realm));
        }

        return Command::SUCCESS;
    }

    /**
     * @throws NoStartingPoint recorded by the runner as a failure, so that the status command reports it
     */
    private function startingPoint(InputInterface $input, string $realm): EventFeedCursor
    {
        if ($input->getOption('from-start') === true) {
            return EventFeedCursor::fromTheStart();
        }

        $since = $input->getOption('since');
        if (!is_string($since) || $since === '') {
            throw new NoStartingPoint(sprintf(
                'No cursor is stored for realm %s. Run once with --since=now (or a date) or --from-start. '
                . 'If a cursor was stored before, its store was emptied: run keycloak:events:reconcile too.',
                $realm,
            ));
        }

        try {
            return EventFeedCursor::since(new DateTimeImmutable($since));
        } catch (Exception $e) {
            throw new NoStartingPoint(sprintf('--since: "%s" is not a date.', $since), previous: $e);
        }
    }
}
