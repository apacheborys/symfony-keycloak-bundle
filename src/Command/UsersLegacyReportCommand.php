<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Command;

use Apacheborys\KeycloakBridgeCore\Migration\LegacyCredentialReport;
use Apacheborys\SymfonyKeycloakBridgeBundle\Migration\MigrationEntities;
use InvalidArgumentException;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Counts the migrated users by the algorithm of their Keycloak password (keycloak-cluster TDD-010 §4.5). A legacy one
 * means the user has not logged in to Keycloak since the export. Exit 0 when none is left and every user was read:
 * then the legacy-hash provider can go.
 */
#[AsCommand(
    name: 'keycloak:users:legacy-report',
    description: 'Count the migrated users still on a legacy password hash in Keycloak.',
)]
final class UsersLegacyReportCommand extends Command
{
    public function __construct(
        private readonly LegacyCredentialReport $report,
        private readonly MigrationEntities $entities,
    ) {
        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this
            ->addOption(
                'class',
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'A user entity class. Default: every configured one.',
            )
            ->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Users read at a time. Default: 100.')
            ->addOption('list', null, InputOption::VALUE_NONE, 'Print each user still on a legacy hash.');
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $classes = UsersMigrateCommand::classes($input, $this->entities);
            $batch = UsersMigrateCommand::integer($input->getOption('batch'), '--batch') ?? 100;
        } catch (InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }

        $onLegacy = $input->getOption('list') === true
            ? static function (string $key, string $keycloakId, string $algorithm) use ($io): void {
                $io->writeln(sprintf('  %s %s %s', $key, $keycloakId, $algorithm));
            }
        : null;
        $done = true;
        foreach ($classes as $className) {
            $io->writeln($className . ':');
            $result = $this->report->run($className, $batch, $onLegacy);
            $io->writeln('  ' . implode(', ', array_map(
                static fn(string $name, int $count): string => sprintf('%s %d', $name, $count),
                array_keys($result->toCounts()),
                $result->toCounts(),
            )));
            foreach ($result->byAlgorithm as $algorithm => $count) {
                $io->writeln(sprintf('  %s: %d', $algorithm, $count));
            }

            $done = $done && $result->isDone();
        }

        return $done ? Command::SUCCESS : Command::FAILURE;
    }
}
