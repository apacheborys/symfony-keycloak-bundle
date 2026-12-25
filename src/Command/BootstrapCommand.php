<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Command;

use Apacheborys\SymfonyKeycloakBridgeBundle\Service\KeycloakBootstrapper;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Bootstraps Keycloak for every configured user entity: the identifier attribute, its JWT claim mapper and the
 * other `attributes_map` entries that need syncing. Idempotent; run it on deploy, before traffic.
 */
#[AsCommand(
    name: 'keycloak:bootstrap',
    description: 'Create or reconcile the Keycloak attributes and JWT mappers of the configured user entities.',
)]
final class BootstrapCommand extends Command
{
    public function __construct(
        private readonly KeycloakBootstrapper $bootstrapper,
    ) {
        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this->addOption(
            name: 'entity',
            mode: InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            description: 'User entity class to bootstrap (repeatable). Default: every configured user entity.',
        );
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $configured = $this->bootstrapper->userEntityClasses();
        if ($configured === []) {
            $io->error('No user entity to bootstrap: keycloak_bridge.user_entities is empty.');

            return Command::FAILURE;
        }

        /** @var list<string> $option */
        $option = $input->getOption('entity');
        $requested = array_values(array_unique($option));
        $unknown = array_diff($requested, $configured);
        if ($unknown !== []) {
            $io->error(sprintf(
                'Not configured in keycloak_bridge.user_entities: %s. Configured: %s.',
                implode(', ', $unknown),
                implode(', ', $configured),
            ));

            return Command::FAILURE;
        }

        /** @var list<class-string> $entities */
        $entities = $requested !== [] ? $requested : $configured;
        $failed = false;
        foreach ($entities as $entity) {
            try {
                $this->bootstrapper->bootstrap($entity);
                $io->writeln(sprintf('<info>OK</info>     %s', $entity));
            } catch (Throwable $exception) {
                $failed = true;
                $io->writeln(sprintf('<error>FAILED</error> %s: %s', $entity, $exception->getMessage()));
            }
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }
}
