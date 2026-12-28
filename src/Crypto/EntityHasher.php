<?php

declare(strict_types=1);

namespace Panoptid\Argus\Crypto;

use Panoptid\Argus\Exception\InvalidConfigException;

/**
 * Client-side pseudonymisation of entity identifiers.
 *
 * Argus never receives a phone number, an account identifier or a device identifier.
 * It receives a key-versioned, domain-separated HMAC-SHA256 of each:
 *
 *     "<keyVersion>:" . hex(HMAC-SHA256(secret, "<kind>:" . canonical))
 *
 * for example "v1:5f0c...e2" (always 64 lowercase hexadecimal characters). The secret
 * stays on your servers; Argus only compares hashes with each other.
 */
final class EntityHasher
{
    public const KIND_PHONE = 'phone';
    public const KIND_ACCOUNT = 'account';
    public const KIND_DEVICE = 'device';

    private string $secret;

    private string $keyVersion;

    public function __construct(
        #[\SensitiveParameter]
        string $secret,
        string $keyVersion = 'v1'
    ) {
        if ($secret === '') {
            throw new InvalidConfigException('Argus hmacSecret must not be empty.');
        }
        if (!self::isValidKeyVersion($keyVersion)) {
            throw new InvalidConfigException('Argus hmacKeyVersion must match ^v[1-9][0-9]*$.');
        }

        $this->secret = $secret;
        $this->keyVersion = $keyVersion;
    }

    public static function isValidKeyVersion(string $keyVersion): bool
    {
        return preg_match('/\Av[1-9][0-9]*\z/', $keyVersion) === 1;
    }

    /**
     * Returns true when $hash has the wire format Argus accepts for entity hashes.
     */
    public static function isValidHash(string $hash): bool
    {
        return preg_match('/\Av[1-9][0-9]*:[0-9a-f]{64}\z/', $hash) === 1;
    }

    /**
     * Lowercases the ASCII letters A-Z and leaves every other byte untouched.
     *
     * strtolower() depends on the process locale before PHP 8.2, so the same account
     * identifier could hash differently on two servers. This function gives the same
     * result on every PHP version and in every locale.
     */
    public static function asciiLower(string $value): string
    {
        return strtr($value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    }

    /**
     * Canonical form of an account identifier: trimmed, ASCII-lowercased.
     */
    public static function canonicalAccount(
        #[\SensitiveParameter]
        string $accountId
    ): string {
        return self::asciiLower(trim($accountId));
    }

    /**
     * Canonical form of a device identifier: trimmed, case preserved.
     */
    public static function canonicalDevice(
        #[\SensitiveParameter]
        string $deviceId
    ): string {
        return trim($deviceId);
    }

    /**
     * Hashes an already canonical value under the given domain ("phone", "account", "device").
     */
    public function hash(
        string $kind,
        #[\SensitiveParameter]
        string $canonical
    ): string {
        return $this->keyVersion . ':' . hash_hmac('sha256', $kind . ':' . $canonical, $this->secret);
    }

    /**
     * Hashes a phone number that is already in strict E.164 form (for example "+6281200000123").
     */
    public function hashPhone(
        #[\SensitiveParameter]
        string $e164
    ): string {
        return $this->hash(self::KIND_PHONE, $e164);
    }

    public function hashAccount(
        #[\SensitiveParameter]
        string $accountId
    ): string {
        return $this->hash(self::KIND_ACCOUNT, self::canonicalAccount($accountId));
    }

    public function hashDevice(
        #[\SensitiveParameter]
        string $deviceId
    ): string {
        return $this->hash(self::KIND_DEVICE, self::canonicalDevice($deviceId));
    }

    public function getKeyVersion(): string
    {
        return $this->keyVersion;
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return [
            'keyVersion' => $this->keyVersion,
            'secret' => '[REDACTED]',
        ];
    }

    /**
     * Refuses serialization so the HMAC secret cannot leak into serialized payloads.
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
}
