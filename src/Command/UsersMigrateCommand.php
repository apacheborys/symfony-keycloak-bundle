<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Command;

use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationOptions;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationProgress;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationReportWriter;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationResult;
use Apacheborys\KeycloakBridgeCore\Migration\UserMigrator;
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
 * Moves the app's users into Keycloak (keycloak-cluster ADR 0019, TDD-010 §4.2): links those Keycloak has under the
 * local id, creates the others with their hash or with UPDATE_PASSWORD, and writes each Keycloak id back. A re-run
 * resumes. Exit 0 only when no user is a conflict or failed.
 */
#[AsCommand(name: 'keycloak:users:migrate', description: "Move the app's users into Keycloak.")]
final class UsersMigrateCommand extends Command
{
    public function __construct(
        private readonly UserMigrator $migrator,
        private readonly MigrationEntities $entities,
        private readonly JobRunner $runner,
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
            ->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Users read at a time (1 to 1000). Default: 100.')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Stop after this many users of each class.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Look up and report, write nothing.')
            ->addOption('after', null, InputOption::VALUE_REQUIRED, 'Start after this key (skip reported conflicts).')
            ->addOption('verify', null, InputOption::VALUE_NONE, 'Also read back the users that have a Keycloak id.')
            ->addOption('report', null, InputOption::VALUE_REQUIRED, 'Write one line per user to this .jsonl or .csv.')
            ->addOption(
                'refuse-without-hash',
                null,
                InputOption::VALUE_NONE,
                'Refuse a user without an exportable hash, instead of creating it with UPDATE_PASSWORD.',
            )
            ->addOption('concurrency', null, InputOption::VALUE_REQUIRED, 'Requests at a time: only 1 for now.', '1');
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if ($input->getOption('concurrency') !== '1') {
            $io->error('--concurrency: only 1. More needs an asynchronous HTTP client, which the Keycloak client does '
                . 'not use yet.');

            return Command::INVALID;
        }

        try {
            $classes = self::classes($input, $this->entities);
            $batch = self::integer($input->getOption('batch'), '--batch') ?? 100;
            $limit = self::integer($input->getOption('limit'), '--limit');
            $after = $input->getOption('after');
            $options = array_map(static fn(string $className): MigrationOptions => new MigrationOptions(
                $className,
                $batch,
                $limit,
                (bool) $input->getOption('dry-run'),
                is_string($after) && $after !== '' ? $after : null,
                (bool) $input->getOption('verify'),
                (bool) $input->getOption('refuse-without-hash'),
            ), $classes);
        } catch (InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }

        $writer = null;
        $path = $input->getOption('report');
        if (is_string($path) && $path !== '') {
            $stream = @fopen($path, 'w');
            if ($stream === false) {
                $io->error(sprintf('--report: %s cannot be written.', $path));

                return Command::FAILURE;
            }

            $writer = MigrationReportWriter::open($stream, MigrationReportWriter::formatOf($path));
        }

        if (!$this->runner->hasLock()) {
            $io->warning(sprintf(JobRunner::NO_LOCK_WARNING, JobRunner::MIGRATION));
        }

        $clean = true;
        foreach ($options as $option) {
            $io->writeln(sprintf('%s%s:', $option->className, $option->dryRun ? ' (dry run)' : ''));
            $report = $this->migrator->run(
                $option,
                $writer === null ? null : static function (MigrationResult $result) use ($writer): void {
                    $writer->write($result);
                },
                static function (MigrationProgress $progress) use ($io): void {
                    $io->writeln('  ' . $progress->line());
                },
            );
            if ($report === null) {
                $io->writeln('  Another migration of the class is running: skipped.');
                $clean = false;

                continue;
            }

            $io->writeln('  ' . $report->summary());
            $clean = $clean && $report->isClean();
        }

        return $clean ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @return list<class-string>
     */
    public static function classes(InputInterface $input, MigrationEntities $entities): array
    {
        $asked = $input->getOption('class');
        if (!is_array($asked) || $asked === []) {
            return $entities->classes();
        }

        return array_values(array_map(
            static fn(mixed $className): string => $entities->resolve(is_string($className) ? $className : ''),
            $asked,
        ));
    }

    public static function integer(mixed $value, string $option): ?int
    {
        if ($value === null) {
            return null;
        }

        if (!is_string($value) || preg_match('/^[1-9]\d*\z/', $value) !== 1) {
            throw new InvalidArgumentException(sprintf('%s must be a positive whole number.', $option));
        }

        return (int) $value;
    }
}
