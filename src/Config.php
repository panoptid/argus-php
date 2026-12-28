<?php

declare(strict_types=1);

namespace Panoptid\Argus;

use Panoptid\Argus\Crypto\EntityHasher;
use Panoptid\Argus\Exception\InvalidConfigException;

/**
 * Validated, immutable configuration of the Argus client.
 *
 * Timeouts are clamped rather than rejected, so a zero or an absurd value from an
 * environment variable can never reach cURL (where 0 means "wait forever").
 */
final class Config
{
    public const DEFAULT_BASE_URL = 'https://api.panoptid.online';

    public const DEFAULT_CONNECT_TIMEOUT_MS = 300;
    public const DEFAULT_TIMEOUT_MS = 500;
    public const DEFAULT_EVENTS_TIMEOUT_MS = 1000;
    public const DEFAULT_NETINTEL_TIMEOUT_MS = 1000;

    public const MIN_TIMEOUT_MS = 20;
    public const MAX_TIMEOUT_MS = 10000;

    public const MIN_PHONE_PREFIX_DIGITS = 2;
    public const MAX_PHONE_PREFIX_DIGITS = 7;

    public const DEFAULT_BREAKER_FAILURE_THRESHOLD = 5;
    public const DEFAULT_BREAKER_OPEN_SECONDS = 15;
    public const DEFAULT_BREAKER_MISCONFIG_OPEN_SECONDS = 60;
    public const DEFAULT_BREAKER_MISCONFIGURATION_THRESHOLD = 2;
    public const DEFAULT_BREAKER_MAX_RETRY_AFTER = 30;
    public const MAX_BREAKER_RETRY_AFTER = 300;

    /**
     * Environment variable read by fromEnv() for each option.
     */
    public const ENV_MAP = [
        'ARGUS_ENABLED' => 'enabled',
        'ARGUS_BASE_URL' => 'baseUrl',
        'ARGUS_API_KEY' => 'apiKey',
        'ARGUS_HMAC_SECRET' => 'hmacSecret',
        'ARGUS_HMAC_KEY_VERSION' => 'hmacKeyVersion',
        'ARGUS_DEFAULT_COUNTRY_ISO' => 'defaultCountryIso',
        'ARGUS_PHONE_PREFIX_DIGITS' => 'phonePrefixDigits',
        'ARGUS_CONNECT_TIMEOUT_MS' => 'connectTimeoutMs',
        'ARGUS_TIMEOUT_MS' => 'timeoutMs',
        'ARGUS_EVENTS_TIMEOUT_MS' => 'eventsTimeoutMs',
        'ARGUS_NETINTEL_TIMEOUT_MS' => 'netIntelTimeoutMs',
        'ARGUS_BREAKER_FAILURE_THRESHOLD' => 'breakerFailureThreshold',
        'ARGUS_BREAKER_OPEN_SECONDS' => 'breakerOpenSeconds',
        'ARGUS_BREAKER_MISCONFIG_OPEN_SECONDS' => 'breakerMisconfigOpenSeconds',
        'ARGUS_BREAKER_MISCONFIGURATION_THRESHOLD' => 'breakerMisconfigurationThreshold',
        'ARGUS_BREAKER_MAX_RETRY_AFTER' => 'breakerMaxRetryAfter',
        'ARGUS_DEFER_EVENTS' => 'deferEvents',
        'ARGUS_IDEMPOTENCY_KEY_PREFIX' => 'idempotencyKeyPrefix',
        'ARGUS_PERSISTENT_CONNECTIONS' => 'persistentConnections',
    ];

