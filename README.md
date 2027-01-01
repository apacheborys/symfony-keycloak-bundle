# Symfony Keycloak Bridge Bundle

A thin Symfony bridge over [`keycloak-php-client`](https://github.com/apacheborys/keycloak-php-client): your Symfony
user entity stays the source of truth, is synced to Keycloak with little configuration, and Keycloak JWTs are
verified inside Symfony Security.

## Quickstart

Needs Symfony 7.4 or 8 and a user entity implementing `KeycloakUserInterface`; values from the [demo stand](https://github.com/apacheborys/keycloak-cluster).

```bash
composer config repositories.keycloak-php-client '{"type": "vcs", "url": "https://github.com/apacheborys/keycloak-php-client", "no-api": true}'
composer config repositories.keycloak-bridge-core '{"type": "vcs", "url": "https://github.com/apacheborys/keycloak-bridge-core", "no-api": true}'
composer config repositories.symfony-keycloak-bundle '{"type": "vcs", "url": "https://github.com/apacheborys/symfony-keycloak-bundle", "no-api": true}'
composer require apacheborys/symfony-keycloak-bundle symfony/http-client nyholm/psr7
```

Add `Apacheborys\SymfonyKeycloakBridgeBundle\KeycloakBridgeBundle::class => ['all' => true]` to `config/bundles.php`,
put `KEYCLOAK_CLIENT_SECRET=local-demo-secret-not-for-production` in `.env.local`, create `config/packages/keycloak_bridge.yaml`:

```yaml
keycloak_bridge:
  base_url: 'http://localhost:8080'
  client_realm: demo
  client_id: backend
  client_secret: '%env(KEYCLOAK_CLIENT_SECRET)%'
  callsign: myapp
  security: { allowed_issuers: ['http://localhost:8080/realms/demo'], allowed_audiences: [account] }
  user_entities: { App\Entity\User: { realm: demo } }
```

Then `bin/console keycloak:bootstrap` creates the identifier attribute `external-user-id` and its JWT claim in Keycloak.

## Next steps

- [Quick start](docs/quick-start.md): the same path in detail, then creating, updating and deleting users.
- [Configuration](docs/configuration.md): every option, `attributes_map`, roles, custom mappers, bootstrap on deploy,
  the signing-key cache, the services you can autowire.
- [Security](docs/security.md): `KeycloakJwtAuthenticator` and the firewall, how the identifier claim becomes the
  Symfony user, roles, failure responses and what is logged.
- [Keycloak events](docs/keycloak-events.md): user changes in Keycloak reach your listeners once, signed and
  retried, with commands that fetch what was missed on a schedule and a status check for monitoring.
- [Moving users with their passwords](docs/migrating-passwords.md): `PasswordHashExporter` exports a Symfony user's
  password hash for Keycloak.
- [Moving users into Keycloak](docs/migrating-users.md): `keycloak:users:migrate`, the pre-flight, forwarding the
  passwords your app changes until the cut-over, and the legacy-hash report.
- [Operating rules](https://github.com/apacheborys/keycloak-cluster/blob/main/docs/stack.md): TLS for `base_url`, verified JWTs stay valid until they expire,
  the supported Keycloak range.
- Your own Keycloak client and its roles:
  [client setup](https://github.com/apacheborys/keycloak-php-client/blob/main/docs/keycloak-api-client-setup.md).

Changes and upgrade notes: [`CHANGELOG.md`](CHANGELOG.md). Architecture decisions (ADRs) for this bundle and the
client: [keycloak-cluster/docs/architecture](https://github.com/apacheborys/keycloak-cluster/blob/main/docs/architecture/README.md).

## Development

```bash
composer install
composer check
git config core.hooksPath .githooks   # optional: git hooks
```
