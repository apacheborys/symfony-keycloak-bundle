<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Command;

use Apacheborys\SymfonyKeycloakBridgeBundle\Service\SigningKeyRefresher;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Scheduled refresh of the signing keys (ADR 0008 rule 10). Run it every TTL / 2 or more often
 * (every 5 minutes with the default TTL); request paths then never fetch keys themselves.
 */
#[AsCommand(
    name: 'keycloak:signing-keys:refresh',
    description: 'Fetch the Keycloak signing keys of the allowed issuers\' realms into the cache pool.',
)]
final class RefreshSigningKeysCommand extends Command
{
    public function __construct(
        private readonly SigningKeyRefresher $refresher,
        private readonly bool $poolConfigured,
    ) {
        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this->addOption(
            name: 'realm',
            mode: InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            description: 'Realm to refresh (repeatable). Default: the realms of security.allowed_issuers.',
        );
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->poolConfigured) {
            $io->warning(
                'keycloak_bridge.cache_pool is null: keys are cached in this process only, so this refresh '
                . 'does not reach the web processes. Configure a shared pool.',
            );
        }

        /** @var list<string> $requested */
        $requested = $input->getOption('realm');
        $realms = $requested !== [] ? $requested : $this->refresher->realms();
        if ($realms === []) {
            $io->error('No realm to refresh: security.allowed_issuers contains no ".../realms/{name}" issuer.');

            return Command::FAILURE;
        }

        $failed = false;
        foreach ($this->refresher->refresh($realms) as $realm => $failure) {
            if ($failure === null) {
                $io->writeln(sprintf('<info>OK</info>     %s', $realm));
                continue;
            }

            $failed = true;
            $io->writeln(sprintf('<error>FAILED</error> %s: %s', $realm, $failure->getMessage()));
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }
}
