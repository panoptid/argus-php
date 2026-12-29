<?php

declare(strict_types=1);

namespace Panoptid\Argus\Doctor;

use Panoptid\Argus\CircuitBreaker\ApcuStateStore;
use Panoptid\Argus\Client;
use Panoptid\Argus\Config;
use Panoptid\Argus\Crypto\EntityHasher;
use Panoptid\Argus\Transport\CurlTransport;
use Panoptid\Argus\Transport\Response;
use Panoptid\Argus\Transport\TransportInterface;

/**
 * Preflight checks behind the `argus-doctor` command.
 *
 * It answers the questions that otherwise surface in production as silent fail-open:
 * can this host reach Argus, how long does a cold request take from here and which
 * timeouts follow from that, is the API key accepted, does hashing produce the
 * documented value, and is the clock close enough to the server clock.
 *
 * @internal The command line is the supported interface; this class may change.
 */
final class Doctor
{
    public const OK = 'ok';
    public const INFO = 'info';
    public const WARN = 'warn';
    public const FAIL = 'fail';

    public const JSON_SCHEMA_VERSION = 2;
    public const SDK_NAME = 'argus-php';

    /**
     * Golden vector of the hashing specification (see the README).
     */
    public const VECTOR_SECRET = 'argus-php-golden-test-secret';
    public const VECTOR_PHONE = '+6281200000123';
    public const VECTOR_HASH = 'v1:923fb98cfaf77595120b6d2b1fe09e6f1c58c322e5036ff330a9b3cb00fdd895';

    /**
     * Read-only route used for every network check. It writes nothing on the server.
     */
    public const PROBE_PATH = '/v1/netintel/8.8.8.8';

    /**
     * Argus rejects an evaluation whose timestamp is further than this from its clock.
     */
    public const MAX_CLOCK_SKEW_SECONDS = 300;

    private const PROBE_CONNECT_TIMEOUT_MS = 5000;
    private const PROBE_TIMEOUT_MS = 8000;

    /**
     * @var callable
     */
    private $transportFactory;

    /**
     * @var callable
     */
    private $clock;

    /**
     * @var callable
     */
    private $sleeper;

    /**
     * @param callable|null $transportFactory `function (): TransportInterface`, one cold transport per call.
     * @param callable|null $clock `function (): int`, current Unix time.
     * @param callable|null $sleeper `function (int $milliseconds): void`, pause between probes.
     */
    public function __construct(?callable $transportFactory = null, ?callable $clock = null, ?callable $sleeper = null)
    {
        $this->transportFactory = $transportFactory ?? static function (): TransportInterface {
            return new CurlTransport(false);
        };
        $this->clock = $clock ?? static function (): int {
            return time();
        };
        $this->sleeper = $sleeper ?? static function (int $milliseconds): void {
            usleep($milliseconds * 1000);
        };
    }

