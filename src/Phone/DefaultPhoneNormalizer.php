<?php

declare(strict_types=1);

namespace Panoptid\Argus\Phone;

/**
 * Dependency-free phone normalizer.
 *
 * It covers what real OTP traffic looks like without a phone metadata library:
 *
 *  - digits typed with a Persian, Arabic, Devanagari, Bengali, Thai, Lao, Myanmar,
 *    Khmer or full-width keyboard are transliterated to ASCII;
 *  - "+", the "00" international prefix and the "(0)" trunk marker are understood;
 *  - digits without "+" or "00" are read in the country $defaultCountryIso, and only
 *    ever get the calling code of that country (see below).
 *
 * Digits without "+" or "00", when the country is known (it has a calling code in
 * DialCodeMap):
 *
 *  1. the national trunk rule of the country, when it has one: "0812..." with "ID"
 *     becomes "+62812...", "8 900 ..." with "RU" becomes "+7900...";
 *  2. otherwise digits that already start with the calling code of the country, and
 *     have a plausible length after it, are that number with "+" in front:
 *     "6281200000123" with "ID", "12025550123" with "US";
 *  3. otherwise the calling code of the country is put in front, when the result has
 *     a plausible length: "2025550123" with "US" becomes "+12025550123".
 *
 * A different country's calling code is never guessed: "2025550123" with "US" never
 * becomes "+20..." (Egypt), and "8123456789" with "ID" never becomes "+81..." (Japan).
 * Digits that fit none of the three readings give null. "Plausible length" is the
 * national number length of the numbering plan where it is known and fixed (ten
 * digits after +1, +7, +90, +91 and +98, nine after +375, nine or ten after +84,
 * eight or nine after +66) and the E.164 limits elsewhere. The known lengths matter
 * when a national number itself starts with the calling code: "0842345678" typed
 * without its trunk zero in Vietnam is "+84842345678", not "+842345678".
 *
 * Without a known country, digits without "+" are taken to be an international number
 * already. For full numbering-plan accuracy, implement PhoneNormalizerInterface on top
 * of a phone library, or pass the exact E.164 number your SMS gateway sends to.
 */
final class DefaultPhoneNormalizer implements PhoneNormalizerInterface
{
    /**
     * National trunk rules: ISO country => [trunk prefix, calling code, national number length].
     *
     * A length of 0 accepts any length; the final E.164 check still applies. The "8"
     * rule is restricted to exactly ten national digits and to RU/KZ, because many
     * international numbers written without "+" also start with 8 (Vietnam 84,
     * Cambodia 855, China 86).
     */
    private const TRUNK_RULES = [
        'RU' => ['8', '7', 10],
        'KZ' => ['8', '7', 10],
        'BY' => ['80', '375', 9],

        // South-East and East Asia, Oceania
        'ID' => ['0', '62', 0], 'MY' => ['0', '60', 0], 'PH' => ['0', '63', 0], 'TH' => ['0', '66', 0],
        'VN' => ['0', '84', 0], 'KH' => ['0', '855', 0], 'LA' => ['0', '856', 0], 'MM' => ['0', '95', 0],
        'JP' => ['0', '81', 0], 'KR' => ['0', '82', 0], 'CN' => ['0', '86', 0], 'TW' => ['0', '886', 0],
        'AU' => ['0', '61', 0], 'NZ' => ['0', '64', 0],

        // South Asia
        'BD' => ['0', '880', 0], 'IN' => ['0', '91', 0], 'PK' => ['0', '92', 0], 'LK' => ['0', '94', 0],
        'NP' => ['0', '977', 0], 'AF' => ['0', '93', 0],

        // Middle East, Caucasus and Central Asia
        'IR' => ['0', '98', 0], 'TR' => ['0', '90', 0], 'IQ' => ['0', '964', 0], 'SA' => ['0', '966', 0],
        'AE' => ['0', '971', 0], 'IL' => ['0', '972', 0], 'JO' => ['0', '962', 0], 'AZ' => ['0', '994', 0],
        'GE' => ['0', '995', 0], 'AM' => ['0', '374', 0], 'KG' => ['0', '996', 0],

        // Africa
        'EG' => ['0', '20', 0], 'MA' => ['0', '212', 0], 'DZ' => ['0', '213', 0], 'ZA' => ['0', '27', 0],
        'NG' => ['0', '234', 0], 'KE' => ['0', '254', 0], 'TZ' => ['0', '255', 0], 'UG' => ['0', '256', 0],
        'GH' => ['0', '233', 0], 'ET' => ['0', '251', 0], 'RW' => ['0', '250', 0],

        // Europe
        'GB' => ['0', '44', 0], 'DE' => ['0', '49', 0], 'FR' => ['0', '33', 0], 'NL' => ['0', '31', 0],
        'BE' => ['0', '32', 0], 'AT' => ['0', '43', 0], 'CH' => ['0', '41', 0], 'SE' => ['0', '46', 0],
        'FI' => ['0', '358', 0], 'IE' => ['0', '353', 0], 'RO' => ['0', '40', 0], 'BG' => ['0', '359', 0],
        'RS' => ['0', '381', 0], 'HR' => ['0', '385', 0], 'SI' => ['0', '386', 0], 'SK' => ['0', '421', 0],
        'UA' => ['0', '380', 0], 'MD' => ['0', '373', 0],

        // Latin America
        'VE' => ['0', '58', 0], 'PE' => ['0', '51', 0],
    ];

