# Symfony Keycloak Bridge Bundle

`apacheborys/symfony-keycloak-bundle` is a thin Symfony bridge over
`apacheborys/keycloak-php-client`.

The goal is simple:

- keep your Symfony user entity as the source of truth
- map it into Keycloak with very little configuration
- verify Keycloak JWT tokens inside Symfony Security
- still leave enough extension points for real-world projects

In the happy path you configure only:

- Keycloak base client credentials
- explicit trusted JWT issuers and accepted API audiences
- a unique application `callsign`
- the target realm for each user entity

User mapping defaults can be inferred:

- the bundle uses `KeycloakUserInterface::getId()` as the canonical local identifier automatically
- the bundle prepends the configured `callsign.` to every Keycloak-facing attribute value and role name
- the default mapper projects that identifier into Keycloak attributes through that `callsign`
- the same identifier is expected in JWT payload automatically
- custom attribute mapping, role projection, and custom mappers stay opt-in
- `bin/console keycloak:bootstrap` creates or reconciles the Keycloak attributes and JWT mappers of every configured
  user entity; run it on deploy (idempotent)
- Keycloak signing keys are cached in `cache.app`, warmed up by `cache:warmup` / `cache:clear`, and can be refreshed
  by cron with `bin/console keycloak:signing-keys:refresh` (see [`signing_keys`](docs/configuration.md#signing_keys))

```mermaid
flowchart LR
    A[Local User Object] --> B[Symfony Keycloak Bridge Bundle]
    B --> C[LocalEntityMapper]
    C --> D[apacheborys/keycloak-php-client]
    D --> E[Keycloak]
    E --> F[JWT with local identifier claim]
    F --> G[KeycloakJwtAuthenticator]
```

## Install

Requires PHP 8.4 or newer (tested on 8.4, 8.5 and 8.6) and `keycloak-php-client` ^0.3.

Configure both VCS repositories in the consuming application's `composer.json`
before installing. Composer does not inherit repository definitions from dependencies.

```bash
composer config repositories.keycloak-php-client vcs https://github.com/apacheborys/keycloak-php-client
composer config repositories.symfony-keycloak-bundle vcs https://github.com/apacheborys/symfony-keycloak-bundle
composer require apacheborys/symfony-keycloak-bundle
```

The client dependency uses a stable tag; `minimum-stability: stable` is supported.

Enable the bundle:

```php
// config/bundles.php
return [
    Apacheborys\SymfonyKeycloakBridgeBundle\KeycloakBridgeBundle::class => ['all' => true],
];
```

## Minimal Config

```yaml
# config/packages/keycloak_bridge.yaml
keycloak_bridge:
  base_url: '%env(KEYCLOAK_BASE_URL)%'
  client_realm: '%env(KEYCLOAK_CLIENT_REALM)%'
  client_id: '%env(KEYCLOAK_CLIENT_ID)%'
  client_secret: '%env(KEYCLOAK_CLIENT_SECRET)%'
  callsign: '%env(KEYCLOAK_CALLSIGN)%'
  security:
    allowed_issuers: ['%env(KEYCLOAK_TOKEN_ISSUER)%']
    allowed_audiences: ['%env(KEYCLOAK_API_AUDIENCE)%']
  user_entities:
    App\Entity\User:
      realm: '%env(KEYCLOAK_USERS_REALM)%'
```

That is enough to start:

- `App\Entity\User` must implement `Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface`
- `callsign` must be unique per application that talks to the same Keycloak realms
- the bundle uses `KeycloakUserInterface::getId()` as the local-to-Keycloak reference value
- that identifier is automatically added to Keycloak attributes during user sync under `external-user-id`
- the stored Keycloak value becomes `callsign.<local-id>`, for example `billing.58f5b67f-bcf4-4d12-86a3-a54f7704f326`
- the same prefixed value is expected in JWT payload after you bootstrap the Keycloak attribute once under `external_user_id`
- `KeycloakJwtAuthenticator` strips the `callsign.` prefix back off and exposes the raw local identifier to Symfony

This minimal setup assumes your container already provides:

- a PSR-18 HTTP client
- PSR-17 request and stream factories

Important distinction:

- `getId()` is used as the local-to-Keycloak reference attribute value
- `getKeycloakId()` is used first for Keycloak-side update, delete, and lookup operations
- if `getKeycloakId()` is `null`, the client falls back to the mapped local-id Keycloak attribute using the callsigned value returned by the mapper

## Start Here

- [Quick Start](docs/quick-start.md)
  Full happy-path example with minimal config, one-time bootstrap through `KeycloakBootstrapper`, and create/update/delete calls.
- [Configuration Guide](docs/configuration.md)
  Required fields, optional fields, `attributes_map`, `required`, entity-level `role` settings, custom mapper wiring, and automatic identifier behavior.
- [Security Guide](docs/security.md)
  `KeycloakJwtAuthenticator`, JWT identifier claim resolution, firewall setup, and role extraction.

## Authentication Failure Handling

`KeycloakJwtAuthenticator` catches the typed exception model provided by
`apacheborys/keycloak-php-client` during JWT verification.

Behavior summary:

- malformed or otherwise invalid JWT input still returns `401 Unauthorized`
- typed Keycloak or JWKS infrastructure failures are converted into controlled JSON responses
- by default those failures keep their mapped operational status codes:
  `429` for rate limiting, `502` for invalid Keycloak responses, and `503` for temporary
  upstream unavailability
- if you set `keycloak_bridge.security.expose_infrastructure_failure_status: false`, the
  authenticator always responds with `401` instead

The default client reports technical verification failures as `false`, resulting
in `401` / `token_validation_failed`. The upstream status mappings above apply
when an injected acceptance service propagates typed Keycloak exceptions.

The response body is intentionally minimal and safe:

```json
{
  "message": "Authentication failed.",
  "reason": "keycloak_unavailable"
}
```

Security guarantees:

- raw JWT values are never returned to clients
- the `Authorization` header is never returned to clients
- `client_secret`, `access_token`, `refresh_token`, and `password` values are never returned
- raw Keycloak response bodies are not exposed to end users

If `logger_service` is configured, the authenticator logs sanitized diagnostic context from
`KeycloakErrorContext`, including HTTP method, sanitized URI, status code, sanitized Keycloak
error fields, correlation id, and exception class.

## Services

You can autowire these interfaces directly:

- `Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface`
- `Apacheborys\KeycloakPhpClient\Service\KeycloakServiceInterface`
- `Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface`
- `Apacheborys\KeycloakPhpClient\Service\KeycloakJwtVerificationServiceInterface`
- `Apacheborys\KeycloakPhpClient\Service\KeycloakOidcAuthenticationServiceInterface`
- `Apacheborys\KeycloakPhpClient\Service\KeycloakUserIdentifierAttributeServiceInterface`
- `Apacheborys\KeycloakPhpClient\Service\KeycloakUserManagementServiceInterface`
- `Apacheborys\KeycloakPhpClient\Service\KeycloakRealmServiceInterface`
- `Apacheborys\SymfonyKeycloakBridgeBundle\Security\KeycloakJwtAuthenticator`
- `Apacheborys\SymfonyKeycloakBridgeBundle\Service\KeycloakBootstrapper`

`KeycloakJwtAcceptanceServiceInterface` resolves to `KeycloakService` and requires
`verifyJwt($jwt, $allowedIssuers, $allowedAudiences)`. The authenticator uses this
contract. `KeycloakJwtVerificationServiceInterface` resolves to the separate
technical verifier and does not apply the application's issuer/audience allowlists.

## Design Notes

- The bundle does not mutate Keycloak realm configuration automatically during `createUser()`, `updateUser()`, or `loginUser()`.
- Keycloak profile attribute bootstrap is explicit: run `bin/console keycloak:bootstrap` (all configured user entities, or
  `--entity='App\Entity\User'`), or call `KeycloakBootstrapper::bootstrap()` from your own code.
- The default mapper is intentionally conservative; if your app needs different login or projection rules, switch the entity to a custom mapper.
- Changes and upgrade notes: [`CHANGELOG.md`](CHANGELOG.md). Architecture decisions (ADRs) for this bundle and the client: [keycloak-cluster/docs/architecture](https://github.com/apacheborys/keycloak-cluster/blob/main/docs/architecture/README.md).

## Development

```bash
composer install
composer check
```

To enable git hooks:

```bash
git config core.hooksPath .githooks
```