    /**
     * Runs every check.
     *
     * @param array<string, mixed> $options baseUrl, apiKey, hmacSecret, hmacKeyVersion,
     *                                      samples (int, 3..100) and network (bool).
     *
     * @return array{
     *     version: string,
     *     baseUrl: string,
     *     checks: list<array{id: string, status: string, message: string}>,
     *     latencyMs: array{cold_connect_p95: int, cold_total_p95: int}|null,
     *     recommendation: array{connectTimeoutMs: int, timeoutMs: int, eventsTimeoutMs: int}|null,
     *     ok: bool
     * }
     */
    public function run(
        #[\SensitiveParameter]
        array $options = []
    ): array {
        $baseUrl = is_string($options['baseUrl'] ?? null) && $options['baseUrl'] !== ''
            ? $options['baseUrl']
            : Config::DEFAULT_BASE_URL;
        $apiKey = is_string($options['apiKey'] ?? null) ? trim($options['apiKey']) : '';
        $hmacSecret = is_string($options['hmacSecret'] ?? null) ? $options['hmacSecret'] : '';
        $keyVersion = is_string($options['hmacKeyVersion'] ?? null) && $options['hmacKeyVersion'] !== ''
            ? $options['hmacKeyVersion']
            : 'v1';
        $samples = is_int($options['samples'] ?? null) ? max(3, min($options['samples'], 100)) : 20;
        $network = ($options['network'] ?? true) !== false;

        $checks = [];
        $latencyMs = null;
        $recommendation = null;

        $checks[] = $this->checkPhp();
        foreach ($this->checkCurl() as $check) {
            $checks[] = $check;
        }
        $checks[] = $this->checkBreakerStore();
        foreach ($this->checkHmac($hmacSecret, $keyVersion) as $check) {
            $checks[] = $check;
        }

        $secrets = [];
        if ($apiKey !== '') {
            $secrets[] = $apiKey;
        }
        if ($hmacSecret !== '') {
            $secrets[] = $hmacSecret;
        }

        // Validate the endpoint with the real rules, without requiring real credentials.
        $normalizedBaseUrl = null;
        $displayBaseUrl = self::redactUrl($baseUrl, $secrets);
        try {
            $config = new Config(
                $apiKey !== '' ? $apiKey : 'doctor-placeholder-key',
                'doctor-placeholder-secret',
                ['baseUrl' => $baseUrl]
            );
            $normalizedBaseUrl = $config->getBaseUrl();
            $displayBaseUrl = self::redactUrl($normalizedBaseUrl, $secrets);
            $checks[] = self::check('config', self::OK, 'Endpoint ' . $displayBaseUrl . ' is acceptable.');
        } catch (\Throwable $e) {
            // Configuration messages never quote the URL; the report shows it redacted.
            $checks[] = self::check('config', self::FAIL, $e->getMessage());
        }

        if (!$network) {
            $checks[] = self::check('network', self::INFO, 'Network checks skipped (--no-network).');
        } elseif ($normalizedBaseUrl !== null && extension_loaded('curl')) {
            $probe = $this->probe($normalizedBaseUrl, $displayBaseUrl, $apiKey, $samples, $secrets);
            foreach ($probe['checks'] as $check) {
                $checks[] = $check;
            }
            $latencyMs = $probe['latencyMs'];
            $recommendation = $probe['recommendation'];
        }

        $ok = true;
        foreach ($checks as $check) {
            if ($check['status'] === self::FAIL) {
                $ok = false;
            }
        }

        return [
            'version' => Client::VERSION,
            'baseUrl' => $displayBaseUrl,
            'checks' => $checks,
            'latencyMs' => $latencyMs,
            'recommendation' => $recommendation,
            'ok' => $ok,
        ];
    }

    /**
     * Derives timeouts from cold-connection measurements, in milliseconds.
     *
     * Each value is 1.5 times the 95th percentile, rounded up to 100 ms and never below
     * the SDK default. The events timeout is at least twice the evaluation timeout: an
     * outcome that times out while its evaluation succeeded looks like an OTP that was
     * never verified, which distorts conversion-based rules.
     *
     * @param list<float> $tlsConnectMs Time until TLS is established, per sample.
     * @param list<float> $totalMs Total request time, per sample.
     *
     * @return array{connectTimeoutMs: int, timeoutMs: int, eventsTimeoutMs: int}
     */
    public static function recommendTimeouts(array $tlsConnectMs, array $totalMs): array
    {
        $connect = max(
            Config::DEFAULT_CONNECT_TIMEOUT_MS,
            self::ceilTo(1.5 * self::percentile($tlsConnectMs, 95.0), 100)
        );
        $connect = min($connect, Config::MAX_TIMEOUT_MS);

        $timeout = max(
            Config::DEFAULT_TIMEOUT_MS,
            self::ceilTo(1.5 * self::percentile($totalMs, 95.0), 100),
            $connect + 200
        );
        $timeout = min($timeout, Config::MAX_TIMEOUT_MS);

        $events = min(max(Config::DEFAULT_EVENTS_TIMEOUT_MS, 2 * $timeout), Config::MAX_TIMEOUT_MS);

        return [
            'connectTimeoutMs' => min($connect, $timeout),
            'timeoutMs' => $timeout,
            'eventsTimeoutMs' => $events,
        ];
    }

    /**
     * Nearest-rank percentile; 0.0 for an empty list.
     *
     * @param list<float> $values
     */
    public static function percentile(array $values, float $percent): float
    {
        $count = count($values);
        if ($count === 0) {
            return 0.0;
        }
        sort($values);
        $rank = (int) ceil(($percent / 100.0) * $count);
        $index = max(0, min($count - 1, $rank - 1));

        return (float) $values[$index];
    }

    /**
     * Classifies the difference between the local clock and the server clock.
     *
     * @return array{0: string, 1: string} Status and message.
     */
    public static function assessClockSkew(int $skewSeconds): array
    {
        $absolute = abs($skewSeconds);
        $direction = $skewSeconds >= 0 ? 'ahead of' : 'behind';
        $text = sprintf('This host is %d s %s the Argus server clock.', $absolute, $direction);

        if ($absolute > self::MAX_CLOCK_SKEW_SECONDS) {
            return [
                self::FAIL,
                $text . ' Evaluations are rejected beyond 5 minutes (422 out_of_range), which shows up as'
                . ' silent fail-open. Synchronise the clock (NTP).',
            ];
        }
        if ($absolute > 120) {
            return [self::WARN, $text . ' The limit is 5 minutes: synchronise the clock (NTP) before it drifts further.'];
        }

        return [self::OK, $text . ' The limit is 5 minutes.'];
    }

