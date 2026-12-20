<?php

declare(strict_types=1);

namespace Panoptid\Argus\Tests;

use Panoptid\Argus\Phone\DialCodeMap;
use Panoptid\Argus\Tests\Support\TestCase;

/**
 * The SDK must resolve a country from a phone prefix exactly like the Argus server.
 *
 * Two golden fixtures pin that down: the generated tables themselves and the case
 * list shared with the server test suite.
 */
final class DialCodeMapTest extends TestCase
{
    public function testTablesMatchTheGoldenFixtureGeneratedFromTheServer(): void
    {
        $fixture = self::jsonFixture('dial_code_tables.json');

        self::assertEquals($fixture['two_digit'], DialCodeMap::TWO_DIGIT);
        self::assertEquals($fixture['three_digit'], DialCodeMap::THREE_DIGIT);
        self::assertEquals($fixture['uk_crown_dependency'], DialCodeMap::UK_CROWN_DEPENDENCY);
        self::assertEquals($fixture['nanp_non_us'], DialCodeMap::NANP_NON_US);

        self::assertCount(54, DialCodeMap::TWO_DIGIT);
        self::assertCount(161, DialCodeMap::THREE_DIGIT);
        self::assertCount(11, DialCodeMap::UK_CROWN_DEPENDENCY);
        self::assertCount(84, DialCodeMap::NANP_NON_US);
    }

    public function testTablesAreWellFormed(): void
    {
        $tables = [
            2 => DialCodeMap::TWO_DIGIT,
            3 => DialCodeMap::THREE_DIGIT,
            6 => DialCodeMap::UK_CROWN_DEPENDENCY,
            4 => DialCodeMap::NANP_NON_US,
        ];
        foreach ($tables as $length => $table) {
            foreach ($table as $prefix => $iso) {
                self::assertMatchesRegularExpression('/\A[1-9][0-9]{' . ($length - 1) . '}\z/', (string) $prefix);
                self::assertMatchesRegularExpression('/\A[A-Z]{2}\z/', $iso);
            }
        }

        // A three-digit code must never be shadowed by a two-digit one.
        foreach (array_keys(DialCodeMap::THREE_DIGIT) as $prefix) {
            self::assertArrayNotHasKey((int) substr((string) $prefix, 0, 2), DialCodeMap::TWO_DIGIT);
        }
        foreach (array_keys(DialCodeMap::NANP_NON_US) as $prefix) {
            self::assertSame('1', substr((string) $prefix, 0, 1));
        }
        foreach (array_keys(DialCodeMap::UK_CROWN_DEPENDENCY) as $prefix) {
            self::assertSame('44', substr((string) $prefix, 0, 2));
        }
    }

    /**
     * @dataProvider sharedCases
     */
    public function testResolvesTheSameCountryAsTheServer(string $prefix, ?string $expected): void
    {
        self::assertSame($expected, DialCodeMap::countryIsoFromPrefix($prefix));
    }

    /**
     * @return iterable<string, array{0: string, 1: string|null}>
     */
    public static function sharedCases(): iterable
    {
        $fixture = self::jsonFixture('phone_country_cases.json');
        foreach ($fixture['cases'] as $index => $case) {
            yield sprintf('#%d %s (%s)', $index, $case['name'], $case['prefix']) => [$case['prefix'], $case['iso']];
        }
    }

    /**
     * @dataProvider fullNumbers
     */
    public function testResolvesFullNumbers(string $e164, ?string $expected): void
    {
        self::assertSame($expected, DialCodeMap::countryIsoFromPrefix($e164));
    }

    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function fullNumbers(): array
    {
        return [
            'Indonesia' => ['+6281200000123', 'ID'],
            'Vietnam' => ['+84912345678', 'VN'],
            'Cambodia' => ['+85512345678', 'KH'],
            'Philippines' => ['+639171234567', 'PH'],
            'Thailand' => ['+66810000123', 'TH'],
            'Malaysia' => ['+60123456789', 'MY'],
            'Brazil' => ['+5511912345678', 'BR'],
            'Mexico' => ['+525512345678', 'MX'],
            'Russia' => ['+79000000123', 'RU'],
            'Kazakhstan' => ['+77000000123', 'KZ'],
            'United States' => ['+12025550123', 'US'],
            'Canada, Toronto' => ['+14165550123', 'CA'],
            'Jamaica' => ['+18765550123', 'JM'],
            'United Kingdom' => ['+447700900123', 'GB'],
            'Jersey' => ['+447797000123', 'JE'],
            'surrounding whitespace' => [' +6281200000123 ', 'ID'],
            'no plus' => ['6281200000123', null],
            'letters' => ['+62abc', null],
            'NANP too short' => ['+120', null],
            'NANP area code starting with 1' => ['+11234567890', null],
            'unassigned' => ['+999123', null],
            'empty' => ['', null],
            'plus only' => ['+', null],
        ];
    }

