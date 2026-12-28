<?php

declare(strict_types=1);

namespace Panoptid\Argus\Tests;

use Panoptid\Argus\Crypto\EntityHasher;
use Panoptid\Argus\Exception\InvalidConfigException;
use Panoptid\Argus\Tests\Support\TestCase;

final class EntityHasherTest extends TestCase
{
    private const SECRET = 'argus-php-golden-test-secret';

    /**
     * Golden vectors, verified independently with OpenSSL:
     *
     *     printf '%s' 'phone:+6281200000123' | openssl dgst -sha256 -hmac 'argus-php-golden-test-secret'
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function goldenVectors(): array
    {
        return [
            'phone ID' => ['v1', 'phone', '+6281200000123', 'v1:923fb98cfaf77595120b6d2b1fe09e6f1c58c322e5036ff330a9b3cb00fdd895'],
            'phone RU' => ['v1', 'phone', '+79000000123', 'v1:85d10cb7d836c7b91f600b33d29312f85423805c8a62fc6ea4548a94ba78a603'],
            'phone KZ' => ['v1', 'phone', '+77000000123', 'v1:19384b307ec4ca36fbd7b73c7baf88ddd874ac4522bc3e8f07693b8b61694f6e'],
            'phone US, key v2' => ['v2', 'phone', '+12025550123', 'v2:6e21befaae1d54878c9f0d410ec6de31bbadc646f17710148b5a2d4bc51147c8'],
            'account' => ['v1', 'account', 'user@example.com', 'v1:24363bf60b9ba37e0bcb2951948937c5c5baf68e9f2a58ab066033c1b377c7b5'],
            'account numeric' => ['v1', 'account', '42', 'v1:bafb0665de60849fe1c9ecb674eee4eadabb06699e15dca9c6b0d44298ce2534'],
            'device' => ['v1', 'device', '3F2504E0-4F89-11D3-9A0C-0305E82C3301', 'v1:abbdffc03dc5b79c796e787ce1c5732ccb59ac0d40ea60e1ab9b0b03fc695a08'],
        ];
    }

    /**
     * The vectors the Go and .NET SDKs test and document: every SDK must produce the same
     * hashes, or Argus would see two different people.
     */
    public function testCrossSdkGoldenVectors(): void
    {
        $hasher = new EntityHasher('argus-example-hmac-secret-change-me', 'v1');

        self::assertSame('v1:06bf8ce17689765d9dde5877a7900c0b3206b4eec711bcad1ed93447e68e0ac5', $hasher->hashPhone('+12025550100'));
        self::assertSame('v1:cd271772dee1fafb508a3abb967eae72dd6d4171d15cb573327a8a9849e5280a', $hasher->hashAccount('user_42@example.com'));
        self::assertSame('v1:7dec0f52d9b95fb4ad69a735d617dea3776e6d5cb8b82d688014668d2cc80649', $hasher->hashDevice('dev-9f8e7d6c'));

        // Trimming removes space, tab, line feed, carriage return, NUL and vertical tab, as in Go and .NET.
        self::assertSame(
            'v1:cd271772dee1fafb508a3abb967eae72dd6d4171d15cb573327a8a9849e5280a',
            $hasher->hashAccount(" \t\r\n\x00\x0bUser_42@Example.COM\n ")
        );
        self::assertSame(
            'v1:7dec0f52d9b95fb4ad69a735d617dea3776e6d5cb8b82d688014668d2cc80649',
            $hasher->hashDevice("\x00 dev-9f8e7d6c\x0b\t")
        );
    }

    /**
     * @dataProvider goldenVectors
     */
    public function testGoldenVectors(string $version, string $kind, string $canonical, string $expected): void
    {
        $hasher = new EntityHasher(self::SECRET, $version);

        self::assertSame($expected, $hasher->hash($kind, $canonical));
        self::assertTrue(EntityHasher::isValidHash($expected));
    }

