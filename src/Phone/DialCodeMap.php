<?php

declare(strict_types=1);

namespace Panoptid\Argus\Phone;

/**
 * Country resolution from an E.164 calling prefix, identical to the Argus server.
 *
 * The server treats an unambiguous phone prefix as authoritative for the country of a
 * phone number. Resolving it the same way here keeps `phone_country_iso` consistent
 * with what the server derives from `phone_prefix`.
 *
 * The tables are generated from the server source of truth by
 * tools/sync-dial-code-map.php. Do not edit them by hand.
 */
final class DialCodeMap
{
    // <generated:tables>
    /**
     * @var array<int, string>
     */
    public const TWO_DIGIT = [
        '20' => 'EG', '27' => 'ZA', '30' => 'GR', '31' => 'NL', '32' => 'BE', '33' => 'FR',
        '34' => 'ES', '36' => 'HU', '39' => 'IT', '40' => 'RO', '41' => 'CH', '43' => 'AT',
        '44' => 'GB', '45' => 'DK', '46' => 'SE', '47' => 'NO', '48' => 'PL', '49' => 'DE',
        '51' => 'PE', '52' => 'MX', '53' => 'CU', '54' => 'AR', '55' => 'BR', '56' => 'CL',
        '57' => 'CO', '58' => 'VE', '60' => 'MY', '61' => 'AU', '62' => 'ID', '63' => 'PH',
        '64' => 'NZ', '65' => 'SG', '66' => 'TH', '70' => 'RU', '71' => 'RU', '72' => 'RU',
        '73' => 'RU', '74' => 'RU', '75' => 'RU', '76' => 'KZ', '77' => 'KZ', '78' => 'RU',
        '79' => 'RU', '81' => 'JP', '82' => 'KR', '84' => 'VN', '86' => 'CN', '90' => 'TR',
        '91' => 'IN', '92' => 'PK', '93' => 'AF', '94' => 'LK', '95' => 'MM', '98' => 'IR',
    ];

    /**
     * @var array<int, string>
     */
    public const THREE_DIGIT = [
        '211' => 'SS', '212' => 'MA', '213' => 'DZ', '216' => 'TN', '218' => 'LY', '220' => 'GM',
        '221' => 'SN', '222' => 'MR', '223' => 'ML', '224' => 'GN', '225' => 'CI', '226' => 'BF',
        '227' => 'NE', '228' => 'TG', '229' => 'BJ', '230' => 'MU', '231' => 'LR', '232' => 'SL',
        '233' => 'GH', '234' => 'NG', '235' => 'TD', '236' => 'CF', '237' => 'CM', '238' => 'CV',
        '239' => 'ST', '240' => 'GQ', '241' => 'GA', '242' => 'CG', '243' => 'CD', '244' => 'AO',
        '245' => 'GW', '246' => 'IO', '247' => 'SH', '248' => 'SC', '249' => 'SD', '250' => 'RW',
        '251' => 'ET', '252' => 'SO', '253' => 'DJ', '254' => 'KE', '255' => 'TZ', '256' => 'UG',
        '257' => 'BI', '258' => 'MZ', '260' => 'ZM', '261' => 'MG', '262' => 'RE', '263' => 'ZW',
        '264' => 'NA', '265' => 'MW', '266' => 'LS', '267' => 'BW', '268' => 'SZ', '269' => 'KM',
        '290' => 'SH', '291' => 'ER', '297' => 'AW', '298' => 'FO', '299' => 'GL', '350' => 'GI',
        '351' => 'PT', '352' => 'LU', '353' => 'IE', '354' => 'IS', '355' => 'AL', '356' => 'MT',
        '357' => 'CY', '358' => 'FI', '359' => 'BG', '370' => 'LT', '371' => 'LV', '372' => 'EE',
        '373' => 'MD', '374' => 'AM', '375' => 'BY', '376' => 'AD', '377' => 'MC', '378' => 'SM',
        '379' => 'VA', '380' => 'UA', '381' => 'RS', '382' => 'ME', '383' => 'XK', '385' => 'HR',
        '386' => 'SI', '387' => 'BA', '389' => 'MK', '420' => 'CZ', '421' => 'SK', '423' => 'LI',
        '500' => 'FK', '501' => 'BZ', '502' => 'GT', '503' => 'SV', '504' => 'HN', '505' => 'NI',
        '506' => 'CR', '507' => 'PA', '508' => 'PM', '509' => 'HT', '590' => 'GP', '591' => 'BO',
        '592' => 'GY', '593' => 'EC', '594' => 'GF', '595' => 'PY', '596' => 'MQ', '597' => 'SR',
        '598' => 'UY', '599' => 'CW', '670' => 'TL', '672' => 'NF', '673' => 'BN', '674' => 'NR',
        '675' => 'PG', '676' => 'TO', '677' => 'SB', '678' => 'VU', '679' => 'FJ', '680' => 'PW',
        '681' => 'WF', '682' => 'CK', '683' => 'NU', '685' => 'WS', '686' => 'KI', '687' => 'NC',
        '688' => 'TV', '689' => 'PF', '690' => 'TK', '691' => 'FM', '692' => 'MH', '850' => 'KP',
        '852' => 'HK', '853' => 'MO', '855' => 'KH', '856' => 'LA', '880' => 'BD', '886' => 'TW',
        '960' => 'MV', '961' => 'LB', '962' => 'JO', '963' => 'SY', '964' => 'IQ', '965' => 'KW',
        '966' => 'SA', '967' => 'YE', '968' => 'OM', '970' => 'PS', '971' => 'AE', '972' => 'IL',
        '973' => 'BH', '974' => 'QA', '975' => 'BT', '976' => 'MN', '977' => 'NP', '992' => 'TJ',
        '993' => 'TM', '994' => 'AZ', '995' => 'GE', '996' => 'KG', '998' => 'UZ',
    ];

