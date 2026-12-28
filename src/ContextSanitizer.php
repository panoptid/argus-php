<?php

declare(strict_types=1);

namespace Panoptid\Argus;

use Panoptid\Argus\Crypto\EntityHasher;

/**
 * Canonical cross-SDK normalization and soft PII/secret scrubber for attributes.context.
 *
 * Compatible with PHP 7.4 through PHP 8.5 and PHPStan level 8.
 *
 * @internal
 */
final class ContextSanitizer
{
    public const MAX_ENTRIES = 16;
    private const MIN_KEY_BYTES = 2;
    private const MAX_KEY_BYTES = 32;
    private const MIN_VALUE_BYTES = 1;
    private const MAX_VALUE_BYTES = 64;

    /** @var array<string, true> */
    private const EXACT_SENSITIVE_KEYS = [
        'ip' => true,
        'ip_address' => true,
        'ipaddress' => true,
        'client_ip' => true,
        'clientip' => true,
        'remote_ip' => true,
        'remoteip' => true,
        'user_ip' => true,
        'userip' => true,
        'sid' => true,
        'card_number' => true,
        'cardnumber' => true,
        'session' => true,
        'session_id' => true,
        'sessionid' => true,
        'phone_hash' => true,
        'phonehash' => true,
        'phonenumber' => true,
        'account_hash' => true,
        'accounthash' => true,
        'device_hash' => true,
        'devicehash' => true,
        'emailaddress' => true,
        'auth_code' => true,
        'authcode' => true,
        'smscode' => true,
        'otpcode' => true,
        'first_name' => true,
        'firstname' => true,
        'last_name' => true,
        'lastname' => true,
        'full_name' => true,
        'fullname' => true,
        'middle_name' => true,
        'middlename' => true,
        'user_id' => true,
        'userid' => true,
        'account_id' => true,
        'accountid' => true,
        'device_id' => true,
        'deviceid' => true,
        'customer_id' => true,
        'customerid' => true,
        'client_id' => true,
        'clientid' => true,
        'member_id' => true,
        'memberid' => true,
        'api_key' => true,
        'apikey' => true,
        'access_token' => true,
        'accesstoken' => true,
        'refresh_token' => true,
        'refreshtoken' => true,
        'id_token' => true,
        'idtoken' => true,
        'auth_token' => true,
        'authtoken' => true,
        'bearer_token' => true,
        'bearertoken' => true,
        'csrf_token' => true,
        'csrftoken' => true,
    ];

    /** @var array<string, true> */
    private const STRONG_SENSITIVE_STEMS = [
        'phone' => true,
        'msisdn' => true,
        'email' => true,
        'mail' => true,
        'password' => true,
        'passwd' => true,
        'pwd' => true,
        'secret' => true,
        'token' => true,
        'jwt' => true,
        'authorization' => true,
        'cookie' => true,
        'otp' => true,
        'code' => true,
        'pin' => true,
        'pan' => true,
        'inn' => true,
        'card' => true,
        'cvv' => true,
        'cvc' => true,
        'ssn' => true,
        'passport' => true,
        'username' => true,
        'login' => true,
        'address' => true,
        'dob' => true,
        'iban' => true,
        'iin' => true,
        'nik' => true,
        'snils' => true,
        'imei' => true,
        'imsi' => true,
        'iccid' => true,
    ];

    /** @var array<string, true> */
    private const METADATA_SUFFIXES = [
        'type' => true,
        'status' => true,
        'verified' => true,
        'kind' => true,
        'mode' => true,
        'method' => true,
        'channel' => true,
        'count' => true,
        'tier' => true,
        'level' => true,
        'enabled' => true,
        'present' => true,
        'required' => true,
        'policy' => true,
        'provider' => true,
        'source' => true,
        'format' => true,
        'version' => true,
    ];

