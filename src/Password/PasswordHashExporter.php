<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Password;

use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use InvalidArgumentException;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherAwareInterface;
use Symfony\Component\PasswordHasher\Hasher\Pbkdf2PasswordHasher;
use Symfony\Component\PasswordHasher\Hasher\SodiumPasswordHasher;
use Symfony\Component\Security\Core\User\LegacyPasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;

/**
 * Turns a Symfony user's stored password hash into a PasswordDto for keycloak-legacy-hash (keycloak-cluster
 * ADR 0011, TDD-003 §4.7). It reads the hasher map Symfony itself resolved from security.yaml (argument 0 of
 * security.password_hasher_factory, copied by PasswordHasherMapPass) and follows Symfony's own lookup:
 *
 * 1. A PHP hash (`$argon2i$`, `$argon2id$`, `$2y$` and the like) is exported as it is: native, sodium, auto, bcrypt
 *    and argon2 hashers, and the targets of migrate_from.
 * 2. Otherwise, the candidates are the PBKDF2 and message-digest hashers that Symfony would try for this user: the
 *    hasher itself, its migrate_from sources, and the PBKDF2 and SHA-512 fallbacks that Symfony adds to native,
 *    sodium and auto hashers. Only those whose output length and encoding fit the hash remain. Exactly one must
 *    remain; it is exported with its options and the user's salt.
 * 3. Anything else throws UnsupportedPasswordHasher: no hash, plaintext, a custom hasher service, or a hash that no
 *    candidate, or more than one, explains.
 */
