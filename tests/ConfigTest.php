<?php

declare(strict_types=1);

namespace Panoptid\Argus\Tests;

use Panoptid\Argus\Config;
use Panoptid\Argus\Exception\ArgusException;
use Panoptid\Argus\Exception\InvalidConfigException;
use Panoptid\Argus\Tests\Support\TestCase;

final class ConfigTest extends TestCase
{
    private const KEY = 'arg_test_0123456789abcdef';
    private const SECRET = 'test-hmac-secret-0123456789abcdef';

    public function testDefaults(): void
    {
        $config = new Config(self::KEY, self::SECRET);

        self::assertTrue($config->isEnabled());
        self::assertSame('https://api.panoptid.online', $config->getBaseUrl());
        self::assertSame(self::KEY, $config->getApiKey());
        self::assertSame(self::SECRET, $config->getHmacSecret());
        self::assertSame('v1', $config->getHmacKeyVersion());
        self::assertNull($config->getDefaultCountryIso(), 'the core client assumes no country');
        self::assertSame(5, $config->getPhonePrefixDigits());
        self::assertSame(300, $config->getConnectTimeoutMs());
        self::assertSame(500, $config->getTimeoutMs());
        self::assertSame(1000, $config->getEventsTimeoutMs());
        self::assertSame(1000, $config->getNetIntelTimeoutMs());
        self::assertSame(5, $config->getBreakerFailureThreshold());
        self::assertSame(15, $config->getBreakerOpenSeconds());
        self::assertSame(60, $config->getBreakerMisconfigOpenSeconds());
        self::assertSame(2, $config->getBreakerMisconfigurationThreshold());
        self::assertSame(30, $config->getBreakerMaxRetryAfter());
        self::assertFalse($config->isDeferEvents());
        self::assertSame('', $config->getIdempotencyKeyPrefix());
        self::assertTrue($config->isPersistentConnections());
    }

    /**
     * @dataProvider timeoutCases
     *
     * @param mixed $connect
     * @param mixed $timeout
     * @param mixed $events
     */
    public function testTimeoutsAreClampedAndNeverZero($connect, $timeout, $events, int $expectedConnect, int $expectedTimeout, int $expectedEvents): void
    {
        $config = new Config(self::KEY, self::SECRET, [
            'connectTimeoutMs' => $connect,
            'timeoutMs' => $timeout,
            'eventsTimeoutMs' => $events,
        ]);

        self::assertSame($expectedConnect, $config->getConnectTimeoutMs());
        self::assertSame($expectedTimeout, $config->getTimeoutMs());
        self::assertSame($expectedEvents, $config->getEventsTimeoutMs());
        self::assertGreaterThanOrEqual(20, $config->getConnectTimeoutMs());
        self::assertLessThanOrEqual($config->getTimeoutMs(), $config->getConnectTimeoutMs());
    }

    /**
     * @return array<string, array{0: mixed, 1: mixed, 2: mixed, 3: int, 4: int, 5: int}>
     */
    public static function timeoutCases(): array
    {
        return [
            'zero becomes the minimum' => [0, 0, 0, 20, 20, 20],
            'negative becomes the minimum' => [-5, -1, -100, 20, 20, 20],
            'huge becomes the maximum' => [99999, 99999, 99999, 10000, 10000, 10000],
            'connect is capped by the total timeout' => [700, 500, 2000, 500, 500, 2000],
            'the values of the single-file component survive' => [50, 80, 150, 50, 80, 150],
            'numeric strings from the environment' => ['700', ' 1000 ', '2000', 700, 1000, 2000],
            'SEA and LATAM profile' => [700, 1000, 2000, 700, 1000, 2000],
        ];
    }