    /** @var list<string> */
    private const EXACT_SECRET_PREFIXES = [
        'sk_live_',
        'sk_test_',
        'sk_proj_',
        'pk_live_',
        'pk_test_',
        'rk_live_',
        'rk_test_',
        'ghp_',
        'gho_',
        'ghu_',
        'ghs_',
        'ghr_',
        'github_pat_',
        'glpat-',
        'xoxb-',
        'xoxp-',
        'xoxa-',
        'xoxr-',
        'xoxs-',
        'xoxe-',
    ];

    /**
     * @param mixed $raw
     *
     * @return array{context: array<string, string>|null, dropped: int, invalidContainer: bool}
     */
    public static function sanitize(
        #[\SensitiveParameter]
        $raw
    ): array {
        if ($raw === null) {
            return ['context' => null, 'dropped' => 0, 'invalidContainer' => false];
        }
        if (!is_array($raw)) {
            return ['context' => null, 'dropped' => 1, 'invalidContainer' => true];
        }
        if ($raw === []) {
            return ['context' => null, 'dropped' => 0, 'invalidContainer' => false];
        }

        /** @var list<array{0: string, 1: mixed}> $entries */
        $entries = [];
        foreach ($raw as $rawKey => $rawVal) {
            $entries[] = [(string) $rawKey, $rawVal];
        }
        usort($entries, static function (array $a, array $b): int {
            return strcmp($a[0], $b[0]);
        });

        /** @var array<string, string> $clean */
        $clean = [];
        $dropped = 0;

        foreach ($entries as $entry) {
            $rawKey = $entry[0];
            $rawVal = $entry[1];
            if (!is_string($rawVal)) {
                $dropped++;
                continue;
            }
            $key = EntityHasher::asciiLower(self::asciiTrim($rawKey));
            $val = EntityHasher::asciiLower(self::asciiTrim($rawVal));
            if (!self::isValidKey($key) || !self::isValidValue($val)) {
                $dropped++;
                continue;
            }
            if (array_key_exists($key, $clean)) {
                $dropped++;
                continue;
            }
            if (count($clean) >= self::MAX_ENTRIES) {
                $dropped++;
                continue;
            }
            $clean[$key] = $val;
        }

        return [
            'context' => $clean === [] ? null : $clean,
            'dropped' => $dropped,
            'invalidContainer' => false,
        ];
    }

    public static function isValidKey(string $key): bool
    {
        return self::isValidKeySyntax($key) && !self::isSensitiveKey($key);
    }

    public static function isValidValue(string $val): bool
    {
        return self::isValidValueSyntax($val) && !self::isUnambiguousRawPii($val) && !self::isPiiOrSecretValue($val);
    }

    public static function isValidKeySyntax(string $key): bool
    {
        $len = strlen($key);
        if ($len < self::MIN_KEY_BYTES || $len > self::MAX_KEY_BYTES) {
            return false;
        }

        return preg_match('/\A[a-z][a-z0-9_]{1,31}\z/', $key) === 1;
    }

    public static function isValidValueSyntax(string $val): bool
    {
        $len = strlen($val);
        if ($len < self::MIN_VALUE_BYTES || $len > self::MAX_VALUE_BYTES) {
            return false;
        }

        return preg_match('/\A[a-z0-9][a-z0-9_.:\/-]{0,63}\z/', $val) === 1;
    }

    public static function isSensitiveKey(string $key): bool
    {
        $lower = EntityHasher::asciiLower($key);
        if (isset(self::EXACT_SENSITIVE_KEYS[$lower])) {
            return true;
        }
        $segs = explode('_', $lower);
        if (count($segs) >= 2 && isset(self::METADATA_SUFFIXES[$segs[count($segs) - 1]])) {
            return false;
        }
        foreach ($segs as $seg) {
            if (isset(self::STRONG_SENSITIVE_STEMS[$seg])) {
                return true;
            }
        }

        return false;
    }

    public static function isPiiOrSecretValue(string $val): bool
    {
        $lower = EntityHasher::asciiLower($val);
        if ($lower === '') {
            return false;
        }
        if (self::hasSecretTokenPrefix($lower)) {
            return true;
        }
        if (self::isUuid($lower) || self::isVersionedHashPrefix($lower) || self::hasConsecutiveHex($lower, 32)) {
            return true;
        }
        if (self::isIpv4Like($lower) || self::isMacAddress($lower) || self::isIpv6Like($lower)) {
            return true;
        }

        return self::isDigitHeavyIdentifier($lower);
    }

