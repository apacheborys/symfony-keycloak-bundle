<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Command;

use Apacheborys\KeycloakBridgeCore\Migration\MigrationOptions;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationPreflight;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationReport;
use Apacheborys\KeycloakBridgeCore\Migration\UserMigrator;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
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
 * The checks before a migration writes anything (keycloak-cluster TDD-010 §4.6): Keycloak readable, the local id
 * attribute declared, a clean dry run of the first batch. The legacy-hash provider and the realm's flags are checked
 * by hand, as the runbook says.
 */
#[AsCommand(name: 'keycloak:migration:preflight', description: 'Check everything a migration needs, writing nothing.')]
final class MigrationPreflightCommand extends Command
{
    public function __construct(
        private readonly KeycloakHttpClientInterface $keycloak,
        private readonly UserMigrator $migrator,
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
            ->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Users in the dry run. Default: 100.');
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $classes = UsersMigrateCommand::classes($input, $this->entities);
            $batch = min(
                UsersMigrateCommand::integer($input->getOption('batch'), '--batch') ?? 100,
                MigrationOptions::MAX_BATCH,
            );
        } catch (InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }

        $passed = true;
        foreach ($classes as $className) {
            $io->writeln($className . ':');
            $checks = new MigrationPreflight($this->keycloak, $this->entities->config($className))->run(
                fn(): ?MigrationReport => $this->migrator->run(
                    new MigrationOptions($className, $batch, $batch, dryRun: true),
                ),
            );
            foreach ($checks as $check) {
                $io->writeln('  ' . $check->line());
            }

            $passed = $passed && MigrationPreflight::passed($checks);
        }

        $io->writeln("Check by hand: the legacy-hash provider and its self-test, and the realm's duplicate emails "
            . 'and brute-force settings.');

        return $passed ? Command::SUCCESS : Command::FAILURE;
    }
}