    /**
     * @dataProvider prefixes
     */
    public function testSafePrefix(string $e164, int $digits, ?string $expected): void
    {
        self::assertSame($expected, DialCodeMap::safePrefix($e164, $digits));
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: string|null}>
     */
    public static function prefixes(): array
    {
        return [
            'default five digits' => ['+6281200000123', 5, '+62812'],
            'two digits' => ['+6281200000123', 2, '+62'],
            'seven digits' => ['+6281200000123', 7, '+6281200'],
            'never eight digits' => ['+6281200000123', 8, '+6281200'],
            'never the whole number' => ['+6281200000123', 100, '+6281200'],
            'below the minimum' => ['+6281200000123', 0, '+62'],
            'negative' => ['+6281200000123', -3, '+62'],
            'leading zero is not E.164' => ['+0812000', 5, null],
            'too short' => ['+6', 5, null],
            'not digits' => ['+62abc12', 5, null],

            // At least four digits stay hidden, whatever the configured length.
            'short number keeps four digits hidden' => ['+6831234', 5, '+683'],
            'short number, seven digits asked' => ['+6831234', 7, '+683'],
            'eight digits, five asked' => ['+68312345', 5, '+6831'],
            'nine digits, five asked' => ['+683123456', 5, '+68312'],
            'six digits leave two' => ['+123456', 5, '+12'],
            'five digits leave fewer than two' => ['+12345', 5, null],
            'without plus' => ['6831234', 5, '+683'],
        ];
    }

    public function testPrefixAlwaysHidesTheLastFourDigits(): void
    {
        for ($length = 6; $length <= 15; $length++) {
            $e164 = '+' . substr('683123456789012', 0, $length);
            for ($digits = 2; $digits <= 7; $digits++) {
                $prefix = DialCodeMap::safePrefix($e164, $digits);
                self::assertNotNull($prefix, $e164);
                self::assertLessThanOrEqual($length - DialCodeMap::HIDDEN_DIGITS, strlen($prefix) - 1, $e164);
            }
        }
    }

    /**
     * @dataProvider callingCodeCases
     *
     * @param list<string> $expected
     */
    public function testCallingCodes(string $iso, array $expected): void
    {
        self::assertSame($expected, DialCodeMap::callingCodes($iso));
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function callingCodeCases(): array
    {
        return [
            'United States' => ['US', ['1']],
            'Canada' => ['CA', ['1']],
            'Russia' => ['RU', ['7']],
            'Kazakhstan' => ['KZ', ['7']],
            'United Kingdom' => ['GB', ['44']],
            'Jersey' => ['JE', ['44']],
            'Indonesia' => ['ID', ['62']],
            'two codes' => ['SH', ['247', '290']],
            'lower case and spaces' => [' id ', ['62']],
            'unknown' => ['ZZ', []],
            'empty' => ['', []],
        ];
    }

    public function testMajorMarketsHaveWellFormedCallingCodes(): void
    {
        foreach (['US', 'CA', 'RU', 'GB', 'ID', 'VN', 'TH', 'IN', 'BR', 'NG', 'EG', 'BY'] as $iso) {
            $codes = DialCodeMap::callingCodes($iso);
            self::assertNotSame([], $codes, $iso);
            foreach ($codes as $code) {
                self::assertMatchesRegularExpression('/\A[1-9][0-9]{0,2}\z/', $code, $iso);
            }
        }
    }

    public function testPrefixNeverRevealsMoreThanSevenDigits(): void
    {
        for ($digits = -1; $digits <= 20; $digits++) {
            $prefix = DialCodeMap::safePrefix('+6281200000123', $digits);
            self::assertNotNull($prefix);
            self::assertMatchesRegularExpression('/\A\+[1-9][0-9]{1,6}\z/', $prefix);
        }
    }
}
