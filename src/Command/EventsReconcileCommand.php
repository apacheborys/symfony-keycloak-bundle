<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Command;

use Apacheborys\KeycloakPhpClient\DTO\Request\User\GetUserByIdDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\SearchUsersDto;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakNotFoundException;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\KeycloakEventHandler;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\KeycloakUserMissing;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\KeycloakUserReconciled;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\LocalUserIteratorInterface;
use DateTimeImmutable;
use Exception;
use Override;
use Ramsey\Uuid\Uuid;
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
    private const int PAGE_SIZE = 100;

    public function __construct(
        private readonly KeycloakHttpClientInterface $keycloak,
        private readonly KeycloakEventHandler $handler,
        private readonly string $defaultRealm,
        private readonly ?LocalUserIteratorInterface $localUsers = null,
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

        $known = [];
        $reconciled = 0;
        $first = 0;
        do {
            $users = $this->keycloak->getUsers(new SearchUsersDto(realm: $realm, first: $first, max: self::PAGE_SIZE));
            foreach ($users as $user) {
                if ($this->localUsers !== null) {
                    $known[] = $user->getKeycloakId(); // only needed to find missing users
                }

                if ($since === null || $user->getCreatedAt() >= $since) {
                    $this->handler->dispatch(new KeycloakUserReconciled($realm, $user));
                    ++$reconciled;
                }
            }

            $first += self::PAGE_SIZE;
        } while (count($users) === self::PAGE_SIZE);

        $missing = 0;
        $known = array_flip($known);
        if ($this->localUsers !== null) {
            foreach ($this->localUsers->keycloakUserIds($realm) as $userId) {
                if (!isset($known[$userId]) && $this->isGone($realm, $userId)) {
                    $this->handler->dispatch(new KeycloakUserMissing($realm, $userId));
                    ++$missing;
                }
            }
        }

        $io->writeln(sprintf(
            'Realm %s: %d users reconciled, %d local users missing in Keycloak%s.',
            $realm,
            $reconciled,
            $missing,
            $this->localUsers === null ? ' (no LocalUserIterator configured)' : '',
        ));

        return Command::SUCCESS;
    }

    /**
     * Paging can skip a user when others are deleted during the walk, so a user not seen is looked up once more
     * before it is reported missing.
     */
    private function isGone(string $realm, string $userId): bool
    {
        // Ids that are not UUIDs (federated users, f:…) cannot be looked up through the client: not reported.
        if (!Uuid::isValid($userId)) {
            return false;
        }

        try {
            $this->keycloak->getUserById(new GetUserByIdDto($realm, Uuid::fromString($userId)));
        } catch (KeycloakNotFoundException) {
            return true;
        }

        return false;
    }
}