    private static function hasSecretTokenPrefix(string $lower): bool
    {
        if (strpos($lower, 'arg_') === 0 && strlen($lower) >= 12 && substr_count($lower, '_') >= 2) {
            return true;
        }
        if (strpos($lower, 'eyj') === 0 && strlen($lower) >= 16) {
            return true;
        }
        if ((strpos($lower, 'akia') === 0 || strpos($lower, 'asia') === 0)
            && strlen($lower) === 20
            && preg_match('/\A[a-z0-9]+\z/', $lower) === 1
        ) {
            return true;
        }
        foreach (self::EXACT_SECRET_PREFIXES as $prefix) {
            if (strpos($lower, $prefix) === 0) {
                return true;
            }
        }

        return false;
    }

    private static function isUnambiguousRawPii(string $val): bool
    {
        if (strpos($val, '@') !== false) {
            return true;
        }
        $len = strlen($val);
        if ($len < 9 || $val[0] !== '+') {
            return false;
        }
        $digits = 0;
        for ($i = 1; $i < $len; $i++) {
            $c = $val[$i];
            if ($c >= '0' && $c <= '9') {
                $digits++;
            } elseif ($c !== '-' && $c !== '.' && $c !== ' ' && $c !== '(' && $c !== ')') {
                return false;
            }
        }

        return $digits >= 8;
    }

