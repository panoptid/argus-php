<?php

/**
 * Regenerates the dial code tables from the canonical Argus API dial-code fixture.
 *
 * The Argus server and every official SDK derive the country of a phone number from
 * its E.164 calling prefix using the same tables defined in `dial_codes.json`. The SDK
 * tables are generated from that JSON fixture and must not be edited by hand.
 *
 * Usage:
 *
 *     php tools/sync-dial-code-map.php /path/to/dial_codes.json
 *
 * It rewrites the block between the "generated" markers in src/Phone/DialCodeMap.php
 * and tests/fixtures/dial_code_tables.json, which the test suite compares with each other.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$jsonFile = $argv[1] ?? '';
if ($jsonFile === '' || !is_file($jsonFile)) {
    fwrite(STDERR, "Usage: php tools/sync-dial-code-map.php /path/to/dial_codes.json\n");
    exit(2);
}

$raw = file_get_contents($jsonFile);
if (!is_string($raw)) {
    fwrite(STDERR, "Failed to read {$jsonFile}\n");
    exit(1);
}

$decoded = json_decode($raw, true);
if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
    fwrite(STDERR, "Invalid JSON in {$jsonFile}: " . json_last_error_msg() . "\n");
    exit(1);
}

/** Fixture JSON key => [PHP constant name, key length] */
$tables = [
    'two_digit' => ['TWO_DIGIT', 2],
    'three_digit' => ['THREE_DIGIT', 3],
    'uk_crown_dependency' => ['UK_CROWN_DEPENDENCY', 6],
    'nanp_non_us' => ['NANP_NON_US', 4],
];

$parsed = [];
foreach ($tables as $fixtureKey => [$constant, $keyLength]) {
    $rawTable = $decoded[$fixtureKey] ?? null;
    if (!is_array($rawTable) || $rawTable === []) {
        fwrite(STDERR, "Table {$fixtureKey} is missing or empty in {$jsonFile}\n");
        exit(1);
    }

    $entries = [];
    foreach ($rawTable as $prefix => $iso) {
        $key = (string) $prefix;
        if (preg_match('/\A[1-9][0-9]{' . ($keyLength - 1) . '}\z/', $key) !== 1) {
            fwrite(STDERR, "Table {$fixtureKey}: prefix {$key} must have {$keyLength} digits without a leading zero\n");
            exit(1);
        }
        if (!is_string($iso) || preg_match('/\A[A-Z]{2}\z/', $iso) !== 1) {
            fwrite(STDERR, "Table {$fixtureKey}: prefix {$key} must map to a two-letter uppercase ISO country code\n");
            exit(1);
        }
        if (isset($entries[$key])) {
            fwrite(STDERR, "Table {$fixtureKey}: duplicate prefix {$key}\n");
            exit(1);
        }
        $entries[$key] = $iso;
    }
    ksort($entries, SORT_STRING);
    $parsed[$fixtureKey] = $entries;
}

$php = '';
$fixture = [];
foreach ($tables as $fixtureKey => [$constant, $keyLength]) {
    $entries = $parsed[$fixtureKey];
    $fixture[$fixtureKey] = $entries;

    $php .= "    /**\n     * @var array<int, string>\n     */\n";
    $php .= "    public const {$constant} = [\n";
    $line = [];
    foreach ($entries as $prefix => $iso) {
        $prefixStr = (string) $prefix;
        $line[] = "'{$prefixStr}' => '{$iso}'";
        if (count($line) === 6) {
            $php .= '        ' . implode(', ', $line) . ",\n";
            $line = [];
        }
    }
    if ($line !== []) {
        $php .= '        ' . implode(', ', $line) . ",\n";
    }
    $php .= "    ];\n\n";
}
$php = rtrim($php, "\n") . "\n";

$root = dirname(__DIR__);
$classFile = $root . '/src/Phone/DialCodeMap.php';
$class = file_get_contents($classFile);
if (!is_string($class)) {
    fwrite(STDERR, "Failed to read {$classFile}\n");
    exit(1);
}
$begin = "    // <generated:tables>\n";
$end = "    // </generated:tables>\n";
$from = strpos($class, $begin);
$to = strpos($class, $end);
if ($from === false || $to === false || $to < $from) {
    fwrite(STDERR, "Generated markers not found in {$classFile}\n");
    exit(1);
}
$class = substr($class, 0, $from + strlen($begin)) . $php . substr($class, $to);
file_put_contents($classFile, $class);

$fixtureFile = $root . '/tests/fixtures/dial_code_tables.json';
$json = json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_FORCE_OBJECT);
if (!is_string($json)) {
    fwrite(STDERR, "Failed to encode {$fixtureFile}\n");
    exit(1);
}
file_put_contents($fixtureFile, $json . "\n");

$total = 0;
foreach ($parsed as $entries) {
    $total += count($entries);
}
fwrite(STDOUT, "Synced {$total} prefixes into src/Phone/DialCodeMap.php and tests/fixtures/dial_code_tables.json\n");