    /**
     * @var array<int, string>
     */
    public const UK_CROWN_DEPENDENCY = [
        '441481' => 'GG', '441534' => 'JE', '441624' => 'IM', '447509' => 'JE', '447624' => 'IM', '447781' => 'GG',
        '447797' => 'JE', '447829' => 'JE', '447839' => 'GG', '447924' => 'IM', '447937' => 'JE',
    ];

    /**
     * @var array<int, string>
     */
    public const NANP_NON_US = [
        '1204' => 'CA', '1226' => 'CA', '1236' => 'CA', '1242' => 'BS', '1246' => 'BB', '1249' => 'CA',
        '1250' => 'CA', '1257' => 'CA', '1263' => 'CA', '1264' => 'AI', '1268' => 'AG', '1284' => 'VG',
        '1289' => 'CA', '1306' => 'CA', '1340' => 'VI', '1343' => 'CA', '1345' => 'KY', '1354' => 'CA',
        '1365' => 'CA', '1367' => 'CA', '1368' => 'CA', '1382' => 'CA', '1387' => 'CA', '1403' => 'CA',
        '1416' => 'CA', '1418' => 'CA', '1428' => 'CA', '1431' => 'CA', '1437' => 'CA', '1438' => 'CA',
        '1441' => 'BM', '1450' => 'CA', '1468' => 'CA', '1473' => 'GD', '1474' => 'CA', '1506' => 'CA',
        '1514' => 'CA', '1519' => 'CA', '1548' => 'CA', '1579' => 'CA', '1581' => 'CA', '1584' => 'CA',
        '1587' => 'CA', '1604' => 'CA', '1613' => 'CA', '1639' => 'CA', '1647' => 'CA', '1649' => 'TC',
        '1658' => 'JM', '1664' => 'MS', '1670' => 'MP', '1671' => 'GU', '1672' => 'CA', '1683' => 'CA',
        '1684' => 'AS', '1705' => 'CA', '1709' => 'CA', '1721' => 'SX', '1742' => 'CA', '1753' => 'CA',
        '1758' => 'LC', '1767' => 'DM', '1778' => 'CA', '1780' => 'CA', '1782' => 'CA', '1784' => 'VC',
        '1787' => 'PR', '1807' => 'CA', '1809' => 'DO', '1819' => 'CA', '1825' => 'CA', '1829' => 'DO',
        '1849' => 'DO', '1851' => 'CA', '1867' => 'CA', '1868' => 'TT', '1869' => 'KN', '1873' => 'CA',
        '1876' => 'JM', '1879' => 'CA', '1902' => 'CA', '1905' => 'CA', '1939' => 'PR', '1942' => 'CA',
    ];
    // </generated:tables>