    /**
     * Makes a URL safe to display: credentials ("user:password@"), the query string,
     * the fragment, configured secrets and Argus tokens are redacted, C1/Bidi controls
     * are stripped, C0 control characters are percent-encoded, and the result is cut to
     * 200 bytes.
     *
     * @param list<string> $secrets
     */
    public static function redactUrl(
        string $url,
        #[\SensitiveParameter]
        array $secrets = []
    ): string {
        // Strip C1 CSI sequences, C1 control characters and Bidi / Format (Cf) overrides
        // (byte-level first so invalid UTF-8 never drops the rest of the URL).
        $url = (string) preg_replace(
            '/\xC2\x9B[0-9;]+m|\xC2[\x80-\x9F]|\xE2\x80[\x8E\x8F\xAA-\xAE]|\xE2\x81[\xA6-\xA9]|\xD8\x9C/',
            '',
            $url
        );
        if (preg_match('//u', $url) !== 1) {
            $url = (string) preg_replace('/\x9B[0-9;]+m|[\x80-\x9F]/', '', $url);
        }
        $unicodeCleaned = preg_replace('/[\p{Cf}\x{80}-\x{9F}]/u', '', $url);
        if (is_string($unicodeCleaned)) {
            $url = $unicodeCleaned;
        }
        $url = (string) preg_replace_callback(
            '/[\x00-\x1F\x7F]/',
            static function (array $match): string {
                return sprintf('%%%02X', ord($match[0]));
            },
            $url
        );
        $url = (string) preg_replace('#\A((?:[A-Za-z][A-Za-z0-9+.\-]*:)?//)?[^/?\#]*@#', '$1[REDACTED]@', $url);
        $url = (string) preg_replace('/[?#].*\z/s', '?[REDACTED]', $url);
        // A URL may carry a secret verbatim or percent-encoded.
        $url = self::maskConfiguredSecrets($url, self::expandUrlSecrets($secrets));
        $url = (string) preg_replace('/arg_[A-Za-z0-9_\-]{6,}/', '[REDACTED_KEY]', $url);

        return strlen($url) > 200 ? substr($url, 0, 200) . '...' : $url;
    }

    /**
     * Sanitizes untrusted transport, server or CLI text before printing it to a terminal:
     * masks configured secrets, Bearer tokens and Argus keys, strips ANSI escape sequences,
     * C0/C1 control characters and Unicode Bidi/Format characters, and bounds length.
     *
     * @param list<string> $secrets
     */
    public static function sanitizeText(
        string $text,
        #[\SensitiveParameter]
        array $secrets = [],
        int $maxBytes = 200
    ): string {
        $escapePatterns = [
            '/\x1B\][^\x07\x1B]*(?:\x07|\x1B\x5C)/',
            '/(?:\x1B\[|\xC2\x9B)[0-9;]+m/',
            '/\x1B[\x40-\x5F]/',
        ];
        foreach ($escapePatterns as $pattern) {
            $replaced = preg_replace($pattern, '', $text);
            if (is_string($replaced)) {
                $text = $replaced;
            }
        }

        $text = str_replace(["\r", "\n", "\t"], ' ', $text);
        $text = (string) preg_replace(
            '/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]|\xE2\x80[\x8E\x8F\xAA-\xAE]|\xE2\x81[\xA6-\xA9]|\xD8\x9C/',
            '',
            $text
        );
        if (preg_match('//u', $text) !== 1) {
            $text = (string) preg_replace('/\x9B[0-9;]+m|[\x80-\x9F]/', '', $text);
        }
        $unicodeCleaned = preg_replace('/[\p{Cf}\x{80}-\x{9F}]/u', '', $text);
        if (is_string($unicodeCleaned)) {
            $text = $unicodeCleaned;
        }

        $text = self::maskConfiguredSecrets($text, $secrets);

        $secretPatterns = [
            '/\bBearer\s+[^\s"\',;]+/i' => 'Bearer [REDACTED]',
            '/arg_[A-Za-z0-9_\-]{6,}/' => '[REDACTED_KEY]',
        ];
        foreach ($secretPatterns as $pattern => $replacement) {
            $replaced = preg_replace($pattern, $replacement, $text);
            if (is_string($replaced)) {
                $text = $replaced;
            }
        }

        return strlen($text) > $maxBytes ? substr($text, 0, $maxBytes) . '...' : $text;
    }