    private const DEFAULTS = [
        'enabled' => true,
        'baseUrl' => self::DEFAULT_BASE_URL,
        'apiKey' => '',
        'hmacSecret' => '',
        'hmacKeyVersion' => 'v1',
        'defaultCountryIso' => null,
        'phonePrefixDigits' => 5,
        'connectTimeoutMs' => self::DEFAULT_CONNECT_TIMEOUT_MS,
        'timeoutMs' => self::DEFAULT_TIMEOUT_MS,
        'eventsTimeoutMs' => self::DEFAULT_EVENTS_TIMEOUT_MS,
        'netIntelTimeoutMs' => self::DEFAULT_NETINTEL_TIMEOUT_MS,
        'breakerFailureThreshold' => self::DEFAULT_BREAKER_FAILURE_THRESHOLD,
        'breakerOpenSeconds' => self::DEFAULT_BREAKER_OPEN_SECONDS,
        'breakerMisconfigOpenSeconds' => self::DEFAULT_BREAKER_MISCONFIG_OPEN_SECONDS,
        'breakerMisconfigurationThreshold' => self::DEFAULT_BREAKER_MISCONFIGURATION_THRESHOLD,
        'breakerMaxRetryAfter' => self::DEFAULT_BREAKER_MAX_RETRY_AFTER,
        'deferEvents' => false,
        'idempotencyKeyPrefix' => '',
        'persistentConnections' => true,
    ];

    private const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    private bool $enabled;

    private string $baseUrl;

    private string $apiKey;

    private string $hmacSecret;

    private string $hmacKeyVersion;

    private ?string $defaultCountryIso;

    private int $phonePrefixDigits;

    private int $connectTimeoutMs;

    private int $timeoutMs;

    private int $eventsTimeoutMs;

    private int $netIntelTimeoutMs;

    private int $breakerFailureThreshold;

    private int $breakerOpenSeconds;

    private int $breakerMisconfigOpenSeconds;

    private int $breakerMisconfigurationThreshold;

    private int $breakerMaxRetryAfter;

    private bool $deferEvents;

    private string $idempotencyKeyPrefix;

    private bool $persistentConnections;

