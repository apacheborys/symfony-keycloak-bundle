<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Command;

use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakBridgeCore\Migration\ForwardRunResult;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForwarder;
use InvalidArgumentException;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Sends the passwords the app changed to Keycloak (keycloak-cluster ADR 0020, TDD-010 §4.4). Run it often, from the
 * Scheduler or cron. One run at a time, under the job lock: two runs could send an older password after a newer one.
 * Exit 1 when a password was refused by Keycloak or given up.
 */
#[AsCommand(name: 'keycloak:passwords:forward', description: 'Send the passwords the app changed to Keycloak.')]
final class PasswordsForwardCommand extends Command
{
    public const string JOB = 'password-forward';

    public function __construct(
        private readonly PasswordForwarder $forwarder,
        private readonly JobRunner $runner,
    ) {
        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Forwards sent at most in a run. Default: 100.');
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $limit = UsersMigrateCommand::integer($input->getOption('limit'), '--limit') ?? 100;
        } catch (InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }

        if (!$this->runner->hasLock()) {
            $io->warning(sprintf(JobRunner::NO_LOCK_WARNING, self::JOB));
        }

        $result = new ForwardRunResult();
        $run = $this->runner->run(self::JOB, 'all', function () use ($limit, &$result): array {
            $result = $this->forwarder->sendPending($limit);

            return $result->toCounts();
        });
        if (!$run->ran) {
            $io->writeln('Another run holds the lock; skipped.');

            return Command::SUCCESS;
        }

        $io->writeln(implode(', ', array_map(
            static fn(string $name, int $count): string => sprintf('%s %d', $name, $count),
            array_keys($result->toCounts()),
            $result->toCounts(),
        )));

        return $result->rejected === 0 && $result->givenUp === 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