    /**
     * @param list<string> $secrets
     */
    private static function maskConfiguredSecrets(
        string $text,
        #[\SensitiveParameter]
        array $secrets
    ): string {
        $masked = [];
        foreach ($secrets as $secret) {
            if (is_string($secret) && strlen($secret) >= 6 && !in_array($secret, $masked, true)) {
                $masked[] = $secret;
            }
        }
        if ($masked === []) {
            return $text;
        }
        usort($masked, static function (string $a, string $b): int {
            return strlen($b) <=> strlen($a);
        });

        return str_replace($masked, '[REDACTED]', $text);
    }

    /**
     * Expands configured secrets to include their RFC 3986 percent-encoded forms
     * (both uppercase and lowercase hex) so secrets carried in a URL are still masked.
     *
     * @param list<string> $secrets
     *
     * @return list<string>
     */
    private static function expandUrlSecrets(
        #[\SensitiveParameter]
        array $secrets
    ): array {
        $valid = [];
        foreach ($secrets as $secret) {
            if (is_string($secret) && strlen($secret) >= 6) {
                $valid[] = $secret;
            }
        }
        if ($valid === []) {
            return [];
        }

        $encoded = array_map('rawurlencode', $valid);
        $lowerEncoded = array_map(
            static function (string $value): string {
                return (string) preg_replace_callback(
                    '/%[0-9A-F]{2}/',
                    static function (array $match): string {
                        return strtolower($match[0]);
                    },
                    $value
                );
            },
            $encoded
        );

        return array_merge($valid, $encoded, $lowerEncoded);
    }

    /**
     * Strips option values after "=" and only echoes clean option names (--name or -x);
     * anything else (such as -kSecret, --api-key:Secret or a bare positional secret) is
     * replaced by its argument position so a secret passed on the command line never leaks.
     */
    public static function sanitizeCliArgument(string $argument, ?int $position = null): string
    {
        $eq = strpos($argument, '=');
        if ($eq !== false) {
            $argument = $eq > 0 ? substr($argument, 0, $eq) : '';
        }

        $cleaned = self::sanitizeText($argument, [], 64);
        if (preg_match('/\A--[A-Za-z][A-Za-z0-9-]{0,61}\z/', $cleaned) === 1
            || preg_match('/\A-[A-Za-z]\z/', $cleaned) === 1
        ) {
            return $cleaned;
        }

        return $position !== null ? sprintf('argument #%d', $position) : '[redacted argument]';
    }

    /**
     * Encodes a report for --json using the canonical cross-SDK schema v2.
     *
     * Invalid UTF-8 (in an endpoint given on the command line) is replaced by U+FFFD
     * instead of making the whole report unencodable.
     *
     * @param array<string, mixed> $report
     *
     * @return string|null Null when the report cannot be encoded.
     */
    public static function toJson(array $report): ?string
    {
        $version = $report['version'] ?? null;
        $baseUrl = $report['baseUrl'] ?? ($report['base_url'] ?? null);
        $checks = $report['checks'] ?? null;

        $payload = [
            'schema_version' => self::JSON_SCHEMA_VERSION,
            'sdk' => self::SDK_NAME,
            'version' => is_string($version) ? $version : Client::VERSION,
            'base_url' => is_string($baseUrl) ? $baseUrl : '',
            'ok' => ($report['ok'] ?? false) === true,
            'checks' => is_array($checks) ? array_values($checks) : [],
        ];

        $latency = $report['latencyMs'] ?? null;
        if (is_array($latency)) {
            $connectP95 = $latency['cold_connect_p95'] ?? null;
            $totalP95 = $latency['cold_total_p95'] ?? null;
            if (is_numeric($connectP95) && is_numeric($totalP95)) {
                $payload['latency_ms'] = [
                    'cold_connect_p95' => (int) round((float) $connectP95),
                    'cold_total_p95' => (int) round((float) $totalP95),
                ];
            }
        }

        $recommendation = $report['recommendation'] ?? null;
        if (is_array($recommendation)) {
            $connectTimeout = $recommendation['connectTimeoutMs'] ?? null;
            $evalTimeout = $recommendation['timeoutMs'] ?? null;
            $eventsTimeout = $recommendation['eventsTimeoutMs'] ?? null;
            if (is_numeric($connectTimeout) && is_numeric($evalTimeout) && is_numeric($eventsTimeout)) {
                $payload['recommended_timeouts_ms'] = [
                    'connect_timeout' => (int) $connectTimeout,
                    'eval_timeout' => (int) $evalTimeout,
                    'events_timeout' => (int) $eventsTimeout,
                ];
            }
        }

        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        return is_string($json) ? $json : null;
    }

