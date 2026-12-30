<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Command;

use Apacheborys\KeycloakBridgeCore\Events\JobReport;
use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use DateTimeImmutable;
use InvalidArgumentException;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Says when the catch-up or the reconcile last succeeded, for monitoring (keycloak-cluster TDD-007 §4.3), as the
 * Laravel and Yii3 bridges' command. Exit 1 when no run succeeded within --max-age. It reads only the cache, so it
 * answers while Keycloak is down.
 */
#[AsCommand(
    name: 'keycloak:events:status',
    description: 'Say when the Keycloak catch-up or reconcile last succeeded; exit 1 if too long ago.',
)]
final class EventsStatusCommand extends Command
{
    public function __construct(
        private readonly JobRunner $runner,
        private readonly string $catchUpRealm,
        private readonly string $reconcileRealm,
    ) {
        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this
            ->addOption('job', null, InputOption::VALUE_REQUIRED, 'catch-up or reconcile', JobRunner::CATCH_UP)
            ->addOption(
                'realm',
                null,
                InputOption::VALUE_REQUIRED,
                "Default: the job's realm (events.catch_up.realm or events.reconcile.realm, else client_realm).",
            )
            ->addOption(
                'max-age',
                null,
                InputOption::VALUE_REQUIRED,
                'How old the last success may be: 90s, 30m, 2h, 7d.',
                '30m',
            );
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $job = $input->getOption('job');
        if ($job !== JobRunner::CATCH_UP && $job !== JobRunner::RECONCILE) {
            $io->error('--job must be catch-up or reconcile.');

            return Command::INVALID;
        }

        $realm = $input->getOption('realm')
            ?? ($job === JobRunner::CATCH_UP ? $this->catchUpRealm : $this->reconcileRealm);
        $maxAge = $input->getOption('max-age');
        if (!is_string($realm) || $realm === '' || !is_string($maxAge)) {
            $io->error('--realm must be a name.');

            return Command::INVALID;
        }

        try {
            $last = $this->runner->status($job, $realm);
            $report = JobReport::for($last, $job, $realm, new DateTimeImmutable(), $maxAge);
        } catch (InvalidArgumentException $exception) {
            $io->error($exception->getMessage());

            return Command::INVALID;
        }

        foreach ($report->lines as $line) {
            $io->writeln($line);
        }

        return $report->healthy ? Command::SUCCESS : Command::FAILURE;
    }
}
