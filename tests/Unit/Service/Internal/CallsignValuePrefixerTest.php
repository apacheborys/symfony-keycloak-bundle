<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle\Tests\Unit\Service\Internal;

use Apacheborys\SymfonyKeycloakBridgeBundle\Service\Internal\CallsignValuePrefixer;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CallsignValuePrefixerTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function spellingsOfOneCallsign(): iterable
    {
        yield 'bare' => ['bridge'];
        yield 'with the separator' => ['bridge.'];
        yield 'with spaces' => ['  bridge  '];
        yield 'with spaces and separators' => [' bridge.. '];
    }

    #[DataProvider('spellingsOfOneCallsign')]
    public function testNormalisesTheCallsign(string $callsign): void
    {
        $prefixer = new CallsignValuePrefixer($callsign);

        self::assertSame('bridge.42', $prefixer->prefix('42'));
        self::assertSame('bridge.42', $prefixer->prefix('bridge.42'), 'never prefixed twice');
        self::assertSame('42', $prefixer->strip('bridge.42'));
        self::assertSame('other.42', $prefixer->strip('other.42'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function blankCallsigns(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces' => ['   '];
        yield 'only separators' => [' .. '];
    }

    #[DataProvider('blankCallsigns')]
    public function testRejectsABlankCallsign(string $callsign): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The "callsign" configuration value cannot be blank.');

        new CallsignValuePrefixer($callsign);
    }
}
