# Configuration Guide

This bundle is designed so the required configuration stays small, while advanced customization remains explicit.

## Required Fields

```yaml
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

That is the minimum supported public configuration.

## Automatic Behavior

When you keep configuration minimal, the bridge still does real work for you:

- `App\Entity\User` must implement `Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface`
- `callsign` is required and should be unique per application
- `KeycloakUserInterface::getId()` is treated as the canonical local identifier automatically
- that identifier mapping is inserted into `attributes_map` automatically under `external-user-id`, unless you override it
- every mapped Keycloak attribute value is stored as `callsign.<value>`
- every mapped Keycloak role name is stored as `callsign.` + projected role name
- if the identifier mapping has no explicit `jwt_claim_name`, the bridge derives one automatically
- `LocalEntityMapper` is selected automatically unless you replace it

## Top-Level Options

| Option | Required | Purpose |
| --- | --- | --- |
| `base_url` | yes | Keycloak base URL, for example `https://keycloak.example.com` |
| `client_realm` | yes | Realm where the client credentials live |
| `client_id` | yes | Keycloak client ID used by the bridge |
| `client_secret` | yes | Keycloak client secret |
| `callsign` | yes | Unique application callsign prepended to every Keycloak-facing attribute value and role name |
| `http_client_service` | no | Symfony service ID for PSR-18 client |
| `request_factory_service` | no | Symfony service ID for PSR-17 request factory |
| `stream_factory_service` | no | Symfony service ID for PSR-17 stream factory |
| `cache_pool` | no | PSR-6 cache pool service ID. Default `cache.app`; `null` caches signing keys per process only (see [`signing_keys`](#signing_keys)) |
| `logger_service` | no | PSR-3 logger service ID |
| `realm_list_ttl` | no | Cache TTL for realm listing |
| `signing_keys` | no | Signing-key cache for JWT verification, see [`signing_keys`](#signing_keys) |
| `security.allowed_issuers` | yes | Non-empty list of exact trusted issuer URLs, including `/realms/<realm>` |
| `security.allowed_audiences` | yes | Non-empty list of accepted API/resource audiences |
| `security.expose_infrastructure_failure_status` | no | Keep operational `429`/`502`/`503` statuses from authenticator failures instead of collapsing them to `401` |

If you omit the service IDs, the bundle relies on container aliases for the related PSR interfaces.

## `security`

Use the `security` block for explicit JWT acceptance rules and the failure-response policy.

```yaml
keycloak_bridge:
  security:
    allowed_issuers: ['https://keycloak.example.com/realms/users']
    allowed_audiences: ['orders-api']
    expose_infrastructure_failure_status: true
```

Options:

| Option | Required | Default | Purpose |
| --- | --- | --- | --- |
| `allowed_issuers` | yes | none | Exact, case-sensitive issuer values. No trust inferred from `base_url` or the realm used by client credentials. |
| `allowed_audiences` | yes | none | API/resource audiences; at least one must match a token audience exactly. Independent of `client_id` and `azp`. |
| `expose_infrastructure_failure_status` | no | `true` | When `true`, authentication failures caused by Keycloak rate limiting, invalid upstream responses, or temporary unavailability keep their mapped HTTP statuses. When `false`, the authenticator always returns `401` while still returning a safe reason code and still logging the real upstream context. |

Both lists are required, even if the application has not enabled the JWT firewall yet.
Missing, empty, associative, or non-string/blank entries fail configuration processing.
For multiple values, use YAML lists; individual entries can come from environment
variables, as in the minimal configuration above. Values are not trimmed or normalized.

Behavior:

- `true` is the operationally precise default
- `false` is useful when you want every authentication failure to look identical to clients
- this option affects only the HTTP status code returned by `KeycloakJwtAuthenticator`
- logging behavior is unchanged; typed Keycloak failures still log sanitized diagnostic context when `logger_service` is configured
- invalid or malformed JWT input still returns `401` in both modes
- the response body remains the same safe JSON shape in both modes:

```json
{
  "message": "Authentication failed.",
  "reason": "keycloak_unavailable"
}
```

## `signing_keys`

Every JWT verification needs the realm's signing keys. The client caches them in `cache_pool` by the rules of
ADR 0008: one set per realm with a short TTL, at most one refresh per interval, the last good set during
Keycloak outages, refresh ahead to avoid an avalanche at expiry, and a short wait on a cold start instead of
401s. Details: the client's [Signing-Key Cache](https://github.com/apacheborys/keycloak-php-client/blob/main/docs/signing-key-cache.md).

```yaml
keycloak_bridge:
  cache_pool: cache.app            # default; must be shared by all processes and private to the app
  signing_keys:
    ttl: 600                       # seconds the key set is trusted (60–86400)
    refresh_interval: 30           # at most one refresh per realm per interval (1–ttl)
    stale_grace: 3600              # last good set during outages, then fail closed (0–86400, 0 disables)
    discovery_ttl: 3600            # discovery document (60–86400)
    refresh_ahead_ratio: 0.2       # refresh early in the last 20 % of the ttl (0–0.5, 0 disables)
    cold_start_wait_ms: 1000       # wait for another process's refresh instead of a 401 (0–5000)
    warm_up: true                  # fetch the keys during cache:warmup / cache:clear
```

**Pool.** `cache.app` is the default. With the default filesystem adapter it is shared by the processes of one
host. For several hosts, point `cache_pool` at a Redis or Memcached pool, so the refresh limit holds across
hosts and one warm-up serves all of them. Cached keys are trusted for verification, so the pool must be
private to the application. With `cache_pool: null` the keys are cached per process: under PHP-FPM that is
one request, and the container build log, the refresh command and the warmer say so.

**Warm-up on deploy.** With `warm_up: true` (default), `cache:warmup` and `cache:clear` fetch the keys of every
realm in `security.allowed_issuers`, so the first requests after a deploy find them in the pool. The warmer is
optional (`--no-optional-warmers` skips it) and never fails the warm-up. If Keycloak cannot be reached, it logs
a warning, and requests fetch the keys themselves. If you build images without access to Keycloak, give the
PSR-18 client a short timeout, or set `warm_up: false` and warm up at container start instead.

**Scheduled refresh.** `bin/console keycloak:signing-keys:refresh [--realm=users ...]` refreshes the same realms.
Run it every `ttl / 2` or more often, so request paths never fetch keys themselves:

```cron
*/5 * * * * cd /srv/app && php bin/console keycloak:signing-keys:refresh --no-interaction
```

It exits non-zero when a realm could not be refreshed. The last good set stays in the pool, so requests keep
working within `stale_grace`. The command and the web processes must share the pool. APCu does not share
memory between the CLI and PHP-FPM, so do not use it for this pool (the container build log warns when the
pool is APCu).

## `events`

Keycloak user events over a signed webhook, and the catch-up and reconcile commands. Off by default. Every
option and the setup: [Keycloak events](keycloak-events.md).

## `user_entities`

Each entry is keyed by class name:

```yaml
keycloak_bridge:
  callsign: '%env(KEYCLOAK_CALLSIGN)%'
  security:
    allowed_issuers: ['%env(KEYCLOAK_TOKEN_ISSUER)%']
    allowed_audiences: ['%env(KEYCLOAK_API_AUDIENCE)%']
  user_entities:
    App\Entity\User:
      realm: '%env(KEYCLOAK_USERS_REALM)%'
```

Per-entity options:

| Option | Required | Default | Purpose |
| --- | --- | --- | --- |
| `realm` | yes | none | Target Keycloak realm for this entity |
| `attributes_map` | no | `[]` | Additional local property to Keycloak attribute mappings |
| `role` | no | `{ allow_creation: false, prefix: '', suffix: '' }` | Entity-level role projection and auto-creation behavior |
| `mapper` | no | `Apacheborys\SymfonyKeycloakBridgeBundle\Mapper\LocalEntityMapper` | Mapper service class for this entity |

### Bootstrap

```bash
bin/console keycloak:bootstrap                              # every configured user entity, in config order
bin/console keycloak:bootstrap --entity='App\Entity\User'   # only these (repeatable)
```

For each entity it creates the identifier attribute if missing, with its JWT claim mapper, then reconciles every
other `attributes_map` entry that has `create_if_missing`, `jwt_claim_name` or `required`. It is idempotent: run it
on every deploy, before traffic. A failing entity is reported and the others still run; the exit code is then
non-zero. The service account needs the `realm-management` roles `manage-users`, `manage-clients` and
`manage-realm` in the entity's realm. On Keycloak 26.8 and later the client also needs the built-in client scope
`kc-admin-api` as a default scope (Admin API audience); without it every Admin API call gets 401.

The bundle never changes the realm configuration on its own: `createUser()`, `updateUser()` and `loginUser()` do
not touch the user profile or the mappers. Only bootstrap does.

From code, `Apacheborys\SymfonyKeycloakBridgeBundle\Service\KeycloakBootstrapper` offers the same:
`bootstrap(App\Entity\User::class)`, or the parts `ensureUserIdentifierAttribute()` and
`ensureConfiguredAttributes()`.

## `attributes_map`

Use `attributes_map` when you want to project more than just the canonical local identifier from `KeycloakUserInterface::getId()`.

```yaml
keycloak_bridge:
  callsign: '%env(KEYCLOAK_CALLSIGN)%'
  security:
    allowed_issuers: ['%env(KEYCLOAK_TOKEN_ISSUER)%']
    allowed_audiences: ['%env(KEYCLOAK_API_AUDIENCE)%']
  user_entities:
    App\Entity\User:
      realm: '%env(KEYCLOAK_USERS_REALM)%'
      attributes_map:
        - property: 'id'
          attribute_name: 'external-user-id'
          create_if_missing: true
          required: false
        - property: 'departmentCode'
          attribute_name: 'department-code'
          jwt_claim_name: 'department_code'
          required:
            roles: ['admin']
        - property: 'firstName'
          attribute_name: 'profile-first-name'
```

Per-attribute options:

| Option | Required | Default | Purpose |
| --- | --- | --- | --- |
| `property` | yes | none | Local entity property name. The reserved value `id` maps to `KeycloakUserInterface::getId()` |
| `attribute_name` | no | same as `property` | Keycloak attribute name. For the auto-injected identifier mapping, the default is `external-user-id` |
| `jwt_claim_name` | no | `null` | If set, the attribute is expected in JWT payload under that claim |
| `create_if_missing` | no | `false` | Declarative metadata for explicit Keycloak bootstrap flows |
| `required` | no | `null` | Optional Keycloak user-profile `required` rule. Accepts `false`, `true`, or `{ roles, scopes }` |

Important behavior:

- the identifier mapping for `KeycloakUserInterface::getId()` exists even if you do not declare it
- use `property: 'id'` when you want to customize that identifier mapping explicitly
- if the identifier mapping omits `attribute_name`, the bridge uses `external-user-id`
- if the identifier mapping omits `jwt_claim_name`, the bridge derives `external_user_id` from that default name
- the value stored in Keycloak for every mapped attribute is prefixed to `callsign.<value>`
- fallback user lookup uses the full callsigned attribute value returned by the mapper
- duplicated `property` values are rejected
- duplicated Keycloak `attribute_name` values are rejected
- blank names are rejected early during container build
- `required: true` means "always required"
- `required: false` explicitly removes Keycloak `required` rules during bootstrap
- omitting `required` leaves the current Keycloak rule as-is; a freshly created attribute is optional
- every attribute that bootstrap creates or reconciles is editable by administrators only: `admin` is
  kept in `permissions.edit` and `user` is removed. The application writes these values through the
  admin API, and a user-editable mapped attribute (above all the identifier) would let users change
  what the application trusts

### `required`

The bridge passes the configured value to `apacheborys/keycloak-php-client` as the attribute's
declared requirement. During bootstrap the client creates or reconciles the attribute in a single
write, together with validators and permissions.

| `required` | Declared requirement | Effect during bootstrap |
| --- | --- | --- |
| omitted / `null` | none | a new attribute is created optional; an existing attribute keeps the realm's rule |
| `false` | `AttributeRequirement::optional()` | the `required` rule is removed |
| `true` | `AttributeRequirement::required(new AttributeRequiredDto())` | required always, for every role and scope |
| `{ roles, scopes }` | `AttributeRequirement::required(new AttributeRequiredDto(roles, scopes))` | required for those roles and scopes |

Examples:

```yaml
attributes_map:
  - property: 'id'
    required: false
  - property: 'departmentCode'
    required:
      roles: ['admin']
      scopes: ['openid']
  - property: 'firstName'
    required: true
```

Be careful with a required identifier attribute (`property: 'id'`). Users without a value break if it is
required for them: the realm admin, service accounts, and users created before the migration.

- **Login blocked:** while users may edit the attribute, Keycloak sends them to "update profile",
  and a password grant fails with "Account is not fully set up".
- **User sync fails:** otherwise Keycloak rejects admin-API creates and updates of these users with
  `error-user-attribute-required`.

Leave the identifier optional unless every user gets a value before the rule applies.
`required: false` repairs a realm where an older release made it required.

## `role`

Role behavior is now configured per entity:

```yaml
keycloak_bridge:
  callsign: '%env(KEYCLOAK_CALLSIGN)%'
  security:
    allowed_issuers: ['%env(KEYCLOAK_TOKEN_ISSUER)%']
    allowed_audiences: ['%env(KEYCLOAK_API_AUDIENCE)%']
  user_entities:
    App\Entity\User:
      realm: '%env(KEYCLOAK_USERS_REALM)%'
      role:
        allow_creation: true
        prefix: 'payment.'
        suffix: '.svc'
```

Role options:

| Option | Required | Default | Purpose |
| --- | --- | --- | --- |
| `allow_creation` | no | `false` | Allow the default mapper to emit placeholder `RoleDto` objects for roles missing in Keycloak |
| `prefix` | no | `''` | Prefix applied before local role names are projected |
| `suffix` | no | `''` | Suffix applied after local role names are projected |

Behavior:

- local role names are projected through `prefix` and `suffix`, and then the bundle prepends `callsign.`
- if a projected role already exists in Keycloak, the mapper reuses the existing `RoleDto`
- if a projected role is missing and `allow_creation=true`, the default mapper returns a placeholder `RoleDto`, and `keycloak-php-client` creates the role during synchronization
- if a projected role is missing and `allow_creation=false`, the default mapper throws explicitly instead of silently dropping the role

Example:

```yaml
keycloak_bridge:
  callsign: '%env(KEYCLOAK_CALLSIGN)%'
  security:
    allowed_issuers: ['%env(KEYCLOAK_TOKEN_ISSUER)%']
    allowed_audiences: ['%env(KEYCLOAK_API_AUDIENCE)%']
  user_entities:
    App\Entity\User:
      realm: '%env(KEYCLOAK_USERS_REALM)%'
      role:
        prefix: 'payment.'
        suffix: '.svc'
```

With that config:

- `ROLE_USER` becomes `billing.payment.ROLE_USER.svc`
- `ROLE_KYC_MANAGER` becomes `billing.payment.ROLE_KYC_MANAGER.svc`

## Custom Mapper

The default mapper is intentionally conservative. If your application needs different login or projection rules,
switch the entity to a custom mapper.

If the default login, attribute projection, or role projection rules do not fit your app, switch one entity to a custom mapper.

```yaml
keycloak_bridge:
  callsign: '%env(KEYCLOAK_CALLSIGN)%'
  security:
    allowed_issuers: ['%env(KEYCLOAK_TOKEN_ISSUER)%']
    allowed_audiences: ['%env(KEYCLOAK_API_AUDIENCE)%']
  user_entities:
    App\Entity\User:
      realm: '%env(KEYCLOAK_USERS_REALM)%'
      mapper: App\Keycloak\UserMapper
```

Your mapper must implement:

- `Apacheborys\KeycloakPhpClient\Mapper\LocalKeycloakUserBridgeMapperInterface`

The bundle resolves the configured mapper automatically and wraps it internally so attribute values, fallback lookup value, and final role names still receive the configured `callsign.` prefix.

If the mapper needs constructor arguments, define it as a normal Symfony service. Custom mappers should return raw local values and raw final role names without the `callsign.` prefix; the bundle applies that prefix centrally.

## Resolution Flow

```mermaid
flowchart TD
    A[user_entities entry] --> B[UserEntityConfigFactory]
    B --> C[UserEntityConfig]
    C --> D{attributes_map contains property: id?}
    D -- no --> E[Inject default identifier mapping]
    D -- yes --> F[Reuse configured getId mapping]
    E --> G[Derive jwt_claim_name if missing]
    F --> G
    G --> H[LocalEntityMapper and KeycloakJwtAuthenticator]
```

## When to Keep It Minimal

Stay with the minimal config if:

- `getId()` already returns the local-to-Keycloak reference you want
- the default mapper can use `getUsername()`, `getEmail()`, and roles as-is
- you do not need extra JWT claims beyond the identifier

Move to `attributes_map` or a custom mapper only when your application actually needs it.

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
`verifyJwt($jwt, $allowedIssuers, $allowedAudiences)`. The authenticator uses this contract.
`KeycloakJwtVerificationServiceInterface` resolves to the separate technical verifier and does not apply the
application's issuer/audience allowlists.