    private static function isUuid(string $s): bool
    {
        return strlen($s) === 36
            && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $s) === 1;
    }

    private static function isVersionedHashPrefix(string $s): bool
    {
        return preg_match('/\Av[1-9][0-9]*:[0-9a-f]{32,}\z/', $s) === 1;
    }

    private static function hasConsecutiveHex(string $s, int $minRun): bool
    {
        return preg_match('/[0-9a-f]{' . $minRun . ',}/', $s) === 1;
    }

    /**
     * @param list<string> $parts
     */
    private static function isCanonicalIpv4Octets(array $parts): bool
    {
        if (count($parts) !== 4) {
            return false;
        }
        foreach ($parts as $p) {
            $len = strlen($p);
            if ($len === 0 || $len > 3) {
                return false;
            }
            if ($len > 1 && $p[0] === '0') {
                return false;
            }
            if (preg_match('/\A[0-9]+\z/', $p) !== 1) {
                return false;
            }
            if ((int) $p > 255) {
                return false;
            }
        }

        return true;
    }

    private static function isCanonicalIpv4(string $s): bool
    {
        return self::isCanonicalIpv4Octets(explode('.', $s));
    }

    private static function isIpv4Like(string $s): bool
    {
        if (self::isCanonicalIpv4($s)) {
            return true;
        }
        $slash = strpos($s, '/');
        if ($slash !== false && $slash > 0 && self::isCanonicalIpv4(substr($s, 0, $slash))) {
            return true;
        }
        $colon = strpos($s, ':');
        if ($colon !== false
            && $colon > 0
            && self::isCanonicalIpv4(substr($s, 0, $colon))
            && self::isAllAsciiDigitsNonEmpty(substr($s, $colon + 1))
        ) {
            return true;
        }
        $parts = explode('-', $s);
        $count = count($parts);
        if ($count === 4) {
            return self::isCanonicalIpv4Octets($parts);
        }
        if ($count === 5 && ($parts[0] === 'ip' || substr($parts[0], -3) === '_ip')) {
            return self::isCanonicalIpv4Octets(array_slice($parts, 1));
        }

        return false;
    }

    private static function isMacAddress(string $s): bool
    {
        if (strlen($s) !== 17) {
            return false;
        }
        $sep = $s[2];
        if ($sep !== ':' && $sep !== '-') {
            return false;
        }
        for ($i = 0; $i < 17; $i++) {
            if (($i + 1) % 3 === 0) {
                if ($s[$i] !== $sep) {
                    return false;
                }
            } elseif (!self::isLowerHex($s[$i])) {
                return false;
            }
        }

        return true;
    }

    private static function isIpv6Like(string $s): bool
    {
        $slash = strpos($s, '/');
        if ($slash !== false) {
            $prefixLen = substr($s, $slash + 1);
            $plen = strlen($prefixLen);
            if ($plen < 1 || $plen > 3 || !self::isAllAsciiDigitsNonEmpty($prefixLen)) {
                return false;
            }
            $s = substr($s, 0, $slash);
        }
        if (substr_count($s, ':') < 2 || strpos($s, ':::') !== false) {
            return false;
        }
        $compressed = explode('::', $s);
        if (count($compressed) > 2) {
            return false;
        }
        if (count($compressed) === 1) {
            return self::validateIpv6Side($compressed[0], true) === 8;
        }
        $left = self::validateIpv6Side($compressed[0], false);
        $right = self::validateIpv6Side($compressed[1], true);

        return $left >= 0 && $right >= 0 && ($left + $right) < 8;
    }

    private static function validateIpv6Side(string $side, bool $allowTrailingIpv4): int
    {
        if ($side === '') {
            return 0;
        }
        $parts = explode(':', $side);
        $count = 0;
        $last = count($parts) - 1;
        foreach ($parts as $i => $p) {
            if ($i === $last && $allowTrailingIpv4 && strpos($p, '.') !== false) {
                if (!self::isCanonicalIpv4($p)) {
                    return -1;
                }
                $count += 2;
                continue;
            }
            $plen = strlen($p);
            if ($plen < 1 || $plen > 4 || preg_match('/\A[0-9a-f]+\z/', $p) !== 1) {
                return -1;
            }
            $count++;
        }

        return $count;
    }

    private static function isDigitHeavyIdentifier(string $s): bool
    {
        $digitRun = 0;
        $totalDigits = 0;
        $onlyDigitsAndSep = true;
        $onlyDigitsAndDot = true;
        $hasDot = false;
        $len = strlen($s);

        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            if ($c >= '0' && $c <= '9') {
                $digitRun++;
                $totalDigits++;
                if ($digitRun >= 10) {
                    return true;
                }
                continue;
            }
            $digitRun = 0;
            if ($c === '-' || $c === '_' || $c === '/' || $c === ':') {
                $onlyDigitsAndDot = false;
            } elseif ($c === '.') {
                $hasDot = true;
            } else {
                $onlyDigitsAndSep = false;
                $onlyDigitsAndDot = false;
            }
        }

        if ($onlyDigitsAndSep && $totalDigits >= 10) {
            if ($onlyDigitsAndDot && $hasDot && self::isAllowedFourPartVersion($s, $totalDigits)) {
                return false;
            }

            return true;
        }

        return false;
    }

    private static function isAllowedFourPartVersion(string $s, int $totalDigits): bool
    {
        if ($totalDigits > 12) {
            return false;
        }
        $groups = explode('.', $s);
        if (count($groups) !== 4) {
            return false;
        }
        foreach ($groups as $g) {
            if ($g === '') {
                return false;
            }
        }

        return strlen($groups[0]) <= 3 && strlen($groups[1]) <= 3;
    }

    private static function asciiTrim(string $s): string
    {
        $len = strlen($s);
        $start = 0;
        while ($start < $len && self::isAsciiWhitespace($s[$start])) {
            $start++;
        }
        $end = $len;
        while ($end > $start && self::isAsciiWhitespace($s[$end - 1])) {
            $end--;
        }

        return substr($s, $start, $end - $start);
    }

    private static function isAsciiWhitespace(string $c): bool
    {
        $ord = ord($c);

        return $ord === 32 || ($ord >= 9 && $ord <= 13);
    }

    private static function isLowerHex(string $c): bool
    {
        return ($c >= '0' && $c <= '9') || ($c >= 'a' && $c <= 'f');
    }

    private static function isAllAsciiDigitsNonEmpty(string $s): bool
    {
        return $s !== '' && preg_match('/\A[0-9]+\z/', $s) === 1;
    }
}