final readonly class PasswordHashExporter
{
    public const string CUSTOM = 'custom';

    private const array DIGESTS = ['md5', 'sha1', 'sha256', 'sha384', 'sha512'];
    private const array PBKDF2_DIGESTS = ['sha1', 'sha256', 'sha384', 'sha512'];
    private const array PHP_HASHERS = ['native', 'sodium', 'bcrypt', 'argon2i', 'argon2id'];

    /**
     * @param array<string, array<string, mixed>> $hashers Symfony's hasher map, keyed by user class or hasher name; a
     *                                                     custom hasher service is `['custom' => service id]`
     */
    public function __construct(private array $hashers = []) {}

    public function export(PasswordAuthenticatedUserInterface $user): PasswordDto
    {
        $key = $this->hasherKey($user);
        $hash = $user->getPassword();
        if ($hash === null || $hash === '') {
            throw UnsupportedPasswordHasher::because($key, 'the user has no password hash');
        }

        if (str_starts_with($hash, '$argon2') || str_starts_with($hash, '$2')) {
            try {
                return PasswordDto::fromPhpHash($hash, symfonyPrehash: true);
            } catch (InvalidArgumentException) {
                throw UnsupportedPasswordHasher::because($key, 'the hash looks like a PHP hash but is malformed');
            }
        }

        $candidates = array_values(array_unique(
            array_filter(
                $this->candidates($this->hashers[$key], extra: false, depth: 0),
                fn(array $candidate): bool => $this->fits($candidate, $hash),
            ),
            SORT_REGULAR,
        ));
        if ($candidates === []) {
            throw UnsupportedPasswordHasher::because(
                $key,
                'no PHP, PBKDF2 or message-digest hasher configured for this user produces such a hash',
            );
        }
        if (count($candidates) > 1) {
            throw UnsupportedPasswordHasher::because(
                $key,
                'more than one configured hasher could have produced this hash',
            );
        }

        $salt = $user instanceof LegacyPasswordAuthenticatedUserInterface ? $user->getSalt() : null;
        [$kind, $algorithm, $base64, $iterations, $keyLength] = $candidates[0];

        try {
            return $kind === 'pbkdf2'
                ? PasswordDto::symfonyPbkdf2($hash, $salt, $algorithm, $iterations, $keyLength, $base64)
                : PasswordDto::symfonyMessageDigest($hash, $salt, $algorithm, $iterations, $base64);
        } catch (InvalidArgumentException $exception) {
            throw UnsupportedPasswordHasher::because($key, $exception->getMessage());
        }
    }

    private function hasherKey(PasswordAuthenticatedUserInterface $user): string
    {
        if ($user instanceof PasswordHasherAwareInterface && null !== $name = $user->getPasswordHasherName()) {
            if (!array_key_exists($name, $this->hashers)) {
                throw UnsupportedPasswordHasher::because($name, 'it is not configured in security.password_hashers');
            }

            return $name;
        }

        foreach (array_keys($this->hashers) as $class) {
            if ($user instanceof $class) {
                return $class;
            }
        }

        throw UnsupportedPasswordHasher::forUserClass(
            $user::class,
            $this->hashers === []
                ? 'no password hashers are configured (is SecurityBundle enabled?)'
                : 'no password hasher is configured for this class',
        );
    }

    /**
     * The PBKDF2 and message-digest hashers Symfony's PasswordHasherFactory builds for one map entry, mirroring
     * createHasher(), getHasherConfigFromAlgorithm() and getMigratingPasswordConfig(). `$extra` is Symfony's
     * `$isExtra`: hashers inside a chain get no fallbacks of their own. Symfony follows a migrate_from source's own
     * migrate_from without a limit (and loops on a cycle); this follows three levels. A custom hasher service and
     * `plaintext` yield nothing: they have no algorithm that fits() accepts.
     *
     * @param array<string, mixed> $config
     * @return list<array{0: string, 1: string, 2: bool, 3: int, 4: int}>
     */
    private function candidates(array $config, bool $extra, int $depth): array
    {
        if ($depth > 3) {
            return [];
        }

        $migrateFrom = $config['migrate_from'] ?? [];
        if (is_array($migrateFrom) && $migrateFrom !== []) {
            unset($config['migrate_from']);
            $chain = $this->candidates($config, extra: true, depth: $depth);
            foreach ($migrateFrom as $name) {
                $name = self::text($name);
                $source = $this->hashers[$name] ?? ['algorithm' => $name];
                $chain = [...$chain, ...$this->candidates($source, extra: true, depth: $depth + 1)];
            }

            return $chain;
        }

        if (isset($config['class'])) {
            /** @var list<mixed> $arguments */
            $arguments = $config['arguments'] ?? [];

            return match ($config['class']) {
                Pbkdf2PasswordHasher::class => [self::pbkdf2(
                    $arguments[0] ?? 'sha512',
                    $arguments[1] ?? true,
                    $arguments[2] ?? 1000,
                    $arguments[3] ?? 40,
                )],
                NativePasswordHasher::class, SodiumPasswordHasher::class => $extra ? [] : [
                    self::pbkdf2('sha512', true, 1000, 40),
                    self::digest('sha512', true, 5000),
                ],
                default => [],
            };
        }

        $algorithm = self::text($config['algorithm'] ?? '');

        $pbkdf2 = self::pbkdf2(
            $config['hash_algorithm'] ?? 'sha512',
            $config['encode_as_base64'] ?? true,
            $config['iterations'] ?? 1000,
            $config['key_length'] ?? 40,
        );
        $digestOf = static fn(mixed $name): array => self::digest(
            $name,
            $config['encode_as_base64'] ?? true,
            $config['iterations'] ?? 5000,
        );

        return match (true) {
            $algorithm === 'auto' => ($config['hash_algorithm'] ?? '') !== ''
                ? [$pbkdf2, $digestOf($config['hash_algorithm'])]
                : [$pbkdf2],
            $algorithm === 'pbkdf2' => [$pbkdf2],
            in_array($algorithm, self::PHP_HASHERS, true) => $extra
                ? []
                : [$pbkdf2, $digestOf($config['hash_algorithm'] ?? 'sha512')],
            default => [$digestOf($algorithm)],
        };
    }

    /**
     * @param array{0: string, 1: string, 2: bool, 3: int, 4: int} $candidate
     */
    private function fits(array $candidate, string $hash): bool
    {
        [$kind, $algorithm, $base64, , $keyLength] = $candidate;
        $supported = $kind === 'pbkdf2' ? self::PBKDF2_DIGESTS : self::DIGESTS;
        if (!in_array($algorithm, $supported, true)) {
            return false;
        }

        $raw = $base64
            ? base64_decode($hash, true)
            : (preg_match('/^(?:[0-9a-f]{2})+$/Di', $hash) === 1 ? hex2bin($hash) : false);
        if ($raw === false) {
            return false;
        }

        return strlen($raw) === ($kind === 'pbkdf2' ? $keyLength : strlen(hash($algorithm, '', true)));
    }

    /**
     * @return array{0: string, 1: string, 2: bool, 3: int, 4: int}
     */
    private static function pbkdf2(mixed $algorithm, mixed $base64, mixed $iterations, mixed $keyLength): array
    {
        return [
            'pbkdf2',
            strtolower(self::text($algorithm)),
            (bool) $base64,
            self::number($iterations),
            self::number($keyLength),
        ];
    }

    /**
     * @return array{0: string, 1: string, 2: bool, 3: int, 4: int} a digest has no key length: 0
     */
    private static function digest(mixed $algorithm, mixed $base64, mixed $iterations): array
    {
        return ['digest', strtolower(self::text($algorithm)), (bool) $base64, self::number($iterations), 0];
    }

    /** Symfony's config tree keeps scalar options as given: `iterations: '5000'` is a string. */
    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function number(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