    /**
     * @param string $apiKey Bearer API key issued for your application.
     * @param string $hmacSecret Secret used to hash phone, account and device identifiers.
     *                           Generate it yourself (for example `openssl rand -hex 32`);
     *                           Argus never sees it.
     * @param array<string, mixed> $options Any other option, see the README "Configuration" table.
     *
     * @throws InvalidConfigException
     */
    public function __construct(
        #[\SensitiveParameter]
        string $apiKey,
        #[\SensitiveParameter]
        string $hmacSecret,
        #[\SensitiveParameter]
        array $options = []
    ) {
        $unknown = array_diff(array_keys($options), array_keys(self::DEFAULTS));
        if ($unknown !== []) {
            throw new InvalidConfigException(
                'Unknown Argus config option(s): ' . implode(', ', array_map('strval', $unknown)) . '.'
            );
        }

        // The secrets are taken from the two arguments only. They are never copied into
        // another variable of this frame, which keeps them out of stack traces.
        unset($options['apiKey'], $options['hmacSecret']);
        $options += self::DEFAULTS;

        $this->enabled = self::toBool($options['enabled'], 'enabled');

        // A disabled client never touches the network, so it must not refuse to boot
        // because of an option it will not use: invalid values fall back to defaults.
        $strict = $this->enabled;
        $int = static function (string $name) use ($options, $strict): int {
            try {
                return self::toInt($options[$name], $name);
            } catch (InvalidConfigException $e) {
                if ($strict) {
                    throw $e;
                }

                return (int) self::DEFAULTS[$name];
            }
        };
        $bool = static function (string $name) use ($options, $strict): bool {
            try {
                return self::toBool($options[$name], $name);
            } catch (InvalidConfigException $e) {
                if ($strict) {
                    throw $e;
                }

                return (bool) self::DEFAULTS[$name];
            }
        };
        $str = static function (string $name) use ($options, $strict): string {
            try {
                return self::toStr($options[$name], $name);
            } catch (InvalidConfigException $e) {
                if ($strict) {
                    throw $e;
                }

                return (string) self::DEFAULTS[$name];
            }
        };

        $this->phonePrefixDigits = self::clamp(
            $int('phonePrefixDigits'),
            self::MIN_PHONE_PREFIX_DIGITS,
            self::MAX_PHONE_PREFIX_DIGITS
        );

        $timeoutMs = self::clampTimeout($int('timeoutMs'));
        $this->timeoutMs = $timeoutMs;
        $this->connectTimeoutMs = min(self::clampTimeout($int('connectTimeoutMs')), $timeoutMs);
        $this->eventsTimeoutMs = self::clampTimeout($int('eventsTimeoutMs'));
        $this->netIntelTimeoutMs = self::clampTimeout($int('netIntelTimeoutMs'));

        $this->breakerFailureThreshold = self::clamp($int('breakerFailureThreshold'), 1, 1000);
        $this->breakerOpenSeconds = self::clamp($int('breakerOpenSeconds'), 1, 3600);
        $this->breakerMisconfigOpenSeconds = self::clamp($int('breakerMisconfigOpenSeconds'), 1, 3600);
        $this->breakerMisconfigurationThreshold = self::clamp($int('breakerMisconfigurationThreshold'), 1, 1000);
        $this->breakerMaxRetryAfter = self::clamp($int('breakerMaxRetryAfter'), 1, self::MAX_BREAKER_RETRY_AFTER);
        $this->deferEvents = $bool('deferEvents');
        $this->persistentConnections = $bool('persistentConnections');

        try {
            $this->defaultCountryIso = self::normalizeCountryIso($options['defaultCountryIso']);
        } catch (InvalidConfigException $e) {
            if ($strict) {
                throw $e;
            }
            $this->defaultCountryIso = null;
        }

        $baseUrl = $str('baseUrl');
        $keyVersion = $str('hmacKeyVersion');
        $prefix = $str('idempotencyKeyPrefix');
        $apiKey = trim($apiKey);

        if ($this->enabled) {
            if ($apiKey === '' || $hmacSecret === '') {
                throw new InvalidConfigException('Argus requires apiKey and hmacSecret when enabled.');
            }
            if (preg_match('/\A[\x21-\x7E]+\z/', $apiKey) !== 1) {
                throw new InvalidConfigException(
                    'Argus apiKey must consist of visible ASCII characters without whitespace.'
                );
            }
            if (!EntityHasher::isValidKeyVersion($keyVersion)) {
                throw new InvalidConfigException('Argus hmacKeyVersion must match ^v[1-9][0-9]*$.');
            }
            if (preg_match('/\A[A-Za-z0-9._:-]{0,64}\z/', $prefix) !== 1) {
                throw new InvalidConfigException(
                    'Argus idempotencyKeyPrefix must match ^[A-Za-z0-9._:-]{0,64}$.'
                );
            }
            $baseUrl = self::normalizeBaseUrl($baseUrl);
        } else {
            try {
                $baseUrl = self::normalizeBaseUrl($baseUrl);
            } catch (InvalidConfigException $e) {
                $baseUrl = self::DEFAULT_BASE_URL;
            }
            if (!EntityHasher::isValidKeyVersion($keyVersion)) {
                $keyVersion = 'v1';
            }
            if (preg_match('/\A[A-Za-z0-9._:-]{0,64}\z/', $prefix) !== 1) {
                $prefix = '';
            }
        }

        $this->baseUrl = $baseUrl;
        $this->apiKey = $apiKey;
        $this->hmacSecret = $hmacSecret;
        $this->hmacKeyVersion = $keyVersion;
        $this->idempotencyKeyPrefix = $prefix;
    }

    /**
     * Builds a configuration from one array, for framework configuration files.
     *
     * @param array<string, mixed> $options Must contain "apiKey" and "hmacSecret" unless "enabled" is false.
     *
     * @throws InvalidConfigException
     */
    public static function fromArray(
        #[\SensitiveParameter]
        array $options
    ): self {
        $apiKey = $options['apiKey'] ?? '';
        $hmacSecret = $options['hmacSecret'] ?? '';
        unset($options['apiKey'], $options['hmacSecret']);

        // A secret of the wrong type is treated as missing: the constructor then reports
        // it for an enabled client and ignores it for a disabled one.
        $apiKey = is_string($apiKey) ? $apiKey : '';
        $hmacSecret = is_string($hmacSecret) ? $hmacSecret : '';

        return new self($apiKey, $hmacSecret, $options);
    }

    /**
     * Builds a configuration from ARGUS_* environment variables (see ENV_MAP).
     *
     * @param array<string, mixed> $overrides Options that win over the environment.
     * @param array<string, mixed>|null $env Environment to read instead of the process one (for tests).
     *
     * @throws InvalidConfigException
     */
    public static function fromEnv(
        #[\SensitiveParameter]
        array $overrides = [],
        #[\SensitiveParameter]
        ?array $env = null
    ): self {
        return self::fromArray($overrides + self::envOptions($env));
    }

