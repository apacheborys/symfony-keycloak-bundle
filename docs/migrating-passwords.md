# Moving users with their passwords

`PasswordHashExporter` turns a Symfony user's stored password hash into a `PasswordDto`, so the user keeps their
password in Keycloak:

```php
use Apacheborys\SymfonyKeycloakBridgeBundle\Password\PasswordHashExporter;
use Apacheborys\SymfonyKeycloakBridgeBundle\Password\UnsupportedPasswordHasher;

public function __construct(
    private KeycloakServiceInterface $keycloak,
    private PasswordHashExporter $passwords,
) {}

try {
    $this->keycloak->createUser($user, $this->passwords->export($user));
} catch (UnsupportedPasswordHasher $e) {
    // No exportable hash: create the user without one and let Keycloak ask for a new password.
}
```

Keycloak needs the [keycloak-legacy-hash](https://github.com/apacheborys/keycloak-legacy-password-hash-provider-extension)
provider on every node. Keycloak checks the first login against the exported hash, then re-hashes the password into
its own algorithm. In the admin console, **Server info → Provider info → password-hashing** shows each provider id
with `self-test: OK`.

## How the hasher is found

The exporter reads the hasher configuration that SecurityBundle resolved from your `security.password_hashers`. It
never parses `security.yaml` itself. It picks the hasher the way Symfony does: the user's named hasher
(`PasswordHasherAwareInterface`) if there is one, otherwise the first configured class the user is an instance of.

| Configured hasher, and the stored hash | Exported as |
|---|---|
| `auto`, `native`, `bcrypt`, `argon2i`, `argon2id`, `sodium` — a PHP hash (`$2y$…`, `$argon2id$…`) | the PHP hash, with Symfony's bcrypt pre-hash |
| `pbkdf2` | PBKDF2 with the configured options and the user's salt |
| a digest name (`sha512`, `sha1`, …) | message digest with the configured options and the user's salt |
| `migrate_from` | the target hasher's PHP hash, or the source hasher whose output fits the stored hash |
| `native`, `sodium` or `auto` with an old PBKDF2 or SHA-512 hash | the fallback Symfony itself accepts for such a hash |

- **The salt.** It comes from `LegacyPasswordAuthenticatedUserInterface::getSalt()`.
- **Several candidates.** When several hashers could apply, only the ones whose output length and encoding fit the
  stored hash remain. If none fits, or more than one does, the exporter throws `UnsupportedPasswordHasher`.
- **What throws `UnsupportedPasswordHasher`:**
  - a plaintext hasher;
  - a custom hasher service;
  - a digest the provider does not verify (anything but md5, sha1, sha256, sha384, sha512);
  - a user without a hash.

  The message names the hasher and the reason, never the hash.
