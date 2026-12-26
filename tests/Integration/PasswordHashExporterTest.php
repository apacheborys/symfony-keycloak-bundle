<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Integration;

use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use Apacheborys\KeycloakPhpClient\ValueObject\HashAlgorithm;
use Apacheborys\SymfonyKeycloakBridgeBundle\Password\PasswordHashExporter;
use Apacheborys\SymfonyKeycloakBridgeBundle\Password\UnsupportedPasswordHasher;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Kernel\PasswordHasherKernel;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Password\HashedUser;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\MessageDigestPasswordHasher;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\Hasher\Pbkdf2PasswordHasher;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/**
 * Each hash is made by Symfony's own hasher for the configured hasher, and the exported PasswordDto must describe a
 * hasher that verifies it: the PHP hash unchanged, or a PBKDF2 or message-digest hasher with the exported options.
 */
final class PasswordHashExporterTest extends KernelTestCase
{
    private const string PASSWORD = 'correct horse battery staple';
    private const string SALT = 'p3pp3r-S4lt';

    #[Override]
    protected static function getKernelClass(): string
    {
        return PasswordHasherKernel::class;
    }

    /**
     * @return iterable<string, array{string|null, HashAlgorithm}>
     */
    public static function exportable(): iterable
    {
        yield 'auto (class default)' => [null, HashAlgorithm::PHP_ARGON2];
        yield 'native' => ['native', HashAlgorithm::PHP_ARGON2];
        yield 'bcrypt' => ['bcrypt', HashAlgorithm::PHP_BCRYPT];
        yield 'argon2id' => ['argon2id', HashAlgorithm::PHP_ARGON2];
        yield 'pbkdf2' => ['pbkdf2', HashAlgorithm::SYMFONY_PBKDF2];
        yield 'pbkdf2 sha256 hex' => ['pbkdf2_sha256_hex', HashAlgorithm::SYMFONY_PBKDF2];
        yield 'sha512' => ['sha512', HashAlgorithm::SYMFONY_MESSAGE_DIGEST];
        yield 'sha1 hex' => ['sha1_hex', HashAlgorithm::SYMFONY_MESSAGE_DIGEST];
        yield 'migrating (new hash)' => ['migrating', HashAlgorithm::PHP_ARGON2];
    }

    #[DataProvider('exportable')]
    public function testExportedCredentialVerifiesTheSymfonyHash(?string $hasherName, HashAlgorithm $expected): void
    {
        $hasher = $this->symfonyHasher(new HashedUser(null, null, $hasherName));
        $hash = $this->hash($hasher, self::SALT);

        $dto = $this->exporter()->export(new HashedUser($hash, self::SALT, $hasherName));

        // native and auto pick argon2id or bcrypt, depending on how PHP was built.
        $accepted = $expected === HashAlgorithm::PHP_ARGON2
            ? [HashAlgorithm::PHP_ARGON2, HashAlgorithm::PHP_BCRYPT]
            : [$expected];
        self::assertContains($dto->getHashAlgorithm(), $accepted);
        self::assertTrue($this->verifies($dto, self::PASSWORD), 'the exported credential verifies the password');
        self::assertFalse($this->verifies($dto, 'wrong'), 'and rejects a wrong one');
    }

    public function testMigrateFromSourceHashIsExportedWithTheSourceOptions(): void
    {
        $legacy = $this->hash($this->symfonyHasher(new HashedUser(null, null, 'legacy_sha256')), self::SALT);

        $dto = $this->exporter()->export(new HashedUser($legacy, self::SALT, 'migrating'));

        self::assertSame(HashAlgorithm::SYMFONY_MESSAGE_DIGEST, $dto->getHashAlgorithm());
        self::assertSame(
            ['hashAlgorithm' => 'sha256', 'iterations' => 10, 'encoding' => 'base64'],
            $dto->getHashParameters(),
        );
        $migrating = $this->symfonyHasher(new HashedUser(null, null, 'migrating'));
        self::assertTrue($this->symfonyVerifies($migrating, $legacy), 'Symfony accepts it too');
        self::assertTrue($this->verifies($dto, self::PASSWORD));
    }