    /**
     * Renders a report for a terminal.
     *
     * @param array{
     *     version: string,
     *     baseUrl: string,
     *     checks: list<array{id: string, status: string, message: string}>,
     *     latencyMs?: array{cold_connect_p95: int, cold_total_p95: int}|null,
     *     recommendation: array{connectTimeoutMs: int, timeoutMs: int, eventsTimeoutMs: int}|null,
     *     ok: bool
     * } $report
     */
    public static function render(array $report): string
    {
        $labels = [self::OK => '[ OK ]', self::INFO => '[INFO]', self::WARN => '[WARN]', self::FAIL => '[FAIL]'];
        $lines = [];
        $lines[] = 'PanoptID Argus doctor (panoptid/argus-php ' . $report['version'] . ')';
        $lines[] = 'Endpoint: ' . $report['baseUrl'];
        $lines[] = '';

        $warnings = 0;
        $failures = 0;
        foreach ($report['checks'] as $check) {
            if ($check['status'] === self::WARN) {
                $warnings++;
            } elseif ($check['status'] === self::FAIL) {
                $failures++;
            }
            $lines[] = sprintf(
                '%s %-11s %s',
                $labels[$check['status']] ?? '[ ?? ]',
                $check['id'],
                $check['message']
            );
        }

        if ($report['recommendation'] !== null) {
            $lines[] = '';
            $lines[] = 'Recommended timeouts for this host:';
            $lines[] = '  connectTimeoutMs = ' . $report['recommendation']['connectTimeoutMs'];
            $lines[] = '  timeoutMs        = ' . $report['recommendation']['timeoutMs'];
            $lines[] = '  eventsTimeoutMs  = ' . $report['recommendation']['eventsTimeoutMs'];
        }

        $lines[] = '';
        $lines[] = sprintf(
            'Result: %s (%d failure(s), %d warning(s))',
            $report['ok'] ? 'OK' : 'FAILED',
            $failures,
            $warnings
        );

        return implode("\n", $lines) . "\n";
    }

    /**
     * @return array{id: string, status: string, message: string}
     */
    private function checkPhp(): array
    {
        $message = sprintf('PHP %s (%s)', PHP_VERSION, PHP_SAPI);
        if (PHP_VERSION_ID < 70400) {
            return self::check('php', self::FAIL, $message . ': PHP 7.4 or later is required.');
        }

        return self::check('php', self::OK, $message);
    }

    /**
     * @return list<array{id: string, status: string, message: string}>
     */
    private function checkCurl(): array
    {
        $checks = [];
        $missing = [];
        foreach (['curl', 'json'] as $extension) {
            if (!extension_loaded($extension)) {
                $missing[] = 'ext-' . $extension;
            }
        }
        if ($missing !== []) {
            $checks[] = self::check('extensions', self::FAIL, 'Missing PHP extension(s): ' . implode(', ', $missing) . '.');

            return $checks;
        }

        $version = curl_version();
        $curlVersion = is_array($version) && is_string($version['version'] ?? null) ? $version['version'] : 'unknown';
        $sslVersion = is_array($version) && is_string($version['ssl_version'] ?? null) ? $version['ssl_version'] : '';
        $features = is_array($version) && is_int($version['features'] ?? null) ? $version['features'] : 0;

        if ($sslVersion === '') {
            $checks[] = self::check('extensions', self::FAIL, sprintf('curl %s is built without TLS support.', $curlVersion));

            return $checks;
        }
        $checks[] = self::check('extensions', self::OK, sprintf('ext-curl (libcurl %s, %s), ext-json', $curlVersion, $sslVersion));
        $checks[] = self::assessResolver(
            $features,
            is_array($version) && is_string($version['ares'] ?? null) ? $version['ares'] : ''
        );

        $tls13 = defined('CURL_SSLVERSION_TLSv1_3') && version_compare($curlVersion, '7.52.0', '>=');
        $http2 = defined('CURL_VERSION_HTTP2') && ($features & CURL_VERSION_HTTP2) !== 0;
        if (!defined('CURL_SSLVERSION_TLSv1_2')) {
            $checks[] = self::check('tls', self::FAIL, 'This libcurl cannot require TLS 1.2. Upgrade libcurl.');
        } else {
            $checks[] = self::check(
                'tls',
                $tls13 ? self::OK : self::WARN,
                sprintf(
                    'TLS 1.2 minimum enforced; TLS 1.3 %s; HTTP/2 %s.',
                    $tls13 ? 'supported' : 'not supported by this libcurl (one extra round trip per cold connection)',
                    $http2 ? 'supported' : 'not supported'
                )
            );
        }

        if (CurlTransport::supportsPersistentShare()) {
            $checks[] = self::check(
                'keep-alive',
                self::OK,
                'Persistent cURL share handles available: connections survive between PHP-FPM requests.'
            );
        } else {
            $checks[] = self::check(
                'keep-alive',
                self::INFO,
                'PHP older than 8.5: every PHP-FPM request opens a new TCP and TLS connection.'
                . ' The timeouts below account for that.'
            );
        }

        return $checks;
    }

