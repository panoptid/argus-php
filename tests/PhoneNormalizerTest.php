<?php

declare(strict_types=1);

namespace Panoptid\Argus\Tests;

use Panoptid\Argus\Phone\DefaultPhoneNormalizer;
use Panoptid\Argus\Phone\PhoneNormalizerInterface;
use Panoptid\Argus\Tests\Support\TestCase;

/**
 * Every number in this file is synthetic.
 */
final class PhoneNormalizerTest extends TestCase
{
    /**
     * @dataProvider numbers
     */
    public function testNormalize(string $raw, ?string $country, ?string $expected): void
    {
        self::assertSame($expected, (new DefaultPhoneNormalizer())->normalize($raw, $country));
    }

    /**
     * @return array<string, array{0: string, 1: string|null, 2: string|null}>
     */
    public static function numbers(): array
    {
        return [
            // International formats need no country at all.
            'E.164' => ['+6281200000123', null, '+6281200000123'],
            'E.164 with punctuation' => ['+62 812-0000-0123', null, '+6281200000123'],
            'E.164 ignores the hint' => ['+6281200000123', 'RU', '+6281200000123'],
            'international 00 prefix' => ['0062 812 0000 0123', null, '+6281200000123'],
            'international 00 prefix ignores the hint' => ['0062 812 0000 0123', 'RU', '+6281200000123'],
            'bracketed trunk zero' => ['+44 (0) 7700 900123', null, '+447700900123'],
            'digits only are read as international' => ['6281200000123', null, '+6281200000123'],
            'NANP' => ['+1 (202) 555-0123', null, '+12025550123'],
            'tel: style separators' => ['+62.812.0000.0123', null, '+6281200000123'],

            // "8" followed by ten digits means +7 in Russia and Kazakhstan only.
            'RU national 8' => ['8 (900) 000-01-23', 'RU', '+79000000123'],
            'KZ national 8' => ['8 700 000 01 23', 'KZ', '+77000000123'],
            'lower-case hint' => ['8 (900) 000-01-23', 'ru', '+79000000123'],
            '8 + ten digits without a country stays as typed' => ['89000000123', null, '+89000000123'],
            'another country never turns 8 + ten digits into +7' => ['89000000123', 'ID', null],
            'too long for a Vietnamese national number' => ['89000000123', 'VN', null],
            'Vietnam without plus is not rewritten to +7' => ['84912345678', null, '+84912345678'],
            'Vietnam without plus, Vietnam hint' => ['84912345678', 'VN', '+84912345678'],
            'Cambodia without plus is not rewritten to +7' => ['85512345678', 'KH', '+85512345678'],
            'China without plus is not rewritten to +7' => ['8613800000123', 'CN', '+8613800000123'],
            'RU hint, 8 with nine digits is not a trunk prefix' => ['8900000012', 'RU', '+78900000012'],
            'RU hint, 8 with eight digits is rejected' => ['890000001', 'RU', null],
            'RU hint, already international' => ['79000000123', 'RU', '+79000000123'],

            // Trunk "0" of the major markets.
            'Indonesia' => ['0812-0000-0123', 'ID', '+6281200000123'],
            'Vietnam' => ['0912 345 678', 'VN', '+84912345678'],
            'Cambodia' => ['012 345 678', 'KH', '+85512345678'],
            'Philippines' => ['0917 123 4567', 'PH', '+639171234567'],
            'Thailand' => ['081 000 0123', 'TH', '+66810000123'],
            'Malaysia' => ['012-345 6789', 'MY', '+60123456789'],
            'Myanmar' => ['09 1234 5678', 'MM', '+95912345678'],
            'Laos' => ['020 5555 0123', 'LA', '+8562055550123'],
            'Bangladesh' => ['01712-345678', 'BD', '+8801712345678'],
            'India' => ['098765 43210', 'IN', '+919876543210'],
            'Pakistan' => ['0300 1234567', 'PK', '+923001234567'],
            'Iran' => ['0912 000 0123', 'IR', '+989120000123'],
            'Turkey' => ['0532 000 01 23', 'TR', '+905320000123'],
            'Egypt' => ['010 0000 1234', 'EG', '+201000001234'],
            'Nigeria' => ['0803 000 0123', 'NG', '+2348030000123'],
            'United Kingdom' => ['07700 900123', 'GB', '+447700900123'],
            'Germany' => ['0151 00000123', 'DE', '+4915100000123'],
            'Belarus 80 trunk' => ['8 029 000-01-23', 'BY', '+375290000123'],
            'trunk rule needs its country' => ['08120000123', null, null],
            'country without a trunk rule' => ['2025550123', 'US', '+12025550123'],

            // The country's own calling code, already typed or put in front. Another
            // country's calling code is never guessed.
            'US national number is not read as Egypt' => ['2025550123', 'US', '+12025550123'],
            'US number with its calling code' => ['12025550123', 'US', '+12025550123'],
            'US national number cannot start with 1' => ['1025550100', 'US', null],
            'US national exchange cannot start with 1' => ['2021550100', 'US', null],
            'US with calling code and invalid area code' => ['11025550100', 'US', null],
            'US number of the wrong length' => ['202555012', 'US', null],
            'Canada shares +1' => ['4165550123', 'CA', '+14165550123'],
            'Canada with its calling code' => ['14165550123', 'ca', '+14165550123'],
            'Indonesia without trunk is not read as Japan' => ['8123456789', 'ID', null],
            'Indonesia with its calling code' => ['6281200000123', 'ID', '+6281200000123'],
            'foreign number without plus is not guessed for ID' => ['84912345678', 'ID', null],
            'Russia without trunk' => ['9000000123', 'RU', '+79000000123'],
            'Kazakhstan with its calling code' => ['77000000123', 'KZ', '+77000000123'],
            'UK with its calling code' => ['447700900123', 'GB', '+447700900123'],
            'Vietnam mobile 084 with trunk zero' => ['0842345678', 'VN', '+84842345678'],
            'Thailand mobile 066 with trunk zero' => ['0661234567', 'TH', '+66661234567'],
            'India mobile starting with 91' => ['9123456789', 'IN', '+919123456789'],
            'India with its calling code' => ['919123456789', 'IN', '+919123456789'],
            'Iran mobile 0998 without trunk' => ['9981234567', 'IR', '+989981234567'],
            'Turkey without trunk' => ['5320000123', 'TR', '+905320000123'],
            'Spain without trunk is not Australia' => ['612 345 678', 'ES', '+34612345678'],
            'Spain wrong length' => ['6123 4567', 'ES', null],
            'Belarus without trunk' => ['290000123', 'BY', '+375290000123'],
            'Belarus with its calling code' => ['375290000123', 'BY', '+375290000123'],
            'Saint Helena first code' => ['2471234', 'SH', '+2471234'],
            'Saint Helena second code' => ['2901234', 'SH', '+2901234'],
            'too long for the country' => ['123456789012345', 'ID', null],
            'unknown country reads digits as international' => ['6281200000123', 'ZZ', '+6281200000123'],
            'unassigned country AQ reads digits as international' => ['2025550100', 'AQ', '+2025550100'],
            'empty country reads digits as international' => ['6281200000123', ' ', '+6281200000123'],

            // Digits typed with a non-Latin keyboard.
            'Persian digits' => ["\u{06F0}\u{06F9}\u{06F1}\u{06F2} \u{06F0}\u{06F0}\u{06F0} \u{06F0}\u{06F1}\u{06F2}\u{06F3}", 'IR', '+989120000123'],
            'Arabic-Indic digits' => ["+\u{0662}\u{0660}\u{0661}\u{0660}\u{0660}\u{0660}\u{0660}\u{0660}\u{0661}\u{0662}\u{0663}\u{0664}", null, '+201000001234'],
            'Thai digits' => ["\u{0E50}\u{0E58}\u{0E51} \u{0E50}\u{0E50}\u{0E50} \u{0E50}\u{0E51}\u{0E52}\u{0E53}", 'TH', '+66810000123'],
            'Myanmar digits' => ["\u{1040}\u{1049} \u{1041}\u{1042}\u{1043}\u{1044} \u{1045}\u{1046}\u{1047}\u{1048}", 'MM', '+95912345678'],
            'Bengali digits' => ["\u{09E6}\u{09E7}\u{09ED}\u{09E7}\u{09E8}-\u{09E9}\u{09EA}\u{09EB}\u{09EC}\u{09ED}\u{09EE}", 'BD', '+8801712345678'],
            'Khmer digits' => ["\u{17E0}\u{17E1}\u{17E2} \u{17E3}\u{17E4}\u{17E5} \u{17E6}\u{17E7}\u{17E8}", 'KH', '+85512345678'],
            'Lao digits' => ["\u{0ED0}\u{0ED2}\u{0ED0} \u{0ED5}\u{0ED5}\u{0ED5}\u{0ED5} \u{0ED0}\u{0ED1}\u{0ED2}\u{0ED3}", 'LA', '+8562055550123'],
            'Devanagari digits' => ["\u{0966}\u{096F}\u{096E}\u{096D}\u{096C}\u{096B} \u{096A}\u{0969}\u{0968}\u{0967}\u{0966}", 'IN', '+919876543210'],
            'full-width digits and plus' => ["\u{FF0B}\u{FF16}\u{FF12}\u{FF18}\u{FF11}\u{FF12}\u{FF10}\u{FF10}\u{FF10}\u{FF10}\u{FF10}\u{FF11}\u{FF12}\u{FF13}", null, '+6281200000123'],

            // Rejected input.
            'empty' => ['', null, null],
            'whitespace' => ["  \t ", 'RU', null],
            'letters only' => ['not a phone', 'RU', null],
            'too short' => ['+12345', null, null],
            'too long' => ['+1234567890123456', null, null],
            'leading zero after plus' => ['+0812000012', null, null],
            'plus only' => ['+', null, null],
            'double zero only' => ['00', null, null],
        ];
    }