    public function testConvenienceMethodsCanonicalizeBeforeHashing(): void
    {
        $hasher = new EntityHasher(self::SECRET);

        self::assertSame($hasher->hash('phone', '+6281200000123'), $hasher->hashPhone('+6281200000123'));
        // Accounts are trimmed and ASCII-lowercased.
        self::assertSame($hasher->hash('account', 'user@example.com'), $hasher->hashAccount("  User@Example.COM \n"));
        // Devices are trimmed, case is preserved.
        self::assertSame(
            $hasher->hash('device', '3F2504E0-4F89-11D3-9A0C-0305E82C3301'),
            $hasher->hashDevice(' 3F2504E0-4F89-11D3-9A0C-0305E82C3301 ')
        );
        self::assertNotSame($hasher->hashDevice('ABC'), $hasher->hashDevice('abc'));
    }

    public function testDomainsAreSeparated(): void
    {
        $hasher = new EntityHasher(self::SECRET);

        self::assertNotSame($hasher->hash('phone', '42'), $hasher->hash('account', '42'));
        self::assertNotSame($hasher->hash('account', '42'), $hasher->hash('device', '42'));
    }

    public function testLowercasingIsAsciiOnlyAndIndependentOfLocale(): void
    {
        self::assertSame('abcxyz019_-@', EntityHasher::asciiLower('ABCXYZ019_-@'));
        // Bytes above 0x7F are never touched: "ÀÉÎ" and "İ" stay as they are.
        self::assertSame("\u{00C0}\u{00C9}\u{00CE}i\u{0130}", EntityHasher::asciiLower("\u{00C0}\u{00C9}\u{00CE}I\u{0130}"));

        $hasher = new EntityHasher(self::SECRET);
        $expected = $hasher->hashAccount('ISTANBUL-ID');
        $original = setlocale(LC_CTYPE, '0');
        try {
            foreach (['tr_TR.UTF-8', 'tr_TR', 'az_AZ.UTF-8', 'C'] as $locale) {
                if (setlocale(LC_CTYPE, $locale) === false) {
                    continue;
                }
                self::assertSame('istanbul-id', EntityHasher::asciiLower('ISTANBUL-ID'), 'locale ' . $locale);
                self::assertSame($expected, $hasher->hashAccount('ISTANBUL-ID'), 'locale ' . $locale);
            }
        } finally {
            setlocale(LC_CTYPE, is_string($original) ? $original : 'C');
        }
    }

    public function testRejectsEmptySecret(): void
    {
        $this->expectException(InvalidConfigException::class);
        new EntityHasher('');
    }

    /**
     * @dataProvider invalidKeyVersions
     */
    public function testRejectsInvalidKeyVersion(string $version): void
    {
        $this->expectException(InvalidConfigException::class);
        new EntityHasher(self::SECRET, $version);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidKeyVersions(): array
    {
        return [
            'empty' => [''],
            'no prefix' => ['1'],
            'zero' => ['v0'],
            'leading zero' => ['v01'],
            'upper case' => ['V1'],
            'trailing newline' => ["v1\n"],
            'letters' => ['v1a'],
        ];
    }

    public function testValidHashFormat(): void
    {
        self::assertTrue(EntityHasher::isValidHash('v12:' . str_repeat('a', 64)));
        self::assertFalse(EntityHasher::isValidHash('v1:' . str_repeat('A', 64)));
        self::assertFalse(EntityHasher::isValidHash('v1:' . str_repeat('a', 63)));
        self::assertFalse(EntityHasher::isValidHash('v1:' . str_repeat('a', 64) . "\n"));
        self::assertFalse(EntityHasher::isValidHash(str_repeat('a', 64)));
    }

    public function testDebugOutputNeverContainsTheSecret(): void
    {
        $hasher = new EntityHasher(self::SECRET, 'v3');

        self::assertSame('v3', $hasher->getKeyVersion());
        self::assertStringNotContainsString(self::SECRET, print_r($hasher->__debugInfo(), true));
        ob_start();
        var_dump($hasher);
        self::assertStringNotContainsString(self::SECRET, (string) ob_get_clean());
    }

    public function testRefusesSerialization(): void
    {
        $hasher = new EntityHasher(self::SECRET, 'v3');

        try {
            serialize($hasher);
            self::fail('Expected LogicException');
        } catch (\LogicException $e) {
            self::assertStringNotContainsString(self::SECRET, $e->getMessage());
        }

        $this->expectException(\LogicException::class);
        unserialize('O:' . strlen(EntityHasher::class) . ':"' . EntityHasher::class . '":0:{}');
    }
}