    /**
     * Reports how libcurl resolves host names, which decides whether DNS is bounded by
     * connectTimeoutMs.
     *
     * The SDK sets CURLOPT_NOSIGNAL, as any multi-threaded or PHP-FPM program must. With
     * the asynchronous resolvers (threaded or c-ares) the connect timeout then still
     * covers name resolution; with the synchronous one it does not, and a resolver that
     * does not answer blocks the call for as long as /etc/resolv.conf allows.
     *
     * @param int $features The "features" bit mask of curl_version().
     * @param string $aresVersion The "ares" entry of curl_version(), empty without c-ares.
     *
     * @return array{id: string, status: string, message: string}
     */
    public static function assessResolver(int $features, string $aresVersion): array
    {
        $async = defined('CURL_VERSION_ASYNCHDNS') && ($features & CURL_VERSION_ASYNCHDNS) !== 0;
        if (!$async) {
            return self::check(
                'dns',
                self::WARN,
                'libcurl resolves host names synchronously: connectTimeoutMs does not bound DNS, so an'
                . ' unresponsive resolver blocks the call. Use a libcurl built with the threaded resolver'
                . ' or c-ares, and keep "options timeout:1 attempts:2" in /etc/resolv.conf.'
            );
        }
        $flavor = $aresVersion !== '' ? 'c-ares ' . $aresVersion : 'threaded resolver';

        return self::check(
            'dns',
            self::OK,
            sprintf(
                'Asynchronous DNS (%s): connectTimeoutMs bounds name resolution. A lost DNS packet still'
                . ' fails that call open, because the resolver waits for the timeout of /etc/resolv.conf'
                . ' (5 s by default) before it retries: keep "options timeout:1 attempts:2" there.',
                $flavor
            )
        );
    }

    /**
     * @return array{id: string, status: string, message: string}
     */
    private function checkBreakerStore(): array
    {
        if (ApcuStateStore::isAvailable()) {
            return self::check('breaker', self::OK, 'APCu is enabled: circuit breaker state is shared between requests.');
        }

        return self::check(
            'breaker',
            self::INFO,
            'APCu is not enabled for this SAPI (' . PHP_SAPI . '). Under PHP-FPM, pass a PSR-16 or framework'
            . ' cache to the client so that circuit breaker state survives between requests.'
        );
    }

    /**
     * @return list<array{id: string, status: string, message: string}>
     */
    private function checkHmac(
        #[\SensitiveParameter]
        string $hmacSecret,
        string $keyVersion
    ): array {
        $checks = [];
        try {
            $actual = (new EntityHasher(self::VECTOR_SECRET, 'v1'))->hashPhone(self::VECTOR_PHONE);
            $checks[] = hash_equals(self::VECTOR_HASH, $actual)
                ? self::check('hmac', self::OK, 'HMAC-SHA256 test vector matches the specification.')
                : self::check('hmac', self::FAIL, 'HMAC-SHA256 test vector does not match: hashing is broken on this host.');
        } catch (\Throwable $e) {
            $checks[] = self::check('hmac', self::FAIL, 'HMAC-SHA256 test vector could not be computed.');
        }

        if ($hmacSecret === '') {
            $checks[] = self::check('hmac-secret', self::INFO, 'ARGUS_HMAC_SECRET is not set: secret checks skipped.');
        } elseif (!EntityHasher::isValidKeyVersion($keyVersion)) {
            $checks[] = self::check('hmac-secret', self::FAIL, 'ARGUS_HMAC_KEY_VERSION must match ^v[1-9][0-9]*$.');
        } elseif (strlen($hmacSecret) < 32) {
            $checks[] = self::check(
                'hmac-secret',
                self::WARN,
                sprintf('ARGUS_HMAC_SECRET is only %d bytes long. Use at least 32 random bytes (openssl rand -hex 32).', strlen($hmacSecret))
            );
        } else {
            $checks[] = self::check(
                'hmac-secret',
                self::OK,
                sprintf('ARGUS_HMAC_SECRET is set (%d bytes), key version %s.', strlen($hmacSecret), $keyVersion)
            );
        }

        return $checks;
    }