    public function testResultIsAlwaysStrictE164OrNull(): void
    {
        $normalizer = new DefaultPhoneNormalizer();
        $inputs = ['+6281200000123', "+62812\n0000123", '+62 812 0000 0123 ext. 5', '++6281200000123', '+62+81200000123', "\0+6281200000123"];
        foreach ($inputs as $input) {
            $result = $normalizer->normalize($input, 'ID');
            if ($result !== null) {
                self::assertTrue(DefaultPhoneNormalizer::isE164($result), 'not E.164: ' . $result);
            }
        }
        self::assertNull($normalizer->normalize('++6281200000123'));
        self::assertNull($normalizer->normalize('+62+81200000123'));
    }

    public function testIsE164(): void
    {
        self::assertTrue(DefaultPhoneNormalizer::isE164('+6281200000123'));
        self::assertTrue(DefaultPhoneNormalizer::isE164('+1234567'));
        self::assertTrue(DefaultPhoneNormalizer::isE164('+123456789012345'));
        self::assertFalse(DefaultPhoneNormalizer::isE164('+123456'));
        self::assertFalse(DefaultPhoneNormalizer::isE164('+1234567890123456'));
        self::assertFalse(DefaultPhoneNormalizer::isE164('6281200000123'));
        self::assertFalse(DefaultPhoneNormalizer::isE164("+6281200000123\n"));
        self::assertFalse(DefaultPhoneNormalizer::isE164('+0281200000123'));
    }

    public function testTrunkRulesCoverTheMajorMarkets(): void
    {
        foreach (['RU', 'KZ', 'ID', 'VN', 'KH', 'PH', 'TH', 'MY', 'MM', 'LA', 'BD', 'IN', 'PK', 'IR', 'TR', 'EG', 'NG', 'GB'] as $iso) {
            self::assertTrue(DefaultPhoneNormalizer::hasTrunkRule($iso), $iso);
        }
        self::assertTrue(DefaultPhoneNormalizer::hasTrunkRule('id'));
        self::assertFalse(DefaultPhoneNormalizer::hasTrunkRule('US'));
        self::assertFalse(DefaultPhoneNormalizer::hasTrunkRule(''));
    }

    public function testSafePhonePrefix(): void
    {
        $normalizer = new DefaultPhoneNormalizer();

        self::assertInstanceOf(PhoneNormalizerInterface::class, $normalizer);
        self::assertSame('+62812', $normalizer->safePhonePrefix('+6281200000123'));
        self::assertSame('+6281200', $normalizer->safePhonePrefix('+6281200000123', 9));
    }
}
