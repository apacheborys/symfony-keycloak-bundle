<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Command;

use Apacheborys\KeycloakPhpClient\Event\EventFeedCursor;
use Apacheborys\KeycloakPhpClient\Event\EventFeedUnsupportedException;
use Apacheborys\KeycloakPhpClient\Event\KeycloakEventFeed;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\CatchUpCursorStoreInterface;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\EventHandling;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\KeycloakEventHandler;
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
        private readonly KeycloakEventFeed $feed,
        private readonly CatchUpCursorStoreInterface $cursors,
        private readonly KeycloakEventHandler $handler,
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

        $maxPages = (int) $maxPages;

        $cursor = $this->cursors->load($realm) ?? $this->startingPoint($input, $io, $realm);
        if ($cursor === null) {
            return Command::FAILURE;
        }

        $dispatched = 0;
        $duplicates = 0;
        $pages = 0;
        try {
            do {
                $page = $this->feed->read($realm, $cursor);
                foreach ($page->getEvents() as $event) {
                    $this->handler->handle($event) === EventHandling::Dispatched ? ++$dispatched : ++$duplicates;
                }

                // Saved only once the page's events are handled: a crash replays them, it does not lose them.
                $cursor = $page->getCursor();
                $this->cursors->save($realm, $cursor);
                ++$pages;
            } while ($page->hasMore() && ($maxPages === 0 || $pages < $maxPages));
        } catch (EventFeedUnsupportedException $exception) {
            $io->error($exception->getMessage() . ' Run keycloak:events:reconcile instead.');

            return Command::FAILURE;
        }

        $io->writeln(sprintf(
            'Realm %s: %d dispatched, %d duplicates, cursor at %s.',
            $realm,
            $dispatched,
            $duplicates,
            new DateTimeImmutable('@' . intdiv($cursor->getTimeMs(), 1000))->format(DATE_ATOM),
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