    /**
     * Measures cold requests and checks the API key and the clock on the way.
     *
     * @param list<string> $secrets
     *
     * @return array{
     *     checks: list<array{id: string, status: string, message: string}>,
     *     latencyMs: array{cold_connect_p95: int, cold_total_p95: int}|null,
     *     recommendation: array{connectTimeoutMs: int, timeoutMs: int, eventsTimeoutMs: int}|null
     * }
     */
    private function probe(
        string $baseUrl,
        string $displayBaseUrl,
        #[\SensitiveParameter]
        string $apiKey,
        int $samples,
        #[\SensitiveParameter]
        array $secrets = []
    ): array {
        $headers = ['Accept' => 'application/json'];
        if ($apiKey !== '') {
            $headers['Authorization'] = 'Bearer ' . $apiKey;
            if (!in_array($apiKey, $secrets, true)) {
                $secrets[] = $apiKey;
            }
        }
        $errorSecrets = self::expandUrlSecrets($secrets);

        $tlsConnect = [];
        $tcpRoundTrip = [];
        $total = [];
        $statuses = [];
        $errors = [];
        $skew = null;

        for ($i = 0; $i < $samples; $i++) {
            if ($i > 0) {
                ($this->sleeper)(150);
            }
            try {
                $transport = ($this->transportFactory)();
                $response = $transport instanceof TransportInterface
                    ? $transport->request(
                        'GET',
                        $baseUrl . self::PROBE_PATH,
                        $headers,
                        null,
                        self::PROBE_CONNECT_TIMEOUT_MS,
                        self::PROBE_TIMEOUT_MS
                    )
                    : Response::transportError('transport factory returned no transport');
            } catch (\Throwable $e) {
                $response = Response::transportError('transport exception: ' . get_class($e));
            }

            if ($response->isTransportError()) {
                $errors[] = self::sanitizeText($response->getError(), $errorSecrets);
                continue;
            }

            $statuses[] = $response->getStatusCode();
            $timings = $response->getTimings();
            $totalMs = (float) ($timings['total_ms'] ?? 0.0);
            $connectMs = (float) ($timings['connect_ms'] ?? 0.0);
            $appConnectMs = (float) ($timings['appconnect_ms'] ?? 0.0);
            $nameLookupMs = (float) ($timings['namelookup_ms'] ?? 0.0);

            if ($totalMs > 0.0) {
                $total[] = $totalMs;
                // Over plain HTTP (loopback) there is no TLS phase: fall back to the TCP connect time.
                $tlsConnect[] = $appConnectMs > 0.0 ? $appConnectMs : $connectMs;
                if ($connectMs > 0.0) {
                    $tcpRoundTrip[] = max(0.0, $connectMs - $nameLookupMs);
                }
            }

            $date = $response->getHeader('Date');
            if ($date !== null) {
                $serverTime = self::parseHttpDate($date);
                if ($serverTime !== null) {
                    $skew = (int) ($this->clock)() - $serverTime;
                }
            }
        }

        $checks = [];
        if ($statuses === []) {
            $reason = $errors !== [] ? $errors[count($errors) - 1] : 'no response';
            $checks[] = self::check(
                'reachability',
                self::FAIL,
                sprintf('No HTTP response from %s in %d attempt(s): %s', $displayBaseUrl, $samples, $reason)
            );

            return ['checks' => $checks, 'latencyMs' => null, 'recommendation' => null];
        }

        $failed = count($errors);
        $checks[] = self::check(
            'reachability',
            $failed === 0 ? self::OK : self::WARN,
            sprintf(
                '%d of %d cold request(s) answered%s.',
                count($statuses),
                $samples,
                $failed === 0 ? '' : sprintf('; %d failed (last error: %s)', $failed, $errors[$failed - 1])
            )
        );

        $latencyMs = null;
        $recommendation = null;
        if ($total !== []) {
            $connectP95 = self::percentile($tlsConnect, 95.0);
            $totalP95 = self::percentile($total, 95.0);
            $latencyMs = [
                'cold_connect_p95' => (int) round($connectP95),
                'cold_total_p95' => (int) round($totalP95),
            ];
            $checks[] = self::check(
                'latency',
                self::INFO,
                sprintf(
                    'Cold request: connect+TLS p50 %.0f ms, p95 %.0f ms; total p50 %.0f ms, p95 %.0f ms; network round trip ~%.0f ms.',
                    self::percentile($tlsConnect, 50.0),
                    $connectP95,
                    self::percentile($total, 50.0),
                    $totalP95,
                    self::percentile($tcpRoundTrip, 50.0)
                )
            );
            $recommendation = self::recommendTimeouts($tlsConnect, $total);
        } else {
            $checks[] = self::check('latency', self::WARN, 'The transport reported no timings; no timeout recommendation.');
        }

        $checks[] = $this->assessApiKey($apiKey !== '', $statuses);

        if ($skew === null) {
            $checks[] = self::check('clock', self::WARN, 'The server sent no usable Date header: clock skew not checked.');
        } else {
            [$status, $message] = self::assessClockSkew($skew);
            $checks[] = self::check('clock', $status, $message);
        }

        return ['checks' => $checks, 'latencyMs' => $latencyMs, 'recommendation' => $recommendation];
    }