    /**
     * Returns the options present in the environment, keyed by option name.
     *
     * Empty variables are treated as not set.
     *
     * @param array<string, mixed>|null $env
     *
     * @return array<string, string>
     */
    public static function envOptions(
        #[\SensitiveParameter]
        ?array $env = null
    ): array {
        $options = [];
        foreach (self::ENV_MAP as $variable => $option) {
            if ($env !== null) {
                $value = $env[$variable] ?? null;
            } else {
                $value = $_ENV[$variable] ?? $_SERVER[$variable] ?? getenv($variable);
            }
            if (is_string($value) && $value !== '') {
                $options[$option] = $value;
            }
        }

        return $options;
    }

    /**
     * A configuration that makes every call fail open without any network activity.
     */
    public static function disabled(): self
    {
        return new self('', '', ['enabled' => false]);
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Base URL without a trailing slash, with scheme and host in lower case.
     */
    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    public function getApiKey(): string
    {
        return $this->apiKey;
    }

    public function getHmacSecret(): string
    {
        return $this->hmacSecret;
    }

    public function getHmacKeyVersion(): string
    {
        return $this->hmacKeyVersion;
    }

    public function getDefaultCountryIso(): ?string
    {
        return $this->defaultCountryIso;
    }

    public function getPhonePrefixDigits(): int
    {
        return $this->phonePrefixDigits;
    }

    public function getConnectTimeoutMs(): int
    {
        return $this->connectTimeoutMs;
    }

    public function getTimeoutMs(): int
    {
        return $this->timeoutMs;
    }

    public function getEventsTimeoutMs(): int
    {
        return $this->eventsTimeoutMs;
    }

    public function getNetIntelTimeoutMs(): int
    {
        return $this->netIntelTimeoutMs;
    }

    public function getBreakerFailureThreshold(): int
    {
        return $this->breakerFailureThreshold;
    }

    public function getBreakerOpenSeconds(): int
    {
        return $this->breakerOpenSeconds;
    }

    public function getBreakerMisconfigOpenSeconds(): int
    {
        return $this->breakerMisconfigOpenSeconds;
    }

    public function getBreakerMisconfigurationThreshold(): int
    {
        return $this->breakerMisconfigurationThreshold;
    }

    public function getBreakerMaxRetryAfter(): int
    {
        return $this->breakerMaxRetryAfter;
    }

    public function isDeferEvents(): bool
    {
        return $this->deferEvents;
    }

    public function getIdempotencyKeyPrefix(): string
    {
        return $this->idempotencyKeyPrefix;
    }

    public function isPersistentConnections(): bool
    {
        return $this->persistentConnections;
    }

    /**
     * Every option with the secrets replaced by a placeholder.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'enabled' => $this->enabled,
            'baseUrl' => $this->baseUrl,
            'apiKey' => $this->apiKey === '' ? '' : '[REDACTED]',
            'hmacSecret' => $this->hmacSecret === '' ? '' : '[REDACTED]',
            'hmacKeyVersion' => $this->hmacKeyVersion,
            'defaultCountryIso' => $this->defaultCountryIso,
            'phonePrefixDigits' => $this->phonePrefixDigits,
            'connectTimeoutMs' => $this->connectTimeoutMs,
            'timeoutMs' => $this->timeoutMs,
            'eventsTimeoutMs' => $this->eventsTimeoutMs,
            'netIntelTimeoutMs' => $this->netIntelTimeoutMs,
            'breakerFailureThreshold' => $this->breakerFailureThreshold,
            'breakerOpenSeconds' => $this->breakerOpenSeconds,
            'breakerMisconfigOpenSeconds' => $this->breakerMisconfigOpenSeconds,
            'breakerMisconfigurationThreshold' => $this->breakerMisconfigurationThreshold,
            'breakerMaxRetryAfter' => $this->breakerMaxRetryAfter,
            'deferEvents' => $this->deferEvents,
            'idempotencyKeyPrefix' => $this->idempotencyKeyPrefix,
            'persistentConnections' => $this->persistentConnections,
        ];
    }

    /**
     * Keeps the secrets out of var_dump(), debuggers and error pages.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return $this->toArray();
    }

    /**
     * Refuses serialization so credentials cannot leak into sessions, caches or queues.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new \LogicException(self::class . ' cannot be serialized.');
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        throw new \LogicException(self::class . ' cannot be unserialized.');
    }

    /**
     * @throws InvalidConfigException
     */
    private static function normalizeBaseUrl(string $raw): string
    {
        $url = rtrim(trim($raw), '/');
        if ($url === '') {
            throw new InvalidConfigException('Argus baseUrl must not be empty.');
        }
        if (preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            throw new InvalidConfigException('Argus baseUrl must not contain whitespace or control characters.');
        }

        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            throw new InvalidConfigException('Argus baseUrl must be an absolute URL such as ' . self::DEFAULT_BASE_URL . '.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidConfigException('Argus baseUrl must not contain credentials.');
        }
        if (isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidConfigException('Argus baseUrl must not contain a query string or a fragment.');
        }

        $scheme = EntityHasher::asciiLower($parts['scheme']);
        $host = EntityHasher::asciiLower($parts['host']);

        if ($scheme === 'http') {
            if (!in_array($host, self::LOOPBACK_HOSTS, true)) {
                throw new InvalidConfigException(
                    'Argus baseUrl must use https://. Plain http:// is accepted only for localhost, 127.0.0.1 and [::1].'
                );
            }
        } elseif ($scheme !== 'https') {
            throw new InvalidConfigException('Argus baseUrl must use https://.');
        }

        $normalized = $scheme . '://' . $host;
        if (isset($parts['port'])) {
            $normalized .= ':' . $parts['port'];
        }
        if (isset($parts['path'])) {
            $normalized .= rtrim($parts['path'], '/');
        }

        return $normalized;
    }

    /**
     * @param mixed $value
     *
     * @throws InvalidConfigException
     */
    private static function normalizeCountryIso($value): ?string
    {
        if ($value === null || $value === false) {
            return null;
        }
        if (!is_string($value)) {
            throw new InvalidConfigException('Argus defaultCountryIso must be a two-letter ISO 3166-1 code or null.');
        }
        $iso = strtr(trim($value), 'abcdefghijklmnopqrstuvwxyz', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ');
        if ($iso === '') {
            return null;
        }
        if (preg_match('/\A[A-Z]{2}\z/', $iso) !== 1) {
            throw new InvalidConfigException('Argus defaultCountryIso must be a two-letter ISO 3166-1 code or null.');
        }

        return $iso;
    }

    private static function clampTimeout(int $milliseconds): int
    {
        return self::clamp($milliseconds, self::MIN_TIMEOUT_MS, self::MAX_TIMEOUT_MS);
    }

    private static function clamp(int $value, int $min, int $max): int
    {
        return max($min, min($value, $max));
    }

    /**
     * @param mixed $value
     *
     * @throws InvalidConfigException
     */
    private static function toInt($value, string $name): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value) && $value >= -2147483648.0 && $value <= 2147483647.0) {
            return (int) round($value);
        }
        if (is_string($value) && preg_match('/\A\s*-?[0-9]{1,9}\s*\z/', $value) === 1) {
            return (int) trim($value);
        }

        throw new InvalidConfigException(sprintf('Argus %s must be an integer.', $name));
    }

    /**
     * @param mixed $value
     *
     * @throws InvalidConfigException
     */
    private static function toBool($value, string $name): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }
        if ($value === null) {
            return false;
        }
        if (is_string($value)) {
            $normalized = EntityHasher::asciiLower(trim($value));
            if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($normalized, ['', '0', 'false', 'no', 'off'], true)) {
                return false;
            }
        }

        throw new InvalidConfigException(sprintf('Argus %s must be a boolean.', $name));
    }

    /**
     * @param mixed $value
     *
     * @throws InvalidConfigException
     */
    private static function toStr($value, string $name): string
    {
        if (is_string($value)) {
            return $value;
        }
        // getenv() returns false for a variable that is not set.
        if ($value === null || $value === false) {
            return '';
        }
        if (is_int($value)) {
            return (string) $value;
        }

        throw new InvalidConfigException(sprintf('Argus %s must be a string.', $name));
    }
}