    public function testOtherNumbersAreClamped(): void
    {
        $config = new Config(self::KEY, self::SECRET, [
            'phonePrefixDigits' => 12,
            'breakerFailureThreshold' => 0,
            'breakerOpenSeconds' => 0,
            'breakerMisconfigurationThreshold' => 0,
            'breakerMaxRetryAfter' => 0,
            'netIntelTimeoutMs' => 5,
        ]);

        self::assertSame(7, $config->getPhonePrefixDigits());
        self::assertSame(1, $config->getBreakerFailureThreshold());
        self::assertSame(1, $config->getBreakerOpenSeconds());
        self::assertSame(1, $config->getBreakerMisconfigurationThreshold());
        self::assertSame(1, $config->getBreakerMaxRetryAfter());
        self::assertSame(20, $config->getNetIntelTimeoutMs());

        $upper = new Config(self::KEY, self::SECRET, [
            'breakerMisconfigurationThreshold' => 5000,
            'breakerMaxRetryAfter' => 86400,
        ]);
        self::assertSame(1000, $upper->getBreakerMisconfigurationThreshold());
        self::assertSame(300, $upper->getBreakerMaxRetryAfter());

        self::assertSame(2, (new Config(self::KEY, self::SECRET, ['phonePrefixDigits' => 1]))->getPhonePrefixDigits());
    }

