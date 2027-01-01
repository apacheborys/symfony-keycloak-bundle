# Moving users into Keycloak

The bundle moves your Doctrine users into Keycloak. It keeps their passwords, and it forwards the passwords your app
changes until the login moves to Keycloak. The design is in keycloak-cluster
[TDD-010](https://github.com/apacheborys/keycloak-cluster/blob/main/docs/architecture/tdd/TDD-010-bulk-migration-and-cutover.md)
and ADRs 0019 and 0020.

## Setup

It needs `doctrine/orm` and the legacy-hash extension in Keycloak, for the exported hashes
([Moving users with their passwords](migrating-passwords.md)).

```yaml
# config/packages/keycloak_bridge.yaml
keycloak_bridge:
    migration:
        enabled: true
        # entity_manager: doctrine.orm.entity_manager
        # lock_ttl: 7200                      seconds a run holds its lock at most
        # drop_local_hash: true               empty the local hash on every Keycloak password change
        # forward:
        #     secret: '%kernel.secret%'       seals each waiting password; at least 16 bytes
        #     connection: doctrine.dbal.default_connection
        #     table: keycloak_password_forwards
        #     max_attempts: 5
    user_entities:
        App\Entity\User:
            realm: users
            # keycloak_id_field: keycloakId   the Doctrine field that keeps the Keycloak id
            # password_field: password        the Doctrine field that keeps the hash
```

- **The user entity** implements `KeycloakUserInterface` and `PasswordAuthenticatedUserInterface`, with a single
  identifier, a nullable Keycloak id field and the hash field.
- **The forward table:** run `bin/console doctrine:migrations:diff` (or `doctrine:schema:update`). The bundle adds
  `keycloak_password_forwards` to your schema.
- **One run at a time** needs `framework.lock`. Without it, each command warns.

## 1. Pre-flight

```bash
bin/console keycloak:migration:preflight
```

It checks three things and writes nothing:
- Keycloak answers, and the client may read the users;
- the local id attribute is declared (run `keycloak:bootstrap` first);
- a dry run of the first 100 users has no conflict and no failure.

It cannot check the legacy-hash provider or the realm's settings, so check them by hand:
- the provider's self-test, in the admin console under Provider info;
- duplicate emails;
- brute-force detection.

## 2. The migration

```bash
bin/console keycloak:users:migrate --dry-run
bin/console keycloak:users:migrate --report=var/migration.jsonl
```

For each user without a Keycloak id, the command does one of three things:
- it **links** the user Keycloak already has under the local id;
- it reports a **conflict** when Keycloak has two such users, or refuses the new one (409);
- otherwise it **creates** the user, with its hash. A hash that cannot be exported gets `UPDATE_PASSWORD`; with
  `--refuse-without-hash`, the user is refused instead.

**How it runs:**
- It writes the id back only if the hash did not change meanwhile. If it did, the created user is removed and the
  next run takes the user again.
- It retries 429 (after `Retry-After`), 5xx, lost connections, and the database write.
- A re-run resumes where the last one stopped. `--after=<key>` skips conflicts already reported.
- `--verify` reads back the users that have an id.
- The report has one line per user, never a hash.
- Exit 0 only when no user is a conflict or failed.

**Options:** `--class`, `--batch` (100), `--limit`.

`--concurrency` other than 1 is refused: the Keycloak client does not send requests in parallel yet.

## 3. Coexistence: forward the passwords your app changes

Until the login moves to Keycloak, your app still changes passwords. Add one line after each change: the
change-password form, the reset flow, an admin's edit.

```php
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForwarder;

$user->setPassword($hasher->hashPassword($user, $plain));
$forwarder->forward($user, $plain);   // nothing for a user without a Keycloak id
$entityManager->flush();
```

**How the forward works:**
- It writes a row in the same database. In your transaction, it is an outbox.
- The row holds the password sealed with `forward.secret`, and only the latest one per user. Changing the secret
  makes the waiting rows unreadable: they are deleted with a warning, and Keycloak keeps the old passwords.
- `keycloak:passwords:forward` sends the rows. Run it every minute, from the Scheduler or cron.
- A row is deleted once it is sent, once Keycloak no longer has the user, once Keycloak refuses the password (its
  policy), or after the fifth failure.
- Exit 1 when a password was refused or given up: Keycloak then keeps the old one. Check this before the cut-over.

**Every password change empties the local hash.** The bundle listens to `UserPasswordChanged`, on the event
dispatcher, or on `events.messenger_bus`. It empties the hash of the user with that Keycloak id, whoever changed it,
your app included. The next login of that user to your app must go through Keycloak.

So a user who changes the password in your app can no longer log in to your app with it until your login goes through
Keycloak. If your app cannot yet send its login through Keycloak, set `migration.drop_local_hash: false` until it
can. The passwords are still forwarded; only the local hash is kept.

A re-hash on login (`PasswordUpgraderInterface`) forwards nothing: the password is the same.

## 4. Before removing the legacy-hash provider

```bash
bin/console keycloak:users:legacy-report --list
```

It counts the migrated users by the algorithm of their Keycloak password. A legacy one (`php-bcrypt`,
`symfony-pbkdf2`, …) means the user has not logged in to Keycloak since the migration. Exit 0 when none is left and
every user was read: then the provider can go.
