<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Command;

use Apacheborys\KeycloakBridgeCore\Events\EventsCatchUp;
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
 * events already received by push are dropped as duplicates. Safe to run on a schedule, one run at a time.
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

        $cursor = $this->catchUp->storedCursor($realm) ?? $this->startingPoint($input, $io, $realm);
        if ($cursor === null) {
            return Command::FAILURE;
        }

        try {
            $result = $this->catchUp->run($realm, $cursor, (int) $maxPages);
        } catch (EventFeedUnsupportedException $exception) {
            $io->error($exception->getMessage() . ' Run keycloak:events:reconcile instead.');

            return Command::FAILURE;
        }

        $io->writeln(sprintf(
            'Realm %s: %d dispatched, %d duplicates, cursor at %s.',
            $realm,
            $result->getDispatched(),
            $result->getDuplicates(),
            new DateTimeImmutable('@' . intdiv($result->getCursor()->getTimeMs(), 1000))->format(DATE_ATOM),
        ));

        return Command::SUCCESS;
    }

    private function startingPoint(InputInterface $input, SymfonyStyle $io, string $realm): ?EventFeedCursor
    {
        if ($input->getOption('from-start') === true) {
            return EventFeedCursor::fromTheStart();
        }

        $since = $input->getOption('since');
        if (!is_string($since) || $since === '') {
            $io->error(sprintf(
                'No cursor is stored for realm %s. Run once with --since=now (or a date) or --from-start. '
                . 'If a cursor was stored before, its store was emptied: run keycloak:events:reconcile too.',
                $realm,
            ));

            return null;
        }

        try {
            return EventFeedCursor::since(new DateTimeImmutable($since));
        } catch (Exception) {
            $io->error(sprintf('--since: "%s" is not a date.', $since));

            return null;
        }
    }
}
