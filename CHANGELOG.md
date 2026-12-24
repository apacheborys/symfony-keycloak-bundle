# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/); the project follows
[Semantic Versioning](https://semver.org/). On `0.x` a minor release may change behavior or
public API, so `^0.1` does not pull it: upgrading is an explicit step, described below.

Design decisions behind these changes are recorded in
[keycloak-cluster/docs/architecture](https://github.com/apacheborys/keycloak-cluster/blob/main/docs/architecture/README.md)
(ADR 0003–0007).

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

[0.2.0]: https://github.com/apacheborys/symfony-keycloak-bundle/compare/0.1.3...0.2.0
[0.1.3]: https://github.com/apacheborys/symfony-keycloak-bundle/compare/0.1.2...0.1.3
[0.1.2]: https://github.com/apacheborys/symfony-keycloak-bundle/compare/0.1.1...0.1.2