    /**
     * National number lengths, [shortest, longest], of numbering plans where every
     * number has one of a few known lengths.
     */
    private const NATIONAL_LENGTHS = [
        '1' => [10, 10],
        '7' => [10, 10],
        '66' => [8, 9],
        '84' => [9, 10],
        '90' => [10, 10],
        '91' => [10, 10],
        '98' => [10, 10],
        '375' => [9, 9],
    ];

    private const MAX_E164_DIGITS = 15;

    private const MIN_E164_DIGITS = 7;

    /**
     * First code point of each supported block of ten decimal digits.
     */
    private const DIGIT_BLOCKS = [
        0x0660, // Arabic-Indic
        0x06F0, // Extended Arabic-Indic (Persian, Urdu)
        0x0966, // Devanagari
        0x09E6, // Bengali
        0x0E50, // Thai
        0x0ED0, // Lao
        0x1040, // Myanmar
        0x17E0, // Khmer
        0xFF10, // Full-width
    ];

    /**
     * @var array<string, string>|null
     */
    private static ?array $digitMap = null;

    public function normalize(
        #[\SensitiveParameter]
        string $raw,
        ?string $defaultCountryIso = null
    ): ?string {
        $value = strtr(trim($raw), self::digitMap());
        if ($value === '') {
            return null;
        }

        $international = preg_match('/\A[^0-9+]*(\+|00)/', $value) === 1;
        if ($international) {
            // "+44 (0) 7700 900123": the bracketed zero is a national trunk marker, not a digit.
            $value = (string) preg_replace('/\(\s*0\s*\)/', '', $value);
        }

        $cleaned = (string) preg_replace('/[^0-9+]/', '', $value);
        if ($cleaned === '') {
            return null;
        }

        if ($cleaned[0] === '+') {
            $candidate = $cleaned;
        } elseif (strncmp($cleaned, '00', 2) === 0) {
            $candidate = '+' . substr($cleaned, 2);
        } else {
            $candidate = $this->readInCountry($cleaned, $defaultCountryIso);
        }

        return $candidate !== null && self::isE164($candidate) ? $candidate : null;
    }

    /**
     * Returns "+" and the first 2 to 7 digits of an E.164 number.
     *
     * @see DialCodeMap::safePrefix()
     */
    public function safePhonePrefix(string $e164, int $digits = 5): ?string
    {
        return DialCodeMap::safePrefix($e164, $digits);
    }

