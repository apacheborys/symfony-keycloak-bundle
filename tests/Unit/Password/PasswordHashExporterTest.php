<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\Password;

use Apacheborys\KeycloakPhpClient\ValueObject\HashAlgorithm;
use Apacheborys\SymfonyKeycloakBridgeBundle\Password\PasswordHashExporter;
use Apacheborys\SymfonyKeycloakBridgeBundle\Password\UnsupportedPasswordHasher;
use Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Stub\Password\HashedUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PasswordHasher\Hasher\MessageDigestPasswordHasher;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;
use Symfony\Component\PasswordHasher\Hasher\Pbkdf2PasswordHasher;
use Symfony\Component\PasswordHasher\Hasher\SodiumPasswordHasher;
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
     * Options left out mean Symfony's own defaults: each hash below comes from a hasher Symfony builds with them, so
     * a default that drifted from Symfony's would export parameters that do not verify the hash.
     *
     * @return iterable<string, array{array<string, mixed>, string, array<string, int|string>}>
     */
    public static function symfonyDefaults(): iterable
    {
        $pbkdf2 = new Pbkdf2PasswordHasher()->hash('secret', 'salt');
        $digest = new MessageDigestPasswordHasher()->hash('secret', 'salt');
        $pbkdf2Defaults = [
            'hashAlgorithm' => 'sha512',
            'iterations' => 1000,
            'keyLength' => 40,
            'encoding' => 'base64',
        ];
        $digestDefaults = ['hashAlgorithm' => 'sha512', 'iterations' => 5000, 'encoding' => 'base64'];

        yield 'pbkdf2 by algorithm' => [['algorithm' => 'pbkdf2'], $pbkdf2, $pbkdf2Defaults];
        yield 'pbkdf2 by class, no arguments' => [
            ['class' => Pbkdf2PasswordHasher::class, 'arguments' => []],
            $pbkdf2,
            $pbkdf2Defaults,
        ];
        yield 'sha512 by algorithm' => [['algorithm' => 'sha512'], $digest, $digestDefaults];
        foreach (['native', 'sodium', 'bcrypt', 'argon2i', 'argon2id'] as $php) {
            yield $php . ': PBKDF2 fallback' => [['algorithm' => $php], $pbkdf2, $pbkdf2Defaults];
            yield $php . ': SHA-512 fallback' => [['algorithm' => $php], $digest, $digestDefaults];
        }
        foreach ([NativePasswordHasher::class, SodiumPasswordHasher::class] as $class) {
            $short = basename(str_replace('\\', '/', $class));
            yield $short . ': PBKDF2 fallback' => [['class' => $class, 'arguments' => []], $pbkdf2, $pbkdf2Defaults];
            yield $short . ': SHA-512 fallback' => [['class' => $class, 'arguments' => []], $digest, $digestDefaults];
        }
        yield 'auto: PBKDF2 fallback' => [['algorithm' => 'auto'], $pbkdf2, $pbkdf2Defaults];
        yield 'migrate_from an algorithm name' => [
            ['algorithm' => 'auto', 'migrate_from' => ['sha256']],
            new MessageDigestPasswordHasher('sha256')->hash('secret', 'salt'),
            ['hashAlgorithm' => 'sha256', 'iterations' => 5000, 'encoding' => 'base64'],
        ];
    }

    /**
     * @param array<string, mixed>      $config
     * @param array<string, int|string> $parameters
     */
    #[DataProvider('symfonyDefaults')]
    public function testLeftOutOptionsAreSymfonysDefaults(array $config, string $hash, array $parameters): void
    {
        $dto = $this->exporter([HashedUser::class => $config])->export(new HashedUser($hash, 'salt'));

        self::assertSame($parameters, $dto->getHashParameters());
        self::assertSame('salt', $dto->getHashSalt());
    }

    public function testOptionsAreNormalisedAsSymfonyReadsThem(): void
    {
        $digest = $this->exporter([HashedUser::class => ['algorithm' => 'SHA256', 'iterations' => '3']])
            ->export(new HashedUser(new MessageDigestPasswordHasher('sha256', true, 3)->hash('secret', 's'), 's'));
        self::assertSame(self::digestParameters('sha256', 3), $digest->getHashParameters());

        $pbkdf2 = $this->exporter([HashedUser::class => [
            'class' => Pbkdf2PasswordHasher::class,
            'arguments' => ['sha256', 1, 3, 32],
        ]])->export(new HashedUser(new Pbkdf2PasswordHasher('sha256', true, 3, 32)->hash('secret', 'salt'), 'salt'));
        self::assertSame('base64', $pbkdf2->getHashParameters()['encoding'] ?? null);
    }

    public function testHexHashesAreReadOnlyWhenTheyAreWholeBytes(): void
    {
        $hex = ['algorithm' => 'sha1', 'iterations' => 1, 'encode_as_base64' => false];

        self::assertSame(
            'hex',
            $this->exporter([HashedUser::class => $hex])->export(new HashedUser(strtoupper(sha1('x'))))
                ->getHashParameters()['encoding'] ?? null,
        );
        foreach ([substr(sha1('x'), 1), str_repeat('zz', 20), sha1('x') . "\n"] as $notHex) {
            try {
                $this->exporter([HashedUser::class => $hex])->export(new HashedUser($notHex));
                self::fail('accepted ' . json_encode($notHex));
            } catch (UnsupportedPasswordHasher) {
            }
        }
    }

    /**
     * A chain of migrate_from sources: each level is followed, up to three levels below the user's hasher.
     *
     * @return iterable<string, array{int, bool}>
     */
    public static function migrationDepths(): iterable
    {
        yield 'source of a source' => [2, true];
        yield 'three levels down' => [3, true];
        yield 'four levels down' => [4, false];
    }

    #[DataProvider('migrationDepths')]
    public function testFollowsNestedMigrationSourcesThreeLevelsDeep(int $depth, bool $exported): void
    {
        $hashers = [HashedUser::class => ['algorithm' => 'auto', 'migrate_from' => ['level1']]];
        for ($level = 1; $level < $depth; $level++) {
            $hashers['level' . $level] = ['algorithm' => 'auto', 'migrate_from' => ['level' . ($level + 1)]];
        }
        $hashers['level' . $depth] = ['algorithm' => 'sha256', 'iterations' => 7];
        $hash = new MessageDigestPasswordHasher('sha256', true, 7)->hash('secret');

        if (!$exported) {
            $this->expectException(UnsupportedPasswordHasher::class);
        }

        $dto = $this->exporter($hashers)->export(new HashedUser($hash));

        self::assertSame(self::digestParameters('sha256', 7), $dto->getHashParameters());
    }

    public function testAMigrationCycleEnds(): void
    {
        $this->expectException(UnsupportedPasswordHasher::class);

        $this->exporter([
            HashedUser::class => ['algorithm' => 'auto', 'migrate_from' => ['a']],
            'a' => ['algorithm' => 'auto', 'migrate_from' => ['b']],
            'b' => ['algorithm' => 'auto', 'migrate_from' => ['a']],
        ])->export(new HashedUser(base64_encode(random_bytes(64))));
    }

    public function testEveryMigrationSourceIsACandidate(): void
    {
        $hash = new MessageDigestPasswordHasher('sha256', true, 2)->hash('secret');

        $dto = $this->exporter([
            HashedUser::class => ['algorithm' => 'auto', 'migrate_from' => ['one', 'two', 'three']],
            'one' => ['algorithm' => 'sha1', 'iterations' => 1],
            'two' => ['algorithm' => 'sha256', 'iterations' => 2],
            'three' => ['algorithm' => 'sha384', 'iterations' => 3],
        ])->export(new HashedUser($hash));

        self::assertSame(self::digestParameters('sha256', 2), $dto->getHashParameters());
    }

    /**
     * The same hasher reached twice (the user's own and a migrate_from source) is one candidate, not an ambiguity.
     */
    public function testTheSameCandidateTwiceIsNotAmbiguous(): void
    {
        $hash = new Pbkdf2PasswordHasher()->hash('secret');

        $dto = $this->exporter([
            HashedUser::class => ['algorithm' => 'auto', 'migrate_from' => ['pbkdf2']],
        ])->export(new HashedUser($hash));

        self::assertSame(1000, $dto->getHashIterations());
    }

    /**
     * In a migrate_from chain Symfony builds the user's own hasher as an extra one: a native hasher there has no
     * PBKDF2 or SHA-512 fallback.
     */
    public function testTheMigratingHasherItselfHasNoFallbacks(): void
    {
        $this->expectException(UnsupportedPasswordHasher::class);

        $this->exporter([HashedUser::class => ['algorithm' => 'native', 'migrate_from' => ['sha256']]])
            ->export(new HashedUser(new Pbkdf2PasswordHasher()->hash('secret')));
    }

    public function testPbkdf2CannotUseMd5WhileADigestCan(): void
    {
        $md5 = new MessageDigestPasswordHasher('md5', true, 1)->hash('secret');
        self::assertSame(
            'md5',
            $this->exporter([HashedUser::class => ['algorithm' => 'md5', 'iterations' => 1]])
                ->export(new HashedUser($md5))
                ->getHashParameters()['hashAlgorithm'] ?? null,
        );

        $this->expectException(UnsupportedPasswordHasher::class);
        $this->expectExceptionMessageIsOrContains('no PHP, PBKDF2');
        $this->exporter([HashedUser::class => ['algorithm' => 'pbkdf2', 'hash_algorithm' => 'md5', 'key_length' => 16]])
            ->export(new HashedUser(base64_encode(random_bytes(16))));
    }

    public function testAMigrationSourceKeepsItsOwnOptions(): void
    {
        $hash = new Pbkdf2PasswordHasher('sha256', false, 3, 16)->hash('secret', 'salt');

        $dto = $this->exporter([
            HashedUser::class => ['algorithm' => 'auto', 'migrate_from' => ['old']],
            'old' => [
                'algorithm' => 'pbkdf2',
                'hash_algorithm' => 'sha256',
                'encode_as_base64' => false,
                'iterations' => 3,
                'key_length' => 16,
            ],
        ])->export(new HashedUser($hash, 'salt'));

        self::assertSame(
            ['hashAlgorithm' => 'sha256', 'iterations' => 3, 'keyLength' => 16, 'encoding' => 'hex'],
            $dto->getHashParameters(),
        );
    }

    public function testAHashThatIsNotBase64DoesNotFitABase64Hasher(): void
    {
        $this->expectException(UnsupportedPasswordHasher::class);
        $this->expectExceptionMessageIsOrContains('no PHP, PBKDF2');

        $this->exporter([HashedUser::class => ['algorithm' => 'sha512']])->export(new HashedUser('not base64!'));
    }

    public function testNonNumericIterationsAreRejected(): void
    {
        $this->expectException(UnsupportedPasswordHasher::class);
        $this->expectExceptionMessageIsOrContains('Iterations must be at least 1.');

        $this->exporter([HashedUser::class => ['algorithm' => 'sha512', 'iterations' => 'many']])
            ->export(new HashedUser(new MessageDigestPasswordHasher()->hash('secret')));
    }

    /**
     * @return array{hashAlgorithm: string, iterations: int, encoding: string}
     */
    private static function digestParameters(string $algorithm, int $iterations): array
    {
        return ['hashAlgorithm' => $algorithm, 'iterations' => $iterations, 'encoding' => 'base64'];
    }

    /**
     * @param array<string, array<string, mixed>> $hashers
     */
    private function exporter(array $hashers): PasswordHashExporter
    {
        return new PasswordHashExporter($hashers);
    }
}