    /**
     * @dataProvider acceptedBaseUrls
     */
    public function testAcceptedBaseUrls(string $input, string $expected): void
    {
        self::assertSame($expected, (new Config(self::KEY, self::SECRET, ['baseUrl' => $input]))->getBaseUrl());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function acceptedBaseUrls(): array
    {
        return [
            'default' => ['https://api.panoptid.online', 'https://api.panoptid.online'],
            'trailing slash and case' => [' HTTPS://API.Panoptid.Online/ ', 'https://api.panoptid.online'],
            'port and path prefix' => ['https://argus.example.com:8443/argus/', 'https://argus.example.com:8443/argus'],
            'loopback name over http' => ['http://localhost:3000', 'http://localhost:3000'],
            'loopback IPv4 over http' => ['http://127.0.0.1:3000/', 'http://127.0.0.1:3000'],
            'loopback IPv6 over http' => ['http://[::1]:3000', 'http://[::1]:3000'],
        ];
    }

    /**
     * @dataProvider rejectedBaseUrls
     */
    public function testRejectedBaseUrls(string $input): void
    {
        $this->expectException(InvalidConfigException::class);
        new Config(self::KEY, self::SECRET, ['baseUrl' => $input]);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function rejectedBaseUrls(): array
    {
        return [
            'plain http to a public host' => ['http://api.panoptid.online'],
            'plain http to a private address' => ['http://10.0.0.5:3000'],
            'plain http to another loopback address' => ['http://127.0.0.2:3000'],
            'http to a look-alike host' => ['http://localhost.example.com'],
            'credentials' => ['https://user:secret@api.panoptid.online'],
            'query string' => ['https://api.panoptid.online/?key=1'],
            'fragment' => ['https://api.panoptid.online/#x'],
            'other scheme' => ['ftp://api.panoptid.online'],
            'no scheme' => ['api.panoptid.online'],
            'empty' => [''],
            'embedded newline' => ["https://api.panoptid.online/\r\nX-Injected: 1"],
        ];
    }

    public function testEnabledConfigRequiresBothSecrets(): void
    {
        foreach ([['', self::SECRET], [self::KEY, ''], ['   ', self::SECRET]] as [$key, $secret]) {
            try {
                new Config($key, $secret);
                self::fail('Expected InvalidConfigException');
            } catch (InvalidConfigException $e) {
                self::assertSame('Argus requires apiKey and hmacSecret when enabled.', $e->getMessage());
                self::assertInstanceOf(ArgusException::class, $e);
            }
        }
    }

    public function testApiKeyIsTrimmedAndMustBeHeaderSafe(): void
    {
        self::assertSame(self::KEY, (new Config("  " . self::KEY . "\n", self::SECRET))->getApiKey());

        foreach (["key with space", "key\r\nX-Injected: 1", "k\u{00E9}y-with-accent"] as $bad) {
            try {
                new Config($bad, self::SECRET);
                self::fail('Expected InvalidConfigException');
            } catch (InvalidConfigException $e) {
                self::assertStringNotContainsString($bad, $e->getMessage(), 'the key must never be quoted');
            }
        }
    }

    public function testHmacSecretIsKeptByteForByte(): void
    {
        self::assertSame(" spaced secret \n", (new Config(self::KEY, " spaced secret \n"))->getHmacSecret());
    }

    public function testInvalidOptionsAreRejected(): void
    {
        $invalid = [
            ['hmacKeyVersion' => 'version1'],
            ['idempotencyKeyPrefix' => 'has space'],
            ['idempotencyKeyPrefix' => str_repeat('a', 65)],
            ['defaultCountryIso' => 'RUS'],
            ['timeoutMs' => 'fast'],
            ['enabled' => 'maybe'],
            ['timeoutMS' => 500],
        ];
        foreach ($invalid as $options) {
            try {
                new Config(self::KEY, self::SECRET, $options);
                self::fail('Expected InvalidConfigException for ' . json_encode($options));
            } catch (InvalidConfigException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testUnknownOptionIsNamed(): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('timeoutMS');
        new Config(self::KEY, self::SECRET, ['timeoutMS' => 500]);
    }

    public function testCountryIsoIsNormalized(): void
    {
        self::assertSame('ID', (new Config(self::KEY, self::SECRET, ['defaultCountryIso' => ' id ']))->getDefaultCountryIso());
        self::assertNull((new Config(self::KEY, self::SECRET, ['defaultCountryIso' => '']))->getDefaultCountryIso());
        self::assertNull((new Config(self::KEY, self::SECRET, ['defaultCountryIso' => null]))->getDefaultCountryIso());
    }

    public function testBooleanOptionsAcceptEnvironmentStrings(): void
    {
        foreach (['1', 'true', 'TRUE', 'yes', 'on', true, 1] as $value) {
            self::assertTrue((new Config(self::KEY, self::SECRET, ['deferEvents' => $value]))->isDeferEvents());
        }
        foreach (['0', 'false', 'no', 'off', '', false, 0, null] as $value) {
            self::assertFalse((new Config(self::KEY, self::SECRET, ['deferEvents' => $value]))->isDeferEvents());
        }
    }

    public function testDisabledConfigNeverThrows(): void
    {
        $config = Config::disabled();
        self::assertFalse($config->isEnabled());
        self::assertSame('', $config->getApiKey());

        $config = Config::fromArray([
            'enabled' => 'false',
            'apiKey' => false,
            'hmacSecret' => null,
            'baseUrl' => 'http://not-secure.example.com',
            'hmacKeyVersion' => 'broken',
            'timeoutMs' => 'fast',
            'defaultCountryIso' => 'RUS',
            'idempotencyKeyPrefix' => 'has space',
        ]);
        self::assertFalse($config->isEnabled());
        self::assertSame('https://api.panoptid.online', $config->getBaseUrl());
        self::assertSame('v1', $config->getHmacKeyVersion());
        self::assertSame(500, $config->getTimeoutMs());
        self::assertNull($config->getDefaultCountryIso());
    }

    public function testFromArray(): void
    {
        $config = Config::fromArray([
            'apiKey' => self::KEY,
            'hmacSecret' => self::SECRET,
            'hmacKeyVersion' => 'v2',
            'defaultCountryIso' => 'PH',
            'timeoutMs' => 1000,
        ]);

        self::assertSame('v2', $config->getHmacKeyVersion());
        self::assertSame('PH', $config->getDefaultCountryIso());
        self::assertSame(1000, $config->getTimeoutMs());
    }

    public function testFromEnv(): void
    {
        $env = [
            'ARGUS_API_KEY' => self::KEY,
            'ARGUS_HMAC_SECRET' => self::SECRET,
            'ARGUS_BASE_URL' => 'https://argus.example.com',
            'ARGUS_HMAC_KEY_VERSION' => 'v3',
            'ARGUS_DEFAULT_COUNTRY_ISO' => 'my',
            'ARGUS_CONNECT_TIMEOUT_MS' => '700',
            'ARGUS_TIMEOUT_MS' => '1000',
            'ARGUS_EVENTS_TIMEOUT_MS' => '2000',
            'ARGUS_BREAKER_MISCONFIGURATION_THRESHOLD' => '4',
            'ARGUS_BREAKER_MAX_RETRY_AFTER' => '90',
            'ARGUS_DEFER_EVENTS' => 'true',
            'ARGUS_PHONE_PREFIX_DIGITS' => '',
            'UNRELATED' => 'ignored',
        ];

        $config = Config::fromEnv([], $env);
        self::assertSame('https://argus.example.com', $config->getBaseUrl());
        self::assertSame('v3', $config->getHmacKeyVersion());
        self::assertSame('MY', $config->getDefaultCountryIso());
        self::assertSame(700, $config->getConnectTimeoutMs());
        self::assertSame(1000, $config->getTimeoutMs());
        self::assertSame(2000, $config->getEventsTimeoutMs());
        self::assertSame(4, $config->getBreakerMisconfigurationThreshold());
        self::assertSame(90, $config->getBreakerMaxRetryAfter());
        self::assertTrue($config->isDeferEvents());
        self::assertSame(5, $config->getPhonePrefixDigits(), 'an empty variable counts as not set');

        $overridden = Config::fromEnv(['timeoutMs' => 600, 'defaultCountryIso' => 'TH'], $env);
        self::assertSame(600, $overridden->getTimeoutMs());
        self::assertSame('TH', $overridden->getDefaultCountryIso());
    }

    public function testEveryOptionHasAnEnvironmentVariable(): void
    {
        $options = array_keys((new Config(self::KEY, self::SECRET))->toArray());
        $mapped = array_values(Config::ENV_MAP);
        sort($options);
        sort($mapped);

        self::assertSame($options, $mapped);
    }

    public function testSecretsNeverAppearInDebugOutput(): void
    {
        $config = new Config(self::KEY, self::SECRET);

        $dumps = [print_r($config->toArray(), true), print_r($config->__debugInfo(), true)];
        ob_start();
        var_dump($config);
        $dumps[] = (string) ob_get_clean();

        foreach ($dumps as $dump) {
            self::assertStringNotContainsString(self::KEY, $dump);
            self::assertStringNotContainsString(self::SECRET, $dump);
            self::assertStringContainsString('[REDACTED]', $dump);
        }
    }

    public function testRefusesSerialization(): void
    {
        $config = new Config(self::KEY, self::SECRET);

        try {
            serialize($config);
            self::fail('Expected LogicException');
        } catch (\LogicException $e) {
            self::assertStringNotContainsString(self::KEY, $e->getMessage());
            self::assertStringNotContainsString(self::SECRET, $e->getMessage());
        }

        $this->expectException(\LogicException::class);
        unserialize('O:' . strlen(Config::class) . ':"' . Config::class . '":0:{}');
    }

    public function testSensitiveConstructorArgumentsAreHiddenFromStackTraces(): void
    {
        if (PHP_VERSION_ID < 80200) {
            self::markTestSkipped('SensitiveParameter is honoured from PHP 8.2.');
        }

        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        try {
            new Config(self::KEY, self::SECRET, ['baseUrl' => 'http://insecure.example.com']);
            self::fail('Expected InvalidConfigException');
        } catch (InvalidConfigException $e) {
            // Only the frames of the SDK matter (and dumping PHPUnit's own frames is huge).
            $trace = $e->getTraceAsString();
            foreach ($e->getTrace() as $frame) {
                if (($frame['class'] ?? '') === Config::class) {
                    $trace .= print_r($frame['args'] ?? [], true);
                }
            }
            self::assertStringContainsString('SensitiveParameterValue', $trace);
            self::assertStringNotContainsString(self::KEY, $trace);
            self::assertStringNotContainsString(self::SECRET, $trace);
        } finally {
            ini_set('zend.exception_ignore_args', $previous === false ? '0' : $previous);
        }
    }
}
