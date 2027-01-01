# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/); the project follows
[Semantic Versioning](https://semver.org/). On `0.x` a minor release may change behavior or
public API, so `^0.1` does not pull it: upgrading is an explicit step, described below.

Design decisions behind these changes are recorded in
[keycloak-cluster/docs/architecture](https://github.com/apacheborys/keycloak-cluster/blob/main/docs/architecture/README.md)
(ADR 0003–0008).

## [Unreleased]

### Fixed

- A configured user class that is not a Doctrine entity, such as an in-memory user, broke the migration
  (keycloak-cluster TASK-096, found on the stand):
  - every Keycloak password change failed in the handler that empties the local hash, so the webhook answered an
    error and Keycloak redelivered the event, for the other handlers too;
  - `keycloak:users:migrate`, `keycloak:migration:preflight` and `keycloak:users:legacy-report` without `--class`
    failed on that class.

  The migration now covers the configured classes Doctrine maps and leaves the others out. `--class` with such a
  class says it is not a Doctrine entity.

## [0.9.0] - 2027-01-01

### Upgrade from 0.8

- Requires keycloak-bridge-core 0.4 and keycloak-php-client 0.11 (`^0.4`, `^0.11`). The core needs `ext-sodium`.
- The job status store and its pool are set up when the events or the migration are enabled (before: the events
  only). The error without a cache pool now also names `events.status_pool`.

### Added

- `keycloak_bridge.migration` (keycloak-cluster TDD-010, ADR 0019, ADR 0020; TASK-094), off unless enabled, with
  `doctrine/orm`. See [docs/migrating-users.md](docs/migrating-users.md).
  - `keycloak:users:migrate`: links, creates or reports each Doctrine user without a Keycloak id, and writes the id
    back. It resumes, retries, and reports.
  - `keycloak:migration:preflight` and `keycloak:users:legacy-report`.
  - `PasswordForwarder` as a service, and `keycloak:passwords:forward`: the passwords the app changes reach
    Keycloak. They wait in the `keycloak_password_forwards` table, sealed, one row per user.
  - The core's `DropLocalPasswordHash` listens to `UserPasswordChanged` and empties the user's local hash. Every
    login goes through Keycloak.
  - `DoctrineMigrationUserSource`, `DoctrineLocalPasswordHashes`, `DbalPasswordForwardStore`.
- `user_entities.*.keycloak_id_field` (default `keycloakId`) and `password_field` (default `password`).

## [0.8.0] - 2026-12-30

### Upgrade from 0.7

- Requires keycloak-bridge-core 0.3 and keycloak-php-client 0.9 (`^0.3`, `^0.9`).
- The names deprecated in 0.7.0 are gone. Use the core's: `Apacheborys\KeycloakBridgeCore\Events\`
  `KeycloakEventHandler`, `KeycloakUserReconciled`, `KeycloakUserMissing`, `LocalUserIteratorInterface`,
  `CatchUpCursorStoreInterface`, `Apacheborys\KeycloakBridgeCore\Mapper\LocalEntityMapper`, and
  `Apacheborys\KeycloakBridgeCore\Model\UserEntityConfig`, `UserEntityAttributeConfig`. A listener of the old
  `Apacheborys\SymfonyKeycloakBridgeBundle\Event\KeycloakUserReconciled` or `KeycloakUserMissing` no longer
  receives anything: listen to the core's classes. A `user_entities.*.mapper` that names the old mapper class
  fails at boot.
- `KeycloakJwtAuthenticationException::REASON_SIGNATURE_VALIDATION_FAILED` and `signatureValidationFailed()` are
  gone; neither was emitted since 0.5.3 (a bad signature is `token_validation_failed`).
- `keycloak:events:catch-up` and `keycloak:events:reconcile` take a lock when the app has `lock.factory`
  (`symfony/lock` with `framework.lock`; Symfony 8 sets it once the package is installed); a run that finds it held
  exits 0 without doing anything. Give the lock a shared store when several hosts run them.

### Added

- Scheduled catch-up (keycloak-cluster TDD-007): the catch-up and the reconcile run through the core's
  `JobRunner`, one run per job and realm at a time under `symfony/lock` (`lock.factory`, or
  `events.lock_factory`), each outcome kept in the cache (`events.status_store`, `events.status_pool`).
- `keycloak:events:status [--job=catch-up|reconcile] [--realm=] [--max-age=30m]`: when the job last succeeded,
  the last failure, and exit 1 when no run succeeded within `--max-age`.
- `events.lock_ttl` (default 900 s): how long a crashed run can hold the lock.
- A Symfony Scheduler and cron recipe in `docs/keycloak-events.md`.

### Changed

- A catch-up without a stored cursor and without `--since` or `--from-start` is recorded as a failed run, so
  `keycloak:events:status` shows it.
- The default sink is the core's `Psr14EventSink`, without the 0.7 dispatch under the old event names.

### Removed

- `src/deprecated-aliases.php`, `DeprecatedServiceIdsPass`, `EventDispatcherSink` and the deprecated reason code
  (see "Upgrade from 0.7").

## [0.7.1] — 2026-12-30

### Changed

- Accepts keycloak-bridge-core 0.2 and keycloak-php-client 0.9 as well as 0.1 and 0.8
  (`^0.1 || ^0.2`, `^0.8 || ^0.9`), so a Symfony app can run the same core and client as the Laravel bridge 0.2
  and the Yii3 bridge (keycloak-cluster TASK-081). The bundle uses only API that both lines have. No code changed.

### Documentation

- The quick start asks for a PSR-18 client with timeouts, and shows the framework client behind `Psr18Client`.
  Without them, a key fetch during a Keycloak outage waits 60 s (keycloak-cluster post-M7 audit C2).

## [0.7.0] — 2026-12-28

The bundle now runs on [`apacheborys/keycloak-bridge-core`](https://github.com/apacheborys/keycloak-bridge-core)
^0.1. The core holds the code that has no Symfony in it, so the Laravel bridge can share it (keycloak-cluster ADR 0016,
TDD-005 §4.3). Configuration keys, service ids, command names, the route, HTTP answers and log messages are
unchanged.

### Upgrade

- **Apps that only configure the bundle** change nothing.
- **Classes moved to the core.** The old names still work until 0.8.0: `src/deprecated-aliases.php` declares
  them when Composer's autoloader loads. They are declared eagerly because `instanceof`, `catch` and parameter
  types never autoload a class. Switch your `use` lines to the new names:

  | 0.6 name (`Apacheborys\SymfonyKeycloakBridgeBundle\…`) | Core name (`Apacheborys\KeycloakBridgeCore\…`) |
  |---|---|
  | `Event\CacheCatchUpCursorStore`, `Event\CatchUpCursorStoreInterface`, `Event\EventHandling`, `Event\KeycloakEventHandler`, `Event\KeycloakUserMissing`, `Event\KeycloakUserReconciled`, `Event\LocalUserIteratorInterface` | `Events\…` (same class names) |
  | `Model\UserEntityConfig`, `Model\UserEntityAttributeConfig`, `Factory\UserEntityConfigFactory` | `Config\…` |
  | `Mapper\LocalEntityMapper`, `Mapper\CallsignedLocalUserMapper` | `Mapper\…` |
  | `Service\Internal\CallsignValuePrefixer` | `Callsign\CallsignValuePrefixer` |
  | `Service\KeycloakBootstrapper` | `Bootstrap\KeycloakBootstrapper` |
  | `Service\SigningKeyRefresher` | `SigningKeys\SigningKeyRefresher` |

  The aliases carry no `@deprecated` tag, so static analysis does not flag the old names. This table and the
  removal in 0.8.0 are the notice.
- **Service ids.** The 0.6 ids of the moved services, for example
  `Apacheborys\SymfonyKeycloakBridgeBundle\Service\Internal\CallsignValuePrefixer`, stay as deprecated aliases
  of the new ids until 0.8.0. A service that type-hints an old name is still autowired, and Symfony logs a
  deprecation for it. A `mapper:` given by the old `LocalEntityMapper` name still means the bundle's mapper.
- **Listeners.** Symfony names an event after its object's class, and the class alias does not change that. So
  `KeycloakUserReconciled` and `KeycloakUserMissing` are now dispatched under their core names. Until 0.8.0 they
  are dispatched under the old names too, with a deprecation, but only when an app listens there. This is the new
  `Event\EventDispatcherSink`.
- **Messenger handlers (manual step).** With `events.messenger_bus` set, Messenger finds handlers and routing by
  the message's class. A handler or `routing` entry that names `KeycloakUserReconciled` or `KeycloakUserMissing`
  by its old name no longer matches. Switch it to the core name when you upgrade. The client's event classes
  (`UserCreated`, …) did not move, so their handlers are not affected.
- **Constructors that changed.** The container builds all of these. Only an app that builds one itself changes
  that call:
  - `KeycloakEventHandler(pool, sink, ttl)`: an `EventSinkInterface` replaces the dispatcher and the bus.
    `Psr14EventSink` wraps an event dispatcher, and the bundle's `Event\MessengerEventSink` wraps a bus.
  - `UserEntityAttributeConfig` takes a property reader as its last argument. It defaults to the reflection
    reader of 0.6.
  - `KeycloakEventWebhookController(WebhookRequestHandler)`.
  - `EventsCatchUpCommand(EventsCatchUp, realm)` and `EventsReconcileCommand(EventsReconciler, realm)`.
- **Dependencies.** The bundle no longer requires `psr/cache`, `psr/event-dispatcher` and `ramsey/uuid`
  directly, because the core requires them. It now requires `symfony/event-dispatcher`, which
  FrameworkBundle already installs.
- **New repository.** The bundle requires `apacheborys/keycloak-bridge-core` ^0.1, which is not on Packagist yet.
  Add its VCS repository to the application before `composer update`, as in
  [quick-start](docs/quick-start.md#0-install): Composer does not inherit repositories from dependencies.

### Changed

- `KeycloakJwtAuthenticator` keeps its 0.6 constructor and builds the core's `JwtRequestAuthenticator` from it.
- The JWT checks, the webhook's answers and the catch-up and reconcile loops are the core's. The tests in this
  repository are unchanged apart from their imports and constructors.
  - `KeycloakJwtAuthenticationException::fromFailure()` turns the core's failure into the bundle's exception,
    with the same message, reason and status.
  - The deprecated `signature_validation_failed` reason and its factory are now removed in 0.8.0, together with
    the aliases. They were announced for removal in 0.6, but were not removed then.
- `UserEntityConfig` refuses a blank realm. The Config tree already refused one, so only a config built by hand
  can see this.
- The user entity configs are built with `UserEntityConfig::fromArray()`, so the defaults live in one place. The
  tree still validates first, for its messages.

## [0.6.0] — 2026-12-27

Requires `keycloak-php-client` ^0.8 (upgrade the client with the bundle). New dependencies: `psr/cache`, `psr/event-dispatcher`, `symfony/routing`
(all already present in a Symfony application).

### Added

- `keycloak_bridge.events`: Keycloak user events from keycloak-event-delivery
  ([Keycloak events](docs/keycloak-events.md), keycloak-cluster TASK-062). Off unless enabled.
  - A webhook route (`type: keycloak_bridge_events`) that checks the signature, drops repeats and dispatches the
    client's event classes (`UserCreated`, `UserDeleted`, …) to the event dispatcher or a Messenger bus.
  - `keycloak:events:catch-up` reads Keycloak's stored events (26.8+) from a stored cursor.
  - `keycloak:events:reconcile` dispatches `KeycloakUserReconciled` for every user and, with a
    `LocalUserIteratorInterface`, `KeycloakUserMissing` for local users that Keycloak no longer has.

## [0.5.4] — 2026-12-26

Works with `keycloak-php-client` 0.5.2, 0.6 and 0.7. Client 0.7 checks the token type too; with the bundle's own
check, older clients are covered as well.

### Changed

- Requires `apacheborys/keycloak-php-client` ^0.5.2, ^0.6 or ^0.7.

### Security

- `KeycloakJwtAuthenticator` accepts only access tokens (`typ` "Bearer"). Keycloak signs ID tokens with the same
  key and issuer, and their audience is the client, so a firewall whose `allowed_audiences` include its own client
  id could have accepted an ID token. Until now only the client's required `scope` claim kept ID tokens out. Any
  other type now fails with `token_validation_failed` before Keycloak is asked. The check works with every
  supported client version. Audit finding A1, keycloak-cluster TASK-053.

## [0.5.3] — 2026-12-26

Works with `keycloak-php-client` 0.5.2 and 0.6. Upgrade notes:

- Client 0.6 no longer requires `php-http/discovery`. If your application uses it and got it only through the
  client, require it yourself.
- Code that read the undocumented `_keycloak_bridge.jwt.*` request attributes reads the token from the security
  token instead (`KeycloakJwtUser`).
- The deprecated members below still work; they are removed in 0.6.

### Deprecated

- `KeycloakJwtAuthenticationException::signatureValidationFailed()` and `REASON_SIGNATURE_VALIDATION_FAILED`. The
  bundle no longer emits them: a bad signature is reported as `token_validation_failed`. They will be removed in 0.6.

### Changed

- Requires `apacheborys/keycloak-php-client` ^0.5.2 or ^0.6. Release 0.5.2 accepts the `acr` "0" Keycloak issues for sessions
  re-used through the SSO cookie. The bundle's own checks of the role claims are gone, because the client checks
  them (0.5.1). `KeycloakJwtUser` is the one place that trims and deduplicates roles and adds `ROLE_USER`.
- Declares what it uses: `psr/http-client`, `psr/http-factory`, `ramsey/uuid`, `symfony/cache` and
  `symfony/password-hasher`. All of them already came in through the client or Symfony, so installs do not change.
- `KeycloakJwtAuthenticator::supports()` no longer parses the token, and the authenticator no longer stores the raw
  and parsed token in the `_keycloak_bridge.jwt.*` request attributes (never documented). Which requests it
  supports, and how it accepts or rejects them, is unchanged.

### Changed (development only)

- `composer deps:check`: `composer validate --strict`, `composer normalize --dry-run` (ergebnis/composer-normalize),
  `composer audit` and shipmonk/composer-dependency-analyser (`composer-dependency-analyser.php`). Part of
  `composer check` and of CI. `psr/http-message` and `symfony/filesystem`, used by tests only, are dev requirements;
  the `php-http/discovery` plugin is not allowed to run.
- Mutation testing with Infection for the security-critical code: `PasswordHashExporter`, the JWT authenticator and
  user, the entity mapper, the callsign prefixer (`composer test:mutation`). The floor is 92 % MSI (covered code:
  93 % at introduction) and only goes up. New tests pin the exporter to Symfony's own hasher defaults.
- Line-coverage floor of 85 % (`composer test:coverage`, pcov; `scripts/check-coverage.php`). It only goes up.
- Test kernels compile their container into a per-process directory, removed at exit: a container left by an
  earlier run skipped the extension and compiler passes, so those tests depended on what ran before.

## [0.5.2] — 2026-12-25

### Fixed

- `UnsupportedPasswordHasher` named the user's class as a "hasher" when no hasher was configured for that class.
  The message now names the `security.password_hashers` entry, or the user class for an unconfigured class.

### Changed (development only)

- Code style: PHP CS Fixer with PER-CS 2.0 (`composer cs:fix` applies it). PHP_CodeSniffer keeps the
  120-character limit, PSR-1 and the ban on debug functions. `composer cs:check` replaces `composer phpcs`.
- PHPUnit `^13.5` and PHP_CodeSniffer `^4.0`, as in the client.

## [0.5.1] — 2026-12-25

### Fixed

- `KeycloakJwtAuthenticationException::__unserialize()` checks the shape of its input and throws
  `UnexpectedValueException` on malformed data.

### Changed (development only)

- PHPStan runs at `max`, with the strict and deprecation rules.

## [0.5.0] — 2026-12-25

Requires keycloak-php-client 0.5.

### Added

- `PasswordHashExporter::export($user)` turns a Symfony user's stored password hash into a `PasswordDto` for
  [keycloak-legacy-hash](https://github.com/apacheborys/keycloak-legacy-password-hash-provider-extension), so that
  users keep their passwords (keycloak-cluster ADR 0011, TDD-003 §4.7).
  - It follows the hasher configuration that SecurityBundle resolved, including `migrate_from` and the PBKDF2 and
    SHA-512 fallbacks Symfony adds to native hashers.
  - It throws `UnsupportedPasswordHasher` for what cannot be exported.
  - Guide: [Moving users with their passwords](docs/migrating-passwords.md).

### Changed

- Requires `apacheborys/keycloak-php-client` `^0.5` (it was `^0.4`). Upgrading: also read the client's 0.5.0 notes.
  The base64 salt changes what a salted hash import sends.

## [0.4.2] — 2026-12-25

### Added

- **Symfony 8 support.** Every `symfony/*` requirement is now `^7.4 || ^8.0`. CI runs each PHP version (8.4, 8.5,
  8.6) on Symfony 7.4 and on Symfony 8.2.

### Changed

- `KeycloakJwtUser::eraseCredentials()` stays for Symfony 7.4, where `UserInterface` still declares it, but has no
  `#[\Override]` (Symfony 8 removed the method) and is marked `#[\Deprecated]`, as Symfony 7.4 asks.
- `KeycloakJwtAuthenticator::supports()` returns `bool` and `onAuthenticationFailure()` returns `Response`: they
  never returned `null`. The class is final, so no subclass is affected.
- Development: PHPStan 2 and Rector 2 (PHPStan 1 cannot read Symfony 8's PHP 8.4 syntax).

## [0.4.1] — 2026-12-25

### Changed

- Requires `apacheborys/keycloak-php-client` **^0.4**: it works with Keycloak 26.8 (and still 26.0). The bundle does
  not call `JwtPayload::getJti()`, whose return type changed to `string`, so its own API is unchanged.

### Documentation

- Keycloak 26.8+: the API client needs the default client scope `kc-admin-api`, or Admin API calls get 401
  ([configuration](docs/configuration.md#bootstrap)).

## [0.4.0] — 2026-12-25

### Added

- **`bin/console keycloak:bootstrap`**: creates or reconciles the Keycloak attributes and JWT mappers of every
  configured user entity (`--entity` limits the run). Idempotent; a failing entity is reported, the others still
  run, and the exit code is non-zero. Applications no longer need their own bootstrap command; if yours is also
  named `keycloak:bootstrap`, remove it or rename it.
- `KeycloakBootstrapper::bootstrap(string $userEntityClass)` (identifier attribute, then the other synced
  attributes, each once) and `userEntityClasses()`.

## [0.3.0] — 2026-12-24

### Changed

- Requires `apacheborys/keycloak-php-client` **^0.3**: signing keys are cached as one set per realm with a short
  TTL, bounded refresh, stale grace and stampede protection (see its
  [CHANGELOG](https://github.com/apacheborys/keycloak-php-client/blob/main/CHANGELOG.md) and ADR 0008).
- **`cache_pool` defaults to `cache.app`** (it was `null`, which meant no cache at all). Set `cache_pool: null`
  to opt out; the container build log then warns.
- The configured logger now also receives the client's signing-key warnings (failed refreshes).

### Added

- `signing_keys` options: `ttl`, `refresh_interval`, `stale_grace`, `discovery_ttl`, `refresh_ahead_ratio`,
  `cold_start_wait_ms`, `warm_up`. Ranges are validated when the container is built.
- Command `keycloak:signing-keys:refresh [--realm=...]` for a scheduled refresh (cron). It exits non-zero on
  failure.
- Cache warmer: `cache:warmup` / `cache:clear` fetch the keys of the realms in `security.allowed_issuers`
  (optional, never fails the warm-up; disable with `signing_keys.warm_up: false`).
- Dependency `symfony/console`.

### Upgrading from 0.2

1. Require `apacheborys/symfony-keycloak-bundle: ^0.3` (it pulls client `^0.3`).
2. If you set `cache_pool` before, nothing changes. If you did not, `cache.app` is used now. For several hosts,
   configure a shared pool (Redis, Memcached). Keep it private to the application.
3. Optionally schedule `keycloak:signing-keys:refresh` every 5 minutes, and give the PSR-18 client a short
   timeout (2–5 s).

## [0.2.0] — 2026-12-24

### Changed

- Requires `apacheborys/keycloak-php-client` **^0.2** (see its
  [CHANGELOG](https://github.com/apacheborys/keycloak-php-client/blob/main/CHANGELOG.md)).
- **An attribute created by bootstrap without `required` is optional.** With client 0.1 the
  identifier attribute was created with `required: {roles: [admin, user]}`.
- `required` keeps its meaning. It is now passed to the client as the attribute's declared
  requirement, and the client creates or reconciles it in the same single write as validators and
  permissions:
  - omitted: nothing is declared, and an existing attribute keeps the realm's rule;
  - `false`: optional, and a stored rule is removed;
  - `true`: required for every role and scope;
  - `{roles, scopes}`: required by that rule.
- **BC break:** `KeycloakBootstrapper` no longer takes `KeycloakHttpClientInterface`. Its
  constructor is `(KeycloakUserIdentifierAttributeServiceInterface, iterable $userEntityConfigs)`.
  This only matters if you wire it by hand.
- **BC break:** `UserEntityAttributeConfig::getRequired()` is replaced by `getRequirement()`, which
  returns `?AttributeRequirement`.
- Every attribute that bootstrap creates or reconciles is editable by administrators only:
  `admin` is kept in `permissions.edit` and `user` is removed. This has been the case since 0.1.2
  through the client and is now documented. The application writes these values through the admin
  API, and a user-editable mapped attribute would let users change what the application trusts.

### Removed

- The bootstrapper's own read-and-rewrite of the `required` rule, which the client now does.

### Upgrading from 0.1

1. Update the constraint to `"apacheborys/symfony-keycloak-bundle": "^0.2"`. Composer pulls client
   `^0.2`. If your own code uses client DTOs, follow the client's upgrade notes.
2. **Repair a realm that client 0.1 made required.** Set `required: false` on the identifier
   mapping and run bootstrap once. If you rely on the implicit identifier mapping, add it to
   `attributes_map`: `- { property: 'id', required: false }`. The name stays `external-user-id`
   unless you set `attribute_name`. Users without a value — the realm admin,
   service accounts, users created before the migration — are otherwise affected in one of two ways:
   - **login blocked** ("Account is not fully set up", or the "update profile" step), while users may
     edit the attribute;
   - **user sync fails** with `error-user-attribute-required` on admin-API creates and updates, once
     only admins may edit it.
3. **To keep the attribute required**, set `required` explicitly, for example
   `required: { roles: ['admin'] }`. Without it, a new realm gets an optional attribute.
4. If you wire `KeycloakBootstrapper` by hand, drop the HTTP-client argument. If you call
   `getRequired()`, switch to `getRequirement()?->getRule()`.

## [0.1.3] — 2026-12-24

### Changed

- Tested on PHP 8.4, 8.5 and 8.6.

## [0.1.2] — 2026-12-24

### Security

- Requires `apacheborys/keycloak-php-client` ^0.1.1. The identifier attribute is editable by
  administrators only, and existing attributes are reconciled on bootstrap. Run bootstrap once after
  upgrading. See [GHSA-f9cc-wgh4-rmfq](https://github.com/apacheborys/symfony-keycloak-bundle/security/advisories/GHSA-f9cc-wgh4-rmfq).

[Unreleased]: https://github.com/apacheborys/symfony-keycloak-bundle/compare/0.9.0...HEAD
[0.9.0]: https://github.com/apacheborys/symfony-keycloak-bundle/compare/0.8.0...0.9.0
[0.8.0]: https://github.com/apacheborys/symfony-keycloak-bundle/compare/0.7.1...0.8.0
[0.7.1]: https://github.com/apacheborys/symfony-keycloak-bundle/compare/0.7.0...0.7.1
[0.7.0]: https://github.com/apacheborys/symfony-keycloak-bundle/compare/0.6.0...0.7.0
[0.6.0]: https://github.com/apacheborys/symfony-keycloak-bundle/compare/0.5.4...0.6.0
[0.5.4]: https://github.com/apacheborys/symfony-keycloak-bundle/compare/0.5.3...0.5.4
[0.5.3]: https://github.com/apacheborys/symfony-keycloak-bundle/compare/0.5.2...0.5.3
[0.5.2]: https://github.com/apacheborys/symfony-keycloak-bundle/compare/0.5.1...0.5.2
[0.5.1]: https://github.com/apacheborys/symfony-keycloak-bundle/compare/0.5.0...0.5.1
[0.5.0]: https://github.com/apacheborys/symfony-keycloak-bundle/compare/0.4.2...0.5.0
[0.4.2]: https://github.com/apacheborys/symfony-keycloak-bundle/compare/0.4.1...0.4.2
[0.4.1]: https://github.com/apacheborys/symfony-keycloak-bundle/compare/0.4.0...0.4.1
[0.4.0]: https://github.com/apacheborys/symfony-keycloak-bundle/compare/0.3.0...0.4.0
[0.3.0]: https://github.com/apacheborys/symfony-keycloak-bundle/compare/0.2.0...0.3.0
[0.2.0]: https://github.com/apacheborys/symfony-keycloak-bundle/compare/0.1.3...0.2.0
[0.1.3]: https://github.com/apacheborys/symfony-keycloak-bundle/compare/0.1.2...0.1.3
[0.1.2]: https://github.com/apacheborys/symfony-keycloak-bundle/compare/0.1.1...0.1.2
