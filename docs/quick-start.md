# Quick Start

This is the shortest realistic path from Symfony user entity to working Keycloak integration.

The idea is:

1. configure only the required bundle fields
2. let `KeycloakUserInterface::getId()` define the canonical local user identifier
3. bootstrap that identifier as a Keycloak user-profile attribute once
4. use `KeycloakServiceInterface` for create, update, and delete operations

## Prerequisites

- your user entity implements `Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface`
- `KeycloakUserInterface::getKeycloakId()` returns the persisted Keycloak user id when your app stores it locally; otherwise the client falls back to the mapped local-id Keycloak attribute
- Symfony container already exposes:
  `Psr\Http\Client\ClientInterface`,
  `Psr\Http\Message\RequestFactoryInterface`,
  `Psr\Http\Message\StreamFactoryInterface`
- that PSR-18 client has timeouts. A `Psr18Client` built without arguments has none, and while Keycloak is down a
  request that needs a signing key waits `default_socket_timeout` (60 s by default). Wrap the framework client:

  ```yaml
  # config/packages/framework.yaml
  framework:
      http_client:
          default_options:
              timeout: 5        # connect and idle
              max_duration: 10  # in all, as the Laravel and Yii3 bridges
  # config/services.yaml
  services:
      Psr\Http\Client\ClientInterface:
          class: Symfony\Component\HttpClient\Psr18Client
          arguments: ['@http_client']
  ```

## 0. Install

Requires PHP 8.4 or newer (tested on 8.4, 8.5 and 8.6), Symfony 7.4 or 8, `keycloak-php-client` 0.8 or 0.9 and
`keycloak-bridge-core` 0.1 or 0.2.

None of the packages is on Packagist yet. Add the three VCS repositories to the application's `composer.json`
before installing: Composer does not inherit repository definitions from dependencies. `no-api` makes Composer clone
over HTTPS instead of calling the GitHub API, which fails without a GitHub token.

```bash
composer config repositories.keycloak-php-client '{"type": "vcs", "url": "https://github.com/apacheborys/keycloak-php-client", "no-api": true}'
composer config repositories.keycloak-bridge-core '{"type": "vcs", "url": "https://github.com/apacheborys/keycloak-bridge-core", "no-api": true}'
composer config repositories.symfony-keycloak-bundle '{"type": "vcs", "url": "https://github.com/apacheborys/symfony-keycloak-bundle", "no-api": true}'
composer require apacheborys/symfony-keycloak-bundle symfony/http-client nyholm/psr7
```

All three packages use stable tags; `minimum-stability: stable` is supported. `symfony/http-client` and
`nyholm/psr7` provide the PSR-18 client and the PSR-17 factories (see Prerequisites); skip them if your application
already has both.

Enable the bundle:

```php
// config/bundles.php
return [
    // ...
    Apacheborys\SymfonyKeycloakBridgeBundle\KeycloakBridgeBundle::class => ['all' => true],
];
```

## 1. Minimal Bundle Config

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

What you are not configuring here on purpose:

- no `user_identifier_field`
- no `attributes_map`
- no `mapper`
- no `role` block

The bundle fills the gap automatically:

- `KeycloakUserInterface::getId()` is treated as the canonical local identifier
- that identifier becomes the Keycloak attribute `external-user-id` automatically
- the stored attribute value becomes `callsign.<local-id>`
- the same callsigned identifier is expected in JWT payload automatically as `external_user_id`
- `KeycloakJwtAuthenticator` strips the `callsign.` prefix before exposing the Symfony user identifier
- the default mapper is used automatically

This default does not depend on the PHP property name behind `getId()`.
If your local identifier is backed by `$id`, `$uuid`, or anything else, the default Keycloak attribute name is still `external-user-id`.
If you want the Keycloak attribute name to match your own convention, configure it explicitly in `attributes_map` with `property: 'id'`.
The `callsign` itself should be unique per application that uses the same Keycloak setup.

