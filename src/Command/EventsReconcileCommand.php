<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Command;

use Apacheborys\KeycloakBridgeCore\Events\EventsReconciler;
use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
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
 * The last resort when events were missed (ADR 0013): dispatches KeycloakUserReconciled for every Keycloak user,
 * and, with a LocalUserIterator, KeycloakUserMissing for local users Keycloak no longer has. Idempotent.
 */
#[AsCommand(
    name: 'keycloak:events:reconcile',
    description: 'Dispatch the current state of every Keycloak user of a realm, and report local users missing there.',
)]
final class EventsReconcileCommand extends Command
{
    public function __construct(
        private readonly EventsReconciler $reconciler,
        private readonly string $defaultRealm,
        private readonly JobRunner $runner,
    ) {
        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this
            ->addOption('realm', null, InputOption::VALUE_REQUIRED, 'The realm to reconcile.', $this->defaultRealm)
            ->addOption(
                'since',
                null,
                InputOption::VALUE_REQUIRED,
                'Only users created at or after this date (missing users are still reported).',
            );
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $realm = $input->getOption('realm');
        if (!is_string($realm) || $realm === '') {
            $io->error('--realm must be a name.');

            return Command::INVALID;
        }

        $since = null;
        $sinceOption = $input->getOption('since');
        if (is_string($sinceOption) && $sinceOption !== '') {
            try {
                $since = new DateTimeImmutable($sinceOption);
            } catch (Exception) {
                $io->error(sprintf('--since: "%s" is not a date.', $sinceOption));

                return Command::FAILURE;
            }
        }

        if (!$this->runner->hasLock()) {
            $io->warning(sprintf(JobRunner::NO_LOCK_WARNING, JobRunner::RECONCILE));
        }

        $job = function () use ($io, $realm, $since): array {
            $result = $this->reconciler->run($realm, $since);
            $io->writeln(sprintf(
                'Realm %s: %d users reconciled, %d local users missing in Keycloak%s.',
                $realm,
                $result->getReconciled(),
                $result->getMissing(),
                $result->areLocalUsersChecked() ? '' : ' (no LocalUserIterator configured)',
            ));

            return $result->toCounts();
        };
        if (!$this->runner->run(JobRunner::RECONCILE, $realm, $job)->ran) {
            $io->writeln(sprintf(JobRunner::BUSY_MESSAGE, $realm));
        }

        return Command::SUCCESS;
    }
}