    /**
     * Symfony wraps native hashers in a chain with PBKDF2 and SHA-512 fallbacks; such hashes still log in there.
     */
    public function testNativeHasherFallbacksAreExported(): void
    {
        foreach ([new Pbkdf2PasswordHasher(), new MessageDigestPasswordHasher()] as $fallback) {
            $hash = $fallback->hash(self::PASSWORD, self::SALT);
            $native = $this->symfonyHasher(new HashedUser(null, null, 'native'));
            self::assertTrue($this->symfonyVerifies($native, $hash), 'Symfony accepts it too');

            $dto = $this->exporter()->export(new HashedUser($hash, self::SALT, 'native'));

            self::assertTrue($this->verifies($dto, self::PASSWORD), $fallback::class);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unsupported(): iterable
    {
        yield 'plaintext' => ['plaintext', 'no PHP, PBKDF2 or message-digest hasher'];
        yield 'custom hasher service' => ['custom', 'no PHP, PBKDF2 or message-digest hasher'];
    }

    #[DataProvider('unsupported')]
    public function testUnsupportedHashersNameTheHasherButNotTheHash(string $hasherName, string $reason): void
    {
        $hash = $this->hash($this->symfonyHasher(new HashedUser(null, null, $hasherName)), null);

        try {
            $this->exporter()->export(new HashedUser($hash, null, $hasherName));
            self::fail('expected UnsupportedPasswordHasher');
        } catch (UnsupportedPasswordHasher $exception) {
            self::assertStringContainsString('"' . $hasherName . '"', $exception->getMessage());
            self::assertStringContainsString($reason, $exception->getMessage());
            self::assertStringNotContainsString($hash, $exception->getMessage());
        }
    }

    private function exporter(): PasswordHashExporter
    {
        $exporter = self::getContainer()->get(PasswordHashExporter::class);
        self::assertInstanceOf(PasswordHashExporter::class, $exporter);

        return $exporter;
    }

    private function symfonyHasher(HashedUser $user): PasswordHasherInterface
    {
        $factory = self::getContainer()->get('security.password_hasher_factory');
        self::assertInstanceOf(PasswordHasherFactoryInterface::class, $factory);

        return $factory->getPasswordHasher($user);
    }

    /**
     * Symfony's hashers and its migrating chain take the salt as an extra argument that the interface does not declare.
     */
    private function hash(PasswordHasherInterface $hasher, ?string $salt): string
    {
        // @phpstan-ignore arguments.count (the salt argument the interface does not declare)
        return $hasher->hash(self::PASSWORD, $salt);
    }

    private function symfonyVerifies(PasswordHasherInterface $hasher, string $hash): bool
    {
        // @phpstan-ignore arguments.count (the salt argument the interface does not declare)
        return $hasher->verify($hash, self::PASSWORD, self::SALT);
    }

    /**
     * Verifies a password against the credential the way keycloak-legacy-hash does, with Symfony's own hashers.
     */
    private function verifies(PasswordDto $dto, string $password): bool
    {
        $hash = (string) $dto->getHashedPassword();
        $parameters = $dto->getHashParameters();
        $base64 = ($parameters['encoding'] ?? 'base64') === 'base64';

        return match ($dto->getHashAlgorithm()) {
            HashAlgorithm::PHP_ARGON2, HashAlgorithm::PHP_BCRYPT => password_verify($password, $hash)
                || password_verify(base64_encode(hash('sha512', $password, true)), $hash),
            HashAlgorithm::SYMFONY_MESSAGE_DIGEST => (new MessageDigestPasswordHasher(
                (string) $parameters['hashAlgorithm'],
                $base64,
                (int) $parameters['iterations'],
            ))->verify($hash, $password, $dto->getHashSalt()),
            HashAlgorithm::SYMFONY_PBKDF2 => (new Pbkdf2PasswordHasher(
                (string) $parameters['hashAlgorithm'],
                $base64,
                (int) $parameters['iterations'],
                (int) $parameters['keyLength'],
            ))->verify($hash, $password, $dto->getHashSalt()),
            default => false,
        };
    }
}