    /**
     * Resolves an ISO 3166-1 alpha-2 country code from an E.164 number or prefix.
     *
     * Accepts a full number ("+6281200000123") as well as a prefix ("+62812").
     * Returns null when the input is not "+" followed by digits, when the prefix is
     * unassigned, or when it is too short to split a shared zone such as "+1".
     */
    public static function countryIsoFromPrefix(string $phonePrefix): ?string
    {
        $value = trim($phonePrefix);
        if (strlen($value) < 3 || $value[0] !== '+') {
            return null;
        }
        $digits = substr($value, 1);
        if (preg_match('/\A[0-9]+\z/', $digits) !== 1) {
            return null;
        }

        if ($digits[0] === '1') {
            if (strlen($digits) < 4) {
                return null;
            }
            $nanp = self::NANP_NON_US[substr($digits, 0, 4)] ?? null;
            if ($nanp !== null) {
                return $nanp;
            }

            return ($digits[1] >= '2' && $digits[1] <= '9') ? 'US' : null;
        }

        if (strlen($digits) >= 6) {
            $crown = self::UK_CROWN_DEPENDENCY[substr($digits, 0, 6)] ?? null;
            if ($crown !== null) {
                return $crown;
            }
        }

        $two = self::TWO_DIGIT[substr($digits, 0, 2)] ?? null;
        if ($two !== null) {
            return $two;
        }

        if (strlen($digits) >= 3) {
            return self::THREE_DIGIT[substr($digits, 0, 3)] ?? null;
        }

        return null;
    }

    /**
     * Digits at the end of a number that a phone prefix never reveals.
     */
    public const HIDDEN_DIGITS = 4;

    /**
     * @var array<string, list<string>>|null ISO country => calling codes, built on first use.
     */
    private static ?array $callingCodes = null;

    /**
     * Returns the k-anonymous prefix of an E.164 number: "+" and its first 2 to 7 digits.
     *
     * Argus rejects a prefix of 8 or more digits as personal data, so $digits is clamped
     * to 2..7 whatever the caller passes. The last HIDDEN_DIGITS digits always stay
     * hidden as well: the prefix of a short number (a seven-digit Pacific numbering plan,
     * a service number) is cut to its first length - 4 digits, so "+6831234" gives at
     * most "+683", never the whole number. Null when fewer than two digits would remain.
     */
    public static function safePrefix(string $e164, int $digits = 5): ?string
    {
        $onlyDigits = ltrim($e164, '+');
        $count = min(max(2, min($digits, 7)), strlen($onlyDigits) - self::HIDDEN_DIGITS);
        if ($count < 2) {
            return null;
        }
        $prefix = '+' . substr($onlyDigits, 0, $count);

        return preg_match('/\A\+[1-9][0-9]{1,6}\z/', $prefix) === 1 ? $prefix : null;
    }

    /**
     * Country calling codes of an ISO 3166-1 alpha-2 country, derived from the same tables.
     *
     * "US" and the other North American Numbering Plan countries give "1", "RU" and "KZ"
     * give "7", "GB" and the Crown Dependencies give "44". A country with more than one
     * code (Saint Helena: 247 and 290) gives all of them, in table order.
     *
     * @return list<string> Empty for an unknown or malformed country code.
     */
    public static function callingCodes(string $countryIso): array
    {
        if (self::$callingCodes === null) {
            $pairs = [['US', '1']];
            foreach (self::TWO_DIGIT as $prefix => $iso) {
                // "+7" is one zone split by its second digit: 70 to 79 are prefixes, not codes.
                $code = (string) $prefix;
                $pairs[] = [$iso, $code[0] === '7' ? '7' : $code];
            }
            foreach (self::THREE_DIGIT as $prefix => $iso) {
                $pairs[] = [$iso, (string) $prefix];
            }
            foreach (self::UK_CROWN_DEPENDENCY as $iso) {
                $pairs[] = [$iso, '44'];
            }
            foreach (self::NANP_NON_US as $iso) {
                $pairs[] = [$iso, '1'];
            }

            $codes = [];
            foreach ($pairs as [$iso, $code]) {
                if (!isset($codes[$iso]) || !in_array($code, $codes[$iso], true)) {
                    $codes[$iso][] = $code;
                }
            }
            self::$callingCodes = $codes;
        }

        $iso = strtr(trim($countryIso), 'abcdefghijklmnopqrstuvwxyz', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ');

        return self::$callingCodes[$iso] ?? [];
    }
}