    /**
     * Strict E.164: "+", a non-zero digit, then 6 to 14 more digits.
     */
    public static function isE164(string $value): bool
    {
        return preg_match('/\A\+[1-9][0-9]{6,14}\z/', $value) === 1;
    }

    /**
     * Whether a national trunk rule exists for the given country.
     */
    public static function hasTrunkRule(string $countryIso): bool
    {
        return isset(self::TRUNK_RULES[self::upper($countryIso)]);
    }

    /**
     * Reads digits written without "+" or "00" (see the class description).
     */
    private function readInCountry(string $digits, ?string $countryIso): ?string
    {
        $iso = $countryIso !== null ? self::upper($countryIso) : '';
        $codes = $iso !== '' ? self::callingCodesOf($iso) : [];
        if ($codes === []) {
            // No usable country: the digits are taken to be an international number.
            return '+' . $digits;
        }

        $national = $this->applyTrunkRule($digits, $iso);
        if ($national !== null) {
            return $national;
        }

        foreach ($codes as $code) {
            if (strncmp($digits, $code, strlen($code)) === 0
                && self::isPlausible($code, substr($digits, strlen($code)))
            ) {
                return '+' . $digits;
            }
        }

        return self::isPlausible($codes[0], $digits) ? '+' . $codes[0] . $digits : null;
    }

    /**
     * @return list<string> Calling codes of the country, the one of its trunk rule first.
     */
    private static function callingCodesOf(string $iso): array
    {
        $codes = DialCodeMap::callingCodes($iso);
        $rule = self::TRUNK_RULES[$iso] ?? null;
        if ($rule !== null) {
            $codes = array_values(array_unique(array_merge([$rule[1]], $codes)));
        }

        return $codes;
    }

    /**
     * Whether a national number can follow the calling code.
     */
    private static function isPlausible(string $code, string $national): bool
    {
        if ($national === '') {
            return false;
        }
        $lengths = self::NATIONAL_LENGTHS[$code] ?? null;
        if ($lengths !== null) {
            return strlen($national) >= $lengths[0] && strlen($national) <= $lengths[1];
        }
        $total = strlen($code) + strlen($national);

        return $total >= self::MIN_E164_DIGITS && $total <= self::MAX_E164_DIGITS;
    }

    private function applyTrunkRule(string $digits, string $iso): ?string
    {
        $rule = self::TRUNK_RULES[$iso] ?? null;
        if ($rule === null) {
            return null;
        }

        [$trunk, $callingCode, $nationalLength] = $rule;
        $trunkLength = strlen($trunk);
        if (strncmp($digits, $trunk, $trunkLength) !== 0) {
            return null;
        }

        $national = substr($digits, $trunkLength);
        if ($national === '') {
            return null;
        }
        if ($nationalLength > 0 && strlen($national) !== $nationalLength) {
            return null;
        }

        return '+' . $callingCode . $national;
    }

    private static function upper(string $value): string
    {
        return strtr(trim($value), 'abcdefghijklmnopqrstuvwxyz', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ');
    }

    /**
     * @return array<string, string>
     */
    private static function digitMap(): array
    {
        if (self::$digitMap === null) {
            $map = ["\u{FF0B}" => '+'];
            foreach (self::DIGIT_BLOCKS as $start) {
                for ($digit = 0; $digit < 10; $digit++) {
                    $map[self::utf8($start + $digit)] = (string) $digit;
                }
            }
            self::$digitMap = $map;
        }

        return self::$digitMap;
    }

    /**
     * Encodes a Basic Multilingual Plane code point as UTF-8 without ext-mbstring.
     */
    private static function utf8(int $codePoint): string
    {
        if ($codePoint < 0x80) {
            return chr($codePoint);
        }
        if ($codePoint < 0x800) {
            return chr(0xC0 | ($codePoint >> 6)) . chr(0x80 | ($codePoint & 0x3F));
        }

        return chr(0xE0 | ($codePoint >> 12))
            . chr(0x80 | (($codePoint >> 6) & 0x3F))
            . chr(0x80 | ($codePoint & 0x3F));
    }
}
