<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\Password;

use Apacheborys\KeycloakPhpClient\ValueObject\HashAlgorithm;
use Apacheborys\SymfonyKeycloakBridgeBundle\Password\PasswordHashExporter;
use Apacheborys\SymfonyKeycloakBridgeBundle\Password\UnsupportedPasswordHasher;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Password\HashedUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;
use Symfony\Component\PasswordHasher\Hasher\Pbkdf2PasswordHasher;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;

/**
 * Map shapes as SecurityExtension::createHasher() writes them (Symfony 7.4 and 8.2 alike).
 */
final class PasswordHashExporterTest extends TestCase
{
    private const string BCRYPT = '$2y$04$MBoTsna5DQOpC6EFVO70ueTbGaV3x.UG/KHZRBCk7.V4e21YyW4MO';

    public function testPhpHashIsExportedWithTheSymfonyPrehash(): void
    {
        $exporter = $this->exporter([HashedUser::class => ['algorithm' => 'auto']]);
        $dto = $exporter->export(new HashedUser(self::BCRYPT));

        self::assertSame(HashAlgorithm::PHP_BCRYPT, $dto->getHashAlgorithm());
        self::assertSame(['prehash' => 'symfony-sha512'], $dto->getHashParameters());
    }

    public function testFirstMatchingClassWinsAsInSymfony(): void
    {
        $exporter = $this->exporter([
            PasswordAuthenticatedUserInterface::class => [
                'algorithm' => 'sha1',
                'iterations' => 1,
                'encode_as_base64' => false,
            ],
            HashedUser::class => ['algorithm' => 'sha512'],
        ]);

        $dto = $exporter->export(new HashedUser(sha1('secret')));

        self::assertSame(
            ['hashAlgorithm' => 'sha1', 'iterations' => 1, 'encoding' => 'hex'],
            $dto->getHashParameters(),
        );
    }

    public function testCompiledPbkdf2ArgumentsAreUsed(): void
    {
        $hash = base64_encode(random_bytes(32));
        $dto = $this->exporter([HashedUser::class => [
            'class' => Pbkdf2PasswordHasher::class,
            'arguments' => ['SHA256', true, '5000', 32],
        ]])->export(new HashedUser($hash, 'salt'));

        self::assertSame(HashAlgorithm::SYMFONY_PBKDF2, $dto->getHashAlgorithm());
        self::assertSame('salt', $dto->getHashSalt());
        self::assertSame(
            ['hashAlgorithm' => 'sha256', 'iterations' => 5000, 'keyLength' => 32, 'encoding' => 'base64'],
            $dto->getHashParameters(),
        );
    }

    /**
     * @return iterable<string, array{array<string, array<string, mixed>>, PasswordAuthenticatedUserInterface, string}>
     */
    public static function unsupported(): iterable
    {
        $auto = [HashedUser::class => ['algorithm' => 'auto']];
        $sha512 = [HashedUser::class => ['algorithm' => 'sha512']];
        $bytes64 = base64_encode(random_bytes(64));

        yield 'no hashers (SecurityBundle missing)' => [[], new HashedUser('x'), 'no password hashers are configured'];
        yield 'class not configured' => [
            ['stdClass' => ['algorithm' => 'auto']],
            new HashedUser('x'),
            'no password hasher is configured for this class',
        ];
        yield 'named hasher missing' => [$auto, new HashedUser('x', null, 'gone'), 'not configured'];
        yield 'no hash' => [$auto, new HashedUser(null), 'no password hash'];
        yield 'malformed PHP hash' => [$auto, new HashedUser('$2x$04$' . substr(self::BCRYPT, 7)), 'malformed'];
        yield 'custom service' => [
            [HashedUser::class => [PasswordHashExporter::CUSTOM => 'app.hasher']],
            new HashedUser('abc'),
            'no PHP, PBKDF2',
        ];
        $plaintext = [HashedUser::class => ['algorithm' => 'plaintext']];
        yield 'plaintext' => [$plaintext, new HashedUser('abc'), 'no PHP, PBKDF2'];
        yield 'digest of another length' => [$sha512, new HashedUser(base64_encode(random_bytes(20))), 'no PHP'];
        yield 'digest the provider cannot verify' => [
            [HashedUser::class => ['algorithm' => 'whirlpool']],
            new HashedUser($bytes64),
            'no PHP, PBKDF2',
        ];
        yield 'ambiguous: auto with a 64-byte PBKDF2 key and SHA-512' => [
            [HashedUser::class => ['algorithm' => 'auto', 'hash_algorithm' => 'sha512', 'key_length' => 64]],
            new HashedUser($bytes64),
            'more than one',
        ];
        yield 'salt with braces' => [$sha512, new HashedUser($bytes64, 'a{b}'), 'braces'];
        yield 'a native migrate_from source adds no fallbacks of its own' => [
            [
                HashedUser::class => ['algorithm' => 'auto', 'migrate_from' => ['old']],
                'old' => ['class' => NativePasswordHasher::class, 'arguments' => []],
            ],
            new HashedUser($bytes64),
            'no PHP, PBKDF2',
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $hashers
     */
    #[DataProvider('unsupported')]
    public function testUnsupported(array $hashers, PasswordAuthenticatedUserInterface $user, string $reason): void
    {
        $this->expectException(UnsupportedPasswordHasher::class);
        $this->expectExceptionMessageIsOrContains($reason);

        $this->exporter($hashers)->export($user);
    }

    /**
     * @param array<string, array<string, mixed>> $hashers
     */
    private function exporter(array $hashers): PasswordHashExporter
    {
        return new PasswordHashExporter($hashers);
    }
}