    /**
     * Parses an HTTP Date header (RFC 7231 IMF-fixdate, RFC 2822, RFC 850 or asctime)
     * into a Unix timestamp without emitting PHP warnings or accepting relative dates.
     */
    private static function parseHttpDate(string $value): ?int
    {
        $value = trim($value);
        if ($value === '' || strlen($value) > 64 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return null;
        }

        $utc = new \DateTimeZone('UTC');
        $formats = [
            '!D, d M Y H:i:s \G\M\T' => true,
            '!D, d M Y H:i:s O' => true,
            '!D, j M Y H:i:s T' => true,
            '!D, j M Y H:i:s O' => true,
            '!l, d-M-y H:i:s \G\M\T' => false,
        ];

        foreach ($formats as $format => $requireFourDigitYear) {
            $parsed = \DateTimeImmutable::createFromFormat($format, $value, $utc);
            if ($parsed === false) {
                continue;
            }
            $errors = \DateTimeImmutable::getLastErrors();
            if (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                continue;
            }
            if ($requireFourDigitYear && (int) $parsed->format('Y') < 1000) {
                continue;
            }

            return $parsed->getTimestamp();
        }

        $collapsed = preg_replace('/ +/', ' ', $value);
        if (is_string($collapsed)) {
            $parsed = \DateTimeImmutable::createFromFormat('!D M j H:i:s Y', $collapsed, $utc);
            if ($parsed !== false) {
                $errors = \DateTimeImmutable::getLastErrors();
                if ((!is_array($errors) || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
                    && (int) $parsed->format('Y') >= 1000
                ) {
                    return $parsed->getTimestamp();
                }
            }
        }

        return null;
    }

    /**
     * @param list<int> $statuses
     *
     * @return array{id: string, status: string, message: string}
     */
    private function assessApiKey(bool $hasKey, array $statuses): array
    {
        $last = $statuses[count($statuses) - 1];

        if (in_array(404, $statuses, true)) {
            return self::check(
                'api-key',
                self::FAIL,
                'The endpoint answered 404 for ' . self::PROBE_PATH . ': baseUrl does not point at an Argus API.'
            );
        }
        if (!$hasKey) {
            return self::check(
                'api-key',
                $last === 401 ? self::INFO : self::WARN,
                $last === 401
                    ? 'ARGUS_API_KEY is not set: the endpoint asks for one (401), as expected. Key check skipped.'
                    : sprintf('ARGUS_API_KEY is not set and the endpoint answered %d instead of 401.', $last)
            );
        }
        if (in_array(200, $statuses, true)) {
            return self::check('api-key', self::OK, 'API key accepted (' . self::PROBE_PATH . ' answered 200).');
        }
        if ($last === 401 || $last === 403) {
            return self::check('api-key', self::FAIL, sprintf('API key rejected (HTTP %d). Check ARGUS_API_KEY.', $last));
        }
        if ($last === 429) {
            return self::check('api-key', self::WARN, 'The endpoint answered 429 (rate limited): key not verified. Retry later.');
        }

        return self::check('api-key', self::WARN, sprintf('Unexpected HTTP %d: key not verified.', $last));
    }

    /**
     * @return array{id: string, status: string, message: string}
     */
    private static function check(string $id, string $status, string $message): array
    {
        return ['id' => $id, 'status' => $status, 'message' => $message];
    }

    private static function ceilTo(float $value, int $step): int
    {
        return (int) (ceil($value / $step) * $step);
    }
}
