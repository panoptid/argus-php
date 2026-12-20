<?php

/**
 * Regenerates the dial code tables from the Argus server source of truth.
 *
 * The Argus server derives the country of a phone number from its prefix with a table
 * kept in the Go file `phone_country.go` (package `signals`). The SDK must resolve
 * countries exactly the same way, so its table is generated, never edited by hand.
 *
 * Usage:
 *
 *     php tools/sync-dial-code-map.php /path/to/phone_country.go
 *
 * It rewrites the block between the "generated" markers in src/Phone/DialCodeMap.php
 * and tests/fixtures/dial_code_tables.json, which the test suite compares with each other.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$goFile = $argv[1] ?? '';
if ($goFile === '' || !is_file($goFile)) {
    fwrite(STDERR, "Usage: php tools/sync-dial-code-map.php /path/to/phone_country.go\n");
    exit(2);
}

$source = (string) file_get_contents($goFile);

/** Go variable name => [PHP constant name, key length, fixture key] */
$tables = [
    'e164TwoDigit' => ['TWO_DIGIT', 2, 'two_digit'],
    'e164ThreeDigit' => ['THREE_DIGIT', 3, 'three_digit'],
    'ukCrownDependency' => ['UK_CROWN_DEPENDENCY', 6, 'uk_crown_dependency'],
    'nanpNonUS' => ['NANP_NON_US', 4, 'nanp_non_us'],
];

$parsed = [];
foreach ($tables as $goName => [$constant, $keyLength, $fixtureKey]) {
    $pattern = '/^var ' . preg_quote($goName, '/') . ' = map\[string\]string\{(.*?)^\}/ms';
    if (preg_match($pattern, $source, $match) !== 1) {
        fwrite(STDERR, "Table {$goName} not found in {$goFile}\n");
        exit(1);
    }
    // Drop Go line comments so a commented-out entry is never imported.
    $body = (string) preg_replace('~//[^\n]*~', '', $match[1]);
    preg_match_all('/"([0-9]+)":\s*"([A-Z]{2})"/', $body, $pairs, PREG_SET_ORDER);
    if ($pairs === []) {
        fwrite(STDERR, "Table {$goName} is empty\n");
        exit(1);
    }

    $entries = [];
    foreach ($pairs as $pair) {
        if (strlen($pair[1]) !== $keyLength) {
            fwrite(STDERR, "Table {$goName}: prefix {$pair[1]} must have {$keyLength} digits\n");
            exit(1);
        }
        if (isset($entries[$pair[1]])) {
            fwrite(STDERR, "Table {$goName}: duplicate prefix {$pair[1]}\n");
            exit(1);
        }
        $entries[$pair[1]] = $pair[2];
    }
    ksort($entries, SORT_STRING);
    $parsed[$goName] = $entries;
}

$php = '';
$fixture = [];
foreach ($tables as $goName => [$constant, $keyLength, $fixtureKey]) {
    $entries = $parsed[$goName];
    $fixture[$fixtureKey] = $entries;

    $php .= "    /**\n     * @var array<int, string>\n     */\n";
    $php .= "    public const {$constant} = [\n";
    $line = [];
    foreach ($entries as $prefix => $iso) {
        $line[] = "'{$prefix}' => '{$iso}'";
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
$class = (string) file_get_contents($classFile);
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
file_put_contents($fixtureFile, $json . "\n");

$total = 0;
foreach ($parsed as $entries) {
    $total += count($entries);
}
fwrite(STDOUT, "Synced {$total} prefixes into src/Phone/DialCodeMap.php and tests/fixtures/dial_code_tables.json\n");