```mermaid
flowchart TD
    A["Minimal keycloak_bridge config"] --> B["Bundle uses getId() as the local identifier"]
    B --> C["Bridge builds UserEntityConfig"]
    C --> D["LocalEntityMapper projects the identifier into Keycloak attributes"]
    C --> E["KeycloakJwtAuthenticator expects the same claim in JWT"]
```

## 2. Bootstrap the Identifier Attribute in Keycloak

The bridge does not call Keycloak bootstrap operations automatically.
This is deliberate: Keycloak schema and protocol-mapper changes should be explicit.

Run it on deploy, before traffic. It is idempotent:

```bash
bin/console keycloak:bootstrap
```

It bootstraps every configured user entity. To do the same from your own code:

```php
<?php

declare(strict_types=1);

namespace App\Keycloak;

use Apacheborys\KeycloakBridgeCore\Bootstrap\KeycloakBootstrapper;
use App\Entity\User;

final readonly class KeycloakSetup
{
    public function __construct(
        private KeycloakBootstrapper $keycloakBootstrapper,
    ) {
    }

    public function bootstrap(): void
    {
        $this->keycloakBootstrapper->bootstrap(User::class);
    }
}
```

Notes:

- the bridge resolves realm, attribute name, display name, and JWT claim from bundle configuration
- the bridge does not care how the identifier is stored internally as long as `getId()` returns the correct value
- with minimal config, the bootstrapper creates `external-user-id` and exposes it as the JWT claim `external_user_id`
- the actual value written into that Keycloak attribute and JWT claim is `callsign.<local-id>`
- if you customized identifier mapping through `attributes_map` with `property: 'id'`, the bootstrapper uses that configuration too

- extra `attributes_map` entries with `create_if_missing`, `jwt_claim_name`, or `required` are bootstrapped too

## 3. Create, Update, and Delete Users

Once the attribute is bootstrapped, the service API is intentionally small.

```php
<?php

declare(strict_types=1);

namespace App\Keycloak;

use App\Entity\User;
use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceInterface;

final readonly class KeycloakUserLifecycle
{
    public function __construct(
        private KeycloakServiceInterface $keycloak,
    ) {
    }

    public function create(User $user, string $plainPassword): void
    {
        $this->keycloak->createUser(
            localUser: $user,
            passwordDto: new PasswordDto(plainPassword: $plainPassword),
        );
    }

    public function update(User $before, User $after): void
    {
        $this->keycloak->updateUser(
            oldUserVersion: $before,
            newUserVersion: $after,
        );
    }

    public function delete(User $user): void
    {
        $this->keycloak->deleteUser(user: $user);
    }
}
```

The default bridge behavior here is:

- `createUser()` resolves realm from `user_entities`
- `createUser()` sends mapped attributes automatically, including the callsigned `getId()` identifier value
- `updateUser()` computes the diff between old and new local user versions
- `updateUser()` and `deleteUser()` use `getKeycloakId()` first and fall back to the callsigned local-id Keycloak attribute when it is missing

```mermaid
sequenceDiagram
    autonumber
    participant App as Symfony App
    participant Bridge as Bridge Mapper
    participant Bootstrap as KeycloakBootstrapper
    participant Client as keycloak-php-client
    participant KC as Keycloak

    App->>Bootstrap: bootstrap(User::class) or bin/console keycloak:bootstrap
    Bootstrap->>KC: create/update user-profile attribute + JWT mapper

    App->>Client: createUser(user, password)
    Client->>Bridge: map entity -> CreateUserProfileDto
    Bridge->>KC: create user

    App->>Client: updateUser(before, after)
    Client->>Bridge: map diff -> UpdateUserDto
    Bridge->>KC: update user

    App->>Client: deleteUser(user)
    Client->>Bridge: map entity -> DeleteUserDto
    Bridge->>KC: delete user
```

## 4. Optional Next Steps

If you want more than the default happy path:

- [Configuration Guide](configuration.md)
  for `attributes_map`, entity-level `role` options, custom mapper classes, and infrastructure services
- [Security Guide](security.md)
  for JWT authentication inside Symfony Security
