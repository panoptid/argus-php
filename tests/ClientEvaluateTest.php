<?php

declare(strict_types=1);

namespace Panoptid\Argus\Tests;

use Panoptid\Argus\CircuitBreaker\AtomicStateStoreInterface;
use Panoptid\Argus\CircuitBreaker\CircuitBreaker;
use Panoptid\Argus\CircuitBreaker\Psr16StateStore;
use Panoptid\Argus\Client;
use Panoptid\Argus\Config;
use Panoptid\Argus\Dto\Decision;
use Panoptid\Argus\Phone\PhoneNormalizerInterface;
use Panoptid\Argus\Tests\Support\ArrayCache;
use Panoptid\Argus\Tests\Support\ClientTestCase;
use Panoptid\Argus\Tests\Support\FakeTransport;
use Panoptid\Argus\Transport\Response;

final class ClientEvaluateTest extends ClientTestCase
{
    private const PHONE_HASH_ID = 'v1:923fb98cfaf77595120b6d2b1fe09e6f1c58c322e5036ff330a9b3cb00fdd895';
    private const PHONE_HASH_RU = 'v1:85d10cb7d836c7b91f600b33d29312f85423805c8a62fc6ea4548a94ba78a603';
    private const PHONE_HASH_KZ = 'v1:19384b307ec4ca36fbd7b73c7baf88ddd874ac4522bc3e8f07693b8b61694f6e';
    private const ACCOUNT_HASH_42 = 'v1:bafb0665de60849fe1c9ecb674eee4eadabb06699e15dca9c6b0d44298ce2534';
    private const DEVICE_HASH = 'v1:abbdffc03dc5b79c796e787ce1c5732ccb59ac0d40ea60e1ab9b0b03fc695a08';
    private const JA4 = 't13d1516h2_8daaf6152771_02713d6af862';

    public function testSendsExactlyTheWireFormatOfTheApiContract(): void
    {
        $this->transport->queue(FakeTransport::decision());

        $decision = $this->client()->evaluateOtpSend([
            'phone' => '0812-0000-0123',
            'phone_country_iso' => 'id',
            'channel' => 'SMS',
            'account_id' => 42,
            'device_id' => ' 3F2504E0-4F89-11D3-9A0C-0305E82C3301 ',
            'ip' => self::IP,
            'event_id' => 'otp-0001',
            'idempotency_key' => 'otp-0001',
            'occurred_at' => 1800000000,
            'ja4' => self::JA4,
            'attestation' => ['status' => 'PASS', 'provider' => 'play_integrity', 'verified_at' => 1799999990],
        ]);

        self::assertTrue($decision->isAllow());
        self::assertFalse($decision->isFailOpen());

        $request = $this->transport->last();
        self::assertSame('POST', $request['method']);
        self::assertSame('https://api.panoptid.online/v1/evaluate', $request['url']);
        self::assertSame(
            [
                'Authorization' => 'Bearer ' . self::KEY,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'Idempotency-Key' => 'otp-0001',
            ],
            $request['headers']
        );
        self::assertSame(300, $request['connectTimeoutMs']);
        self::assertSame(500, $request['timeoutMs']);

        self::assertSame(
            [
                'event_id' => 'otp-0001',
                'event_type' => 'otp.send',
                'occurred_at' => '2027-01-15T08:00:00Z',
                'ip' => self::IP,
                'entities' => [
                    'phone_hash' => self::PHONE_HASH_ID,
                    'account_hash' => self::ACCOUNT_HASH_42,
                    'device_hash' => self::DEVICE_HASH,
                ],
                'attributes' => [
                    'phone_prefix' => '+62812',
                    'phone_country_iso' => 'ID',
                    'channel' => 'sms',
                ],
                'signals' => [
                    'ja4' => self::JA4,
                    'attestation' => [
                        'status' => 'pass',
                        'provider' => 'play_integrity',
                        'verified_at' => '2027-01-15T07:59:50Z',
                    ],
                ],
            ],
            $this->transport->lastJson()
        );
    }

    public function testLoginAttemptUsesItsOwnEventType(): void
    {
        $this->transport->queue(FakeTransport::decision());

        $this->client()->evaluateLoginAttempt(['account_id' => 'User@Example.COM ', 'ip' => self::IP]);

        $body = $this->transport->lastJson();
        self::assertSame('auth.login_attempt', $body['event_type']);
        self::assertSame(
            ['account_hash' => 'v1:24363bf60b9ba37e0bcb2951948937c5c5baf68e9f2a58ab066033c1b377c7b5'],
            $body['entities']
        );
        self::assertArrayNotHasKey('attributes', $body);
        self::assertArrayNotHasKey('signals', $body);
        self::assertArrayNotHasKey('Idempotency-Key', $this->transport->last()['headers']);
    }

    public function testMinimalRequestHasNoEmptyGroupsAndAGeneratedEventId(): void
    {
        $this->transport->queue(FakeTransport::decision(), FakeTransport::decision());
        $client = $this->client();
        $before = time();

        $client->evaluateOtpSend(['ip' => self::IP]);
        $first = $this->transport->lastJson();
        $client->evaluateOtpSend(['ip' => self::IP]);
        $second = $this->transport->lastJson();

        self::assertSame(['event_id', 'event_type', 'occurred_at', 'ip'], array_keys($first));
        self::assertMatchesRegularExpression('/\Aevt_[0-9a-f]{24}\z/', $first['event_id']);
        self::assertNotSame($first['event_id'], $second['event_id']);
        self::assertMatchesRegularExpression('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/', $first['occurred_at']);
        self::assertEqualsWithDelta($before, strtotime($first['occurred_at']), 5);
        // An empty PHP array would be encoded as [] where the API expects an object.
        self::assertStringNotContainsString('[]', (string) $this->transport->last()['body']);
    }

    public function testNeverSendsAFieldTheApiDoesNotKnow(): void
    {
        $this->transport->always(FakeTransport::decision());

        $this->client()->evaluateOtpSend([
            'phone' => '+6281200000123',
            'market_country_iso' => 'id',
            'ip' => self::IP,
            'channel' => 'whatsapp',
            'account_id' => 'u-1',
            'device_id' => 'd-1',
            'ja4' => self::JA4,
            'attestation' => ['status' => 'fail', 'provider' => 'app_attest', 'token' => 'x', 'verified_at' => '2026-12-11T10:00:00+07:00'],
            'user_agent' => 'Mozilla/5.0',
            'email' => 'user@example.com',
            'metadata' => ['plan' => 'pro'],
            'phone_hash' => 'client supplied',
        ]);

        $body = $this->transport->lastJson();
        self::assertSame([], array_diff(array_keys($body), ['event_id', 'event_type', 'occurred_at', 'ip', 'entities', 'attributes', 'signals']));
        self::assertSame([], array_diff(array_keys($body['entities']), ['phone_hash', 'account_hash', 'device_hash']));
        self::assertSame([], array_diff(array_keys($body['attributes']), ['phone_country_iso', 'market_country_iso', 'phone_prefix', 'channel']));
        self::assertSame([], array_diff(array_keys($body['signals']), ['ja4', 'attestation']));
        self::assertSame(['status' => 'fail', 'provider' => 'app_attest', 'verified_at' => '2026-12-11T03:00:00Z'], $body['signals']['attestation']);

        $raw = (string) $this->transport->last()['body'];
        self::assertStringNotContainsString('6281200000123', $raw, 'the phone number never leaves the server');
        self::assertStringNotContainsString('u-1', $raw);
        self::assertStringNotContainsString('user@example.com', $raw);
        self::assertStringNotContainsString(self::SECRET, $raw);
    }

    public function testMarketCountryIsoIsStrictlyOptInAndNormalized(): void
    {
        $this->transport->always(FakeTransport::decision());

        // Never auto-derived from defaultCountryIso or the phone prefix when omitted.
        $this->client(['defaultCountryIso' => 'ID'])->evaluateOtpSend([
            'phone' => '0812-0000-0123',
            'ip' => self::IP,
        ]);
        $omitted = $this->transport->lastJson();
        self::assertSame(['phone_prefix' => '+62812', 'phone_country_iso' => 'ID'], $omitted['attributes']);
        self::assertArrayNotHasKey('market_country_iso', $omitted['attributes']);

        // Trimmed and uppercased independently of the destination phone country.
        $this->client(['defaultCountryIso' => 'ID'])->evaluateOtpSend([
            'phone' => '+491701234567',
            'market_country_iso' => ' id ',
            'channel' => 'sms',
            'ip' => self::IP,
        ]);
        $foreign = $this->transport->lastJson();
        self::assertSame(
            [
                'phone_prefix' => '+49170',
                'phone_country_iso' => 'DE',
                'market_country_iso' => 'ID',
                'channel' => 'sms',
            ],
            $foreign['attributes']
        );

        // Standalone market_country_iso works without phone signals.
        $this->client()->evaluateOtpSend([
            'market_country_iso' => 'kz',
            'ip' => self::IP,
        ]);
        $alone = $this->transport->lastJson();
        self::assertSame(['market_country_iso' => 'KZ'], $alone['attributes']);

        // Invalid values are silently omitted (fail-open).
        foreach (['IDN', '12', '', '   ', 123] as $bad) {
            $this->client()->evaluateOtpSend([
                'market_country_iso' => $bad,
                'ip' => self::IP,
            ]);
            self::assertArrayNotHasKey('attributes', $this->transport->lastJson());
        }
    }

    public function testContextSharedVectorsAndWireBehavior(): void
    {
        $raw = (string) file_get_contents(__DIR__ . '/fixtures/context_cases.json');
        /** @var array<string, mixed> $doc */
        $doc = json_decode($raw, true);
        self::assertSame(1, $doc['schema_version']);

        foreach ($doc['valid_pairs'] as $tc) {
            $res = \Panoptid\Argus\ContextSanitizer::sanitize([$tc['key'] => $tc['value']]);
            self::assertSame(0, $res['dropped'], $tc['key'] . '=' . $tc['value']);
            self::assertSame([$tc['key'] => $tc['value']], $res['context']);
        }
        foreach ($doc['hard_wire_errors'] as $tc) {
            $rawOk = \Panoptid\Argus\ContextSanitizer::isValidKey($tc['key'])
                && \Panoptid\Argus\ContextSanitizer::isValidValue($tc['value']);
            self::assertFalse($rawOk, $tc['name']);
        }
        foreach ($doc['soft_scrub_rejected'] as $tc) {
            $res = \Panoptid\Argus\ContextSanitizer::sanitize([$tc['key'] => $tc['value'], 'brand' => 'acme']);
            self::assertSame(1, $res['dropped'], $tc['name']);
            self::assertSame(['brand' => 'acme'], $res['context'], $tc['name']);
        }
        foreach ($doc['sdk_normalization_cases'] as $tc) {
            $res = \Panoptid\Argus\ContextSanitizer::sanitize($tc['input']);
            self::assertSame($tc['dropped'], $res['dropped'], $tc['name']);
            $expected = $tc['expected'];
            $actual = $res['context'];
            if (is_array($expected) && is_array($actual)) {
                ksort($expected, SORT_STRING);
                ksort($actual, SORT_STRING);
            }
            self::assertSame($expected, $actual, $tc['name']);
        }

        // Integer array keys (['123' => 'v']) must not throw TypeError under strict_types=1.
        $intKey = \Panoptid\Argus\ContextSanitizer::sanitize(['123' => 'v', 'brand' => 'acme']);
        self::assertSame(['brand' => 'acme'], $intKey['context']);
        self::assertSame(1, $intKey['dropped']);

        // Wire test: sanitized context is sent, rejected key names are never logged, empty context omitted.
        $this->transport->queue(FakeTransport::decision());
        $this->client()->evaluateOtpSend([
            'ip' => self::IP,
            'context' => ['Brand' => 'Acme', 'secret_custom_key' => 'arg_live_12345678'],
        ]);
        $sent = $this->transport->lastJson();
        self::assertSame(['context' => ['brand' => 'acme']], $sent['attributes']);
        $logged = json_encode($this->logger->records);
        self::assertIsString($logged);
        self::assertStringNotContainsString('secret_custom_key', $logged);
        self::assertStringNotContainsString('arg_live_12345678', $logged);

        $this->transport->queue(FakeTransport::decision());
        $this->client()->evaluateOtpSend([
            'ip' => self::IP,
            'context' => ['sms_code' => '482910'],
        ]);
        self::assertArrayNotHasKey('attributes', $this->transport->lastJson());

        $this->transport->queue(FakeTransport::decision());
        $this->client()->evaluateOtpSend([
            'ip' => self::IP,
            'context' => [],
        ]);
        self::assertArrayNotHasKey('attributes', $this->transport->lastJson());

        $this->transport->queue(FakeTransport::decision());
        $this->client()->evaluateOtpSend([
            'ip' => self::IP,
            'context' => 'not-an-array',
        ]);
        self::assertArrayNotHasKey('attributes', $this->transport->lastJson());
    }

    /**
     * @dataProvider phoneCases
     *
     * @param array<string, mixed> $options
     * @param array<string, mixed> $params
     * @param array<string, string> $expectedAttributes
     */
    public function testPhoneAttributes(array $options, array $params, ?string $expectedHash, array $expectedAttributes): void
    {
        $this->transport->queue(FakeTransport::decision());

        $this->client($options)->evaluateOtpSend($params + ['ip' => self::IP]);

        $body = $this->transport->lastJson();
        self::assertSame($expectedHash, $body['entities']['phone_hash'] ?? null);
        self::assertSame($expectedAttributes, $body['attributes'] ?? []);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: string|null, 3: array<string, string>}>
     */
    public static function phoneCases(): array
    {
        return [
            'prefix and derived country without any configured country' => [
                [],
                ['phone' => '+6281200000123'],
                self::PHONE_HASH_ID,
                ['phone_prefix' => '+62812', 'phone_country_iso' => 'ID'],
            ],
            'prefix is sent even when no country can be derived' => [
                [],
                ['phone' => '+999123456789'],
                'v1:' . hash_hmac('sha256', 'phone:+999123456789', self::SECRET),
                ['phone_prefix' => '+99912'],
            ],
            'NANP number too ambiguous for a country still sends the prefix' => [
                ['phonePrefixDigits' => 2],
                ['phone' => '+12025550123'],
                'v1:' . hash_hmac('sha256', 'phone:+12025550123', self::SECRET),
                ['phone_prefix' => '+12', 'phone_country_iso' => 'US'],
            ],
            'country derived from the phone wins over the explicit one' => [
                [],
                ['phone' => '+6281200000123', 'phone_country_iso' => 'SG'],
                self::PHONE_HASH_ID,
                ['phone_prefix' => '+62812', 'phone_country_iso' => 'ID'],
            ],
            'explicit country is the fallback when the phone has no known country' => [
                [],
                ['phone' => '+999123456789', 'phone_country_iso' => 'sg'],
                'v1:' . hash_hmac('sha256', 'phone:+999123456789', self::SECRET),
                ['phone_prefix' => '+99912', 'phone_country_iso' => 'SG'],
            ],
            'short number keeps four digits out of the prefix' => [
                [],
                ['phone' => '+6831234'],
                'v1:' . hash_hmac('sha256', 'phone:+6831234', self::SECRET),
                ['phone_prefix' => '+683', 'phone_country_iso' => 'NU'],
            ],
            'explicit country is kept when the phone is unusable' => [
                [],
                ['phone' => 'not a phone', 'phone_country_iso' => 'ph'],
                null,
                ['phone_country_iso' => 'PH'],
            ],
            'malformed explicit country is ignored' => [
                [],
                ['phone' => '+6281200000123', 'phone_country_iso' => 'IDN'],
                self::PHONE_HASH_ID,
                ['phone_prefix' => '+62812', 'phone_country_iso' => 'ID'],
            ],
            'the default country is a parsing hint, never sent by itself' => [
                ['defaultCountryIso' => 'RU'],
                ['phone' => '+6281200000123'],
                self::PHONE_HASH_ID,
                ['phone_prefix' => '+62812', 'phone_country_iso' => 'ID'],
            ],
            'national 8 with RU as default country' => [
                ['defaultCountryIso' => 'RU'],
                ['phone' => '8 (900) 000-01-23'],
                self::PHONE_HASH_RU,
                ['phone_prefix' => '+79000', 'phone_country_iso' => 'RU'],
            ],
            'national 8 with KZ as explicit country' => [
                [],
                ['phone' => '8 700 000 01 23', 'phone_country_iso' => 'KZ'],
                self::PHONE_HASH_KZ,
                ['phone_prefix' => '+77000', 'phone_country_iso' => 'KZ'],
            ],
            'Vietnam without plus is not rewritten to +7 by default' => [
                [],
                ['phone' => '84912345678'],
                'v1:' . hash_hmac('sha256', 'phone:+84912345678', self::SECRET),
                ['phone_prefix' => '+84912', 'phone_country_iso' => 'VN'],
            ],
            'explicit country beats the default country as parsing hint' => [
                ['defaultCountryIso' => 'RU'],
                ['phone' => '0912 345 678', 'phone_country_iso' => 'VN'],
                'v1:' . hash_hmac('sha256', 'phone:+84912345678', self::SECRET),
                ['phone_prefix' => '+84912', 'phone_country_iso' => 'VN'],
            ],
            'configured prefix length' => [
                ['phonePrefixDigits' => 7],
                ['phone' => '+6281200000123'],
                self::PHONE_HASH_ID,
                ['phone_prefix' => '+6281200', 'phone_country_iso' => 'ID'],
            ],
            'prefix length can never exceed seven digits' => [
                ['phonePrefixDigits' => 11],
                ['phone' => '+6281200000123'],
                self::PHONE_HASH_ID,
                ['phone_prefix' => '+6281200', 'phone_country_iso' => 'ID'],
            ],
            'empty phone' => [[], ['phone' => '  '], null, []],
            'phone of the wrong type' => [[], ['phone' => ['+6281200000123']], null, []],
        ];
    }

    public function testKeyVersionIsPartOfEveryHash(): void
    {
        $this->transport->queue(FakeTransport::decision());

        $this->client(['hmacKeyVersion' => 'v2'])->evaluateOtpSend(['phone' => '+12025550123', 'account_id' => 'a', 'device_id' => 'd', 'ip' => self::IP]);

        $entities = $this->transport->lastJson()['entities'];
        self::assertSame('v2:6e21befaae1d54878c9f0d410ec6de31bbadc646f17710148b5a2d4bc51147c8', $entities['phone_hash']);
        foreach ($entities as $hash) {
            self::assertMatchesRegularExpression('/\Av2:[0-9a-f]{64}\z/', $hash);
        }
    }

    /**
     * @dataProvider signalCases
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed>|null $expectedSignals
     */
    public function testInvalidOptionalSignalsAreDroppedInsteadOfFailingTheRequest(array $params, ?array $expectedSignals, ?string $expectedChannel): void
    {
        $this->transport->queue(FakeTransport::decision());

        $decision = $this->client()->evaluateOtpSend($params + ['ip' => self::IP]);

        self::assertFalse($decision->isFailOpen());
        $body = $this->transport->lastJson();
        self::assertSame($expectedSignals, $body['signals'] ?? null);
        self::assertSame($expectedChannel, $body['attributes']['channel'] ?? null);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>|null, 2: string|null}>
     */
    public static function signalCases(): array
    {
        return [
            'malformed ja4' => [['ja4' => 'not-a-fingerprint'], null, null],
            'ja4 with a trailing newline' => [['ja4' => self::JA4 . "\nX"], null, null],
            'upper-case ja4 is not rewritten' => [['ja4' => strtoupper(self::JA4)], null, null],
            'ja4 of the wrong type' => [['ja4' => 123], null, null],
            'padded ja4 is trimmed' => [['ja4' => ' ' . self::JA4 . ' '], ['ja4' => self::JA4], null],
            'QUIC ja4' => [['ja4' => 'q13d0310h3_55b375c5d22e_cd85d2d88918'], ['ja4' => 'q13d0310h3_55b375c5d22e_cd85d2d88918'], null],
            'unknown attestation status drops the attestation' => [
                ['attestation' => ['status' => 'verified', 'provider' => 'play_integrity']],
                null,
                null,
            ],
            'attestation status of the wrong type' => [['attestation' => ['status' => true]], null, null],
            'attestation that is not an array' => [['attestation' => 'pass'], null, null],
            'unknown provider drops only the provider' => [
                ['attestation' => ['status' => 'pass', 'provider' => 'safetynet']],
                ['attestation' => ['status' => 'pass']],
                null,
            ],
            'missing status means none' => [
                ['attestation' => ['provider' => 'Firebase_App_Check']],
                ['attestation' => ['status' => 'none', 'provider' => 'firebase_app_check']],
                null,
            ],
            'unparsable verified_at is dropped' => [
                ['attestation' => ['status' => 'pass', 'provider' => 'custom', 'verified_at' => 'yesterday']],
                ['attestation' => ['status' => 'pass', 'provider' => 'custom']],
                null,
            ],
            'verified_at as DateTime' => [
                ['attestation' => ['status' => 'pass', 'verified_at' => new \DateTimeImmutable('2026-12-11T10:00:00+07:00')]],
                ['attestation' => ['status' => 'pass', 'verified_at' => '2026-12-11T03:00:00Z']],
                null,
            ],
            'verified_at as RFC 3339 with fraction' => [
                ['attestation' => ['status' => 'fail', 'verified_at' => '2026-12-11T03:00:00.123456Z']],
                ['attestation' => ['status' => 'fail', 'verified_at' => '2026-12-11T03:00:00Z']],
                null,
            ],
            'valid ja4 survives an invalid attestation' => [
                ['ja4' => self::JA4, 'attestation' => ['status' => 'maybe']],
                ['ja4' => self::JA4],
                null,
            ],
            'invalid channel slug is dropped' => [['channel' => 'sms/wa'], null, null],
            'channel of the wrong type is dropped' => [['channel' => 5], null, null],
            'channel is lower-cased' => [['channel' => ' WhatsApp '], null, 'whatsapp'],
        ];
    }

    public function testChannelsConstantListsWellKnownDeliveryChannelsWithoutLegacyWebOrMobile(): void
    {
        $expected = [
            'sms',
            'whatsapp',
            'telegram',
            'viber',
            'voice',
            'flashcall',
            'push',
            'rcs',
            'email',
            'line',
            'zalo',
            'wechat',
            'kakaotalk',
        ];
        self::assertSame($expected, Client::CHANNELS);
        self::assertNotContains('web', Client::CHANNELS);
        self::assertNotContains('mobile', Client::CHANNELS);

        $this->transport->always(FakeTransport::decision());
        $client = $this->client();

        foreach (Client::CHANNELS as $channel) {
            $decision = $client->evaluateOtpSend(['channel' => $channel, 'ip' => self::IP]);
            self::assertFalse($decision->isFailOpen());
            self::assertSame($channel, $this->transport->lastJson()['attributes']['channel'] ?? null);
        }
    }

    /**
     * @dataProvider channelCases
     *
     * @param mixed $channel
     */
    public function testChannelSlugNormalizationAndValidation($channel, ?string $expected): void
    {
        $this->transport->queue(FakeTransport::decision());

        $decision = $this->client()->evaluateOtpSend(['channel' => $channel, 'ip' => self::IP]);

        self::assertFalse($decision->isFailOpen());
        $body = $this->transport->lastJson();
        if ($expected === null) {
            self::assertArrayNotHasKey('attributes', $body);
        } else {
            self::assertSame(['channel' => $expected], $body['attributes']);
        }
    }

    /**
     * @return array<string, array{0: mixed, 1: string|null}>
     */
    public static function channelCases(): array
    {
        return [
            'well-known telegram' => ['telegram', 'telegram'],
            'well-known viber' => ['viber', 'viber'],
            'well-known flashcall' => ['flashcall', 'flashcall'],
            'well-known zalo' => ['zalo', 'zalo'],
            'well-known line' => ['line', 'line'],
            'custom short slug vk' => ['vk', 'vk'],
            'custom slug with hyphen' => ['telegram-gateway', 'telegram-gateway'],
            'custom slug with underscore' => ['whatsapp_business', 'whatsapp_business'],
            'custom slug with digit' => ['a0', 'a0'],
            'max length 32 chars' => ['a' . str_repeat('b', 31), 'a' . str_repeat('b', 31)],
            'uppercase normalized to lowercase' => ['Telegram', 'telegram'],
            'uppercase and padded normalized' => ['  Telegram-Gateway  ', 'telegram-gateway'],
            'legacy wire value web still matches slug' => ['web', 'web'],
            'legacy wire value mobile still matches slug' => ['mobile', 'mobile'],
            'too short single character' => ['a', null],
            'leading underscores rejected' => ['__empty__', null],
            'leading hyphen rejected' => ['-sms', null],
            'slash rejected' => ['sms/wa', null],
            'exclamation mark rejected' => ['sms!', null],
            'embedded space rejected' => ['sms wa', null],
            'embedded newline rejected' => ["sms\nwa", null],
            'digits only rejected' => ['123', null],
            'leading digit rejected' => ['1sms', null],
            'over max length 33 chars rejected' => ['a' . str_repeat('b', 32), null],
            'empty string rejected' => ['', null],
            'whitespace only rejected' => ['   ', null],
            'non-ASCII Cyrillic rejected' => ["\u{0442}\u{0435}\u{043B}\u{0435}\u{0433}\u{0440}\u{0430}\u{043C}", null],
            'non-ASCII accented letter rejected' => ["sms\u{00E9}", null],
            'non-string integer rejected' => [5, null],
            'non-string array rejected' => [['sms'], null],
        ];
    }

    /**
     * @dataProvider idempotencyKeys
     */
    public function testIdempotencyKeyIsAlwaysSafeForAHeader(string $prefix, string $key, ?string $expected): void
    {
        $this->transport->queue(FakeTransport::decision());

        $this->client(['idempotencyKeyPrefix' => $prefix])->evaluateOtpSend(['ip' => self::IP, 'idempotency_key' => $key]);

        $header = $this->transport->last()['headers']['Idempotency-Key'] ?? null;
        self::assertSame($expected, $header);
        if ($header !== null) {
            self::assertLessThanOrEqual(128, strlen($header));
            self::assertMatchesRegularExpression('/\A[\x21-\x7E][\x20-\x7E]*\z/', $header);
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string|null}>
     */
    public static function idempotencyKeys(): array
    {
        $long = str_repeat('k', 129);
        $injection = "otp-1\r\nX-Injected: 1";

        return [
            'plain key' => ['', 'otp-0001', 'otp-0001'],
            'key is trimmed' => ['', '  otp-0001 ', 'otp-0001'],
            'prefix is prepended' => ['tenant-a:', 'otp-0001', 'tenant-a:otp-0001'],
            'exactly 128 bytes' => ['', str_repeat('k', 128), str_repeat('k', 128)],
            'longer than 128 bytes' => ['', $long, hash('sha256', $long)],
            'prefix pushes it over 128 bytes' => ['tenant-a:', str_repeat('k', 120), 'tenant-a:' . hash('sha256', 'tenant-a:' . str_repeat('k', 120))],
            'CR LF injection' => ['', $injection, hash('sha256', $injection)],
            'CR LF injection with prefix' => ['p.', $injection, 'p.' . hash('sha256', 'p.' . $injection)],
            'non-ASCII' => ['', "\u{0437}\u{0430}\u{043A}\u{0430}\u{0437}-1", hash('sha256', "\u{0437}\u{0430}\u{043A}\u{0430}\u{0437}-1")],
            'control character' => ['', "otp\x00-1", hash('sha256', "otp\x00-1")],
            'empty key sends no header' => ['tenant-a:', '   ', null],
        ];
    }

    public function testSanitizedIdempotencyKeyIsStable(): void
    {
        $this->transport->always(FakeTransport::decision());
        $client = $this->client();
        $key = str_repeat('order-', 40);

        $client->evaluateOtpSend(['ip' => self::IP, 'idempotency_key' => $key]);
        $first = $this->transport->last()['headers']['Idempotency-Key'];
        $client->evaluateOtpSend(['ip' => self::IP, 'idempotency_key' => $key]);

        self::assertSame($first, $this->transport->last()['headers']['Idempotency-Key']);
    }

    /**
     * @dataProvider eventIds
     *
     * @param mixed $eventId
     */
    public function testEventIdIsAlwaysAcceptableToTheApi($eventId, string $expected): void
    {
        $this->transport->queue(FakeTransport::decision());

        $this->client()->evaluateOtpSend(['ip' => self::IP, 'event_id' => $eventId]);

        self::assertSame($expected, $this->transport->lastJson()['event_id']);
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function eventIds(): array
    {
        $long = str_repeat('e', 129);

        return [
            'plain' => ['otp-0001', 'otp-0001'],
            'integer' => [1234, '1234'],
            'trimmed' => [' otp-0001 ', 'otp-0001'],
            'UTF-8 is allowed' => ["\u{0437}\u{0430}\u{043A}\u{0430}\u{0437}-1", "\u{0437}\u{0430}\u{043A}\u{0430}\u{0437}-1"],
            'exactly 128 bytes' => [str_repeat('e', 128), str_repeat('e', 128)],
            'too long' => [$long, hash('sha256', $long)],
            'line break' => ["otp\r\n1", hash('sha256', "otp\r\n1")],
            'invalid UTF-8' => ["otp-\xC3\x28", hash('sha256', "otp-\xC3\x28")],
        ];
    }

    public function testParsesTheDecision(): void
    {
        $this->transport->queue(FakeTransport::decision([
            'decision' => 'challenge',
            'reasons' => ['velocity_phone_1h'],
            'degraded' => true,
            'degraded_components' => ['redis'],
        ]));

        $decision = $this->client()->evaluateOtpSend(['ip' => self::IP]);

        self::assertSame('challenge', $decision->getDecision());
        self::assertTrue($decision->isChallenge());
        self::assertFalse($decision->isAllow());
        self::assertFalse($decision->isBlock());
        self::assertSame(FakeTransport::DECISION_ID, $decision->getDecisionId());
        self::assertSame('2026-12-11.1', $decision->getRulesetVersion());
        self::assertSame('challenge', $decision->getShadowDecision());
        self::assertSame(
            [['rule_id' => 'otp_prefix_conversion_drop', 'action' => 'challenge', 'reason_code' => 'low_prefix_verify_rate']],
            $decision->getMatchedRules()
        );
        self::assertSame(['velocity_phone_1h'], $decision->getReasons());
        self::assertTrue($decision->isDegraded());
        self::assertSame(['redis'], $decision->getDegradedComponents());
        self::assertSame(['attestation_absent'], $decision->getDegradedSignals());
        self::assertSame(['ip_country_iso' => 'ID', 'asn' => 64496, 'net_type' => 'mobile', 'is_tor' => false], $decision->getEnrichment());
        self::assertFalse($decision->isFailOpen());
        self::assertNull($decision->getFailOpenReason());
        self::assertSame('challenge', ($decision->getRaw() ?? [])['decision']);

        $array = $decision->toArray();
        self::assertSame(
            ['decision', 'decision_id', 'shadow_decision', 'reasons', 'degraded', 'fail_open', 'raw', 'ruleset_version'],
            array_keys($array)
        );
        self::assertSame('2026-12-11.1', $array['ruleset_version']);
    }

    public function testBlockDecision(): void
    {
        $this->transport->queue(FakeTransport::decision(['decision' => 'block']));

        self::assertTrue($this->client()->evaluateOtpSend(['ip' => self::IP])->isBlock());
    }

    public function testMalformedOptionalDecisionFieldsFallBackSafely(): void
    {
        $this->transport->queue(FakeTransport::decision([
            'decision' => 'allow',
            'decision_id' => 'not-a-uuid',
            'ruleset_version' => 7,
            'shadow' => 'broken',
            'reasons' => 'broken',
        ]));

        $decision = $this->client()->evaluateOtpSend(['ip' => self::IP]);

        self::assertTrue($decision->isAllow());
        self::assertFalse($decision->isFailOpen());
        self::assertNull($decision->getDecisionId());
        self::assertNull($decision->getRulesetVersion());
        self::assertSame('allow', $decision->getShadowDecision());
        self::assertSame([], $decision->getReasons());
    }

    /**
     * @dataProvider invalidDecisionVerdicts
     */
    public function testEmptyOrUnknownDecisionFailsOpenWithoutTrippingBreaker(string $verdict): void
    {
        $this->transport->queue(
            FakeTransport::decision(['decision' => $verdict]),
            FakeTransport::decision(['decision' => $verdict])
        );
        $client = $this->client(['breakerFailureThreshold' => 1]);

        for ($i = 0; $i < 2; $i++) {
            $decision = $client->evaluateOtpSend(['ip' => self::IP]);

            self::assertTrue($decision->isAllow());
            self::assertTrue($decision->isFailOpen());
            self::assertTrue($decision->isDegraded());
            self::assertSame(Decision::REASON_INVALID_RESPONSE, $decision->getFailOpenReason());
            self::assertNull($decision->getDecisionId());
            self::assertNull($decision->getRulesetVersion());
            self::assertFalse($client->getCircuitBreaker()->isOpen(), 'empty/unknown verdict must not trip the breaker');
        }

        self::assertSame(2, $this->transport->count());
        self::assertCount(2, $this->logger->messages('warning'));

        $direct = Decision::fromResponse(['decision' => $verdict]);
        self::assertTrue($direct->isAllow());
        self::assertTrue($direct->isFailOpen());
        self::assertTrue($direct->isDegraded());
        self::assertSame(Decision::REASON_INVALID_RESPONSE, $direct->getFailOpenReason());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidDecisionVerdicts(): array
    {
        return [
            'empty string' => [''],
            'unknown foo' => ['foo'],
            'unknown quarantine' => ['quarantine'],
            'uppercase ALLOW' => ['ALLOW'],
        ];
    }

    public function testUnknownVerdictClosesHalfOpenBreakerAndReleasesAtomicProbeLease(): void
    {
        $atomicStore = new class implements AtomicStateStoreInterface {
            /**
             * @var array<string, int>
             */
            private array $items = [];

            public function get(string $key): ?int
            {
                return $this->items[$key] ?? null;
            }

            public function set(string $key, int $value, int $ttlSeconds): void
            {
                $this->items[$key] = $value;
            }

            public function delete(string $key): void
            {
                unset($this->items[$key]);
            }

            public function increment(string $key, int $ttlSeconds, int $maxValue): ?int
            {
                $current = $this->items[$key] ?? 0;
                $next = $current >= $maxValue ? $maxValue : $current + 1;
                $this->items[$key] = $next;

                return $next;
            }

            public function setIntMax(string $key, int $value, int $ttlSeconds): void
            {
                if (!isset($this->items[$key]) || $this->items[$key] < $value) {
                    $this->items[$key] = $value;
                }
            }

            public function acquireProbeLease(string $key, int $ttlSeconds): bool
            {
                if (isset($this->items[$key])) {
                    return false;
                }
                $this->items[$key] = 1;

                return true;
            }
        };

        $client = new Client(
            new Config(self::KEY, self::SECRET, ['breakerFailureThreshold' => 2]),
            $this->transport,
            $atomicStore,
            $this->logger
        );

        // Seed evaluate breaker into half-open state (open window ended 1 second ago).
        $evalBreaker = $client->getCircuitBreaker(CircuitBreaker::ROUTE_EVALUATE);
        $atomicStore->set($evalBreaker->getOpenUntilKey(), time() - 1, 60);
        $atomicStore->set($evalBreaker->getFailuresKey(), 1, 60);

        $this->transport->queue(
            FakeTransport::decision(['decision' => 'foo']),
            FakeTransport::decision(['decision' => 'block'])
        );

        // Half-open probe answers HTTP 200 with an unknown verdict: fail-open, but Argus is healthy,
        // so the breaker closes and releases the atomic probe lease.
        $probe = $client->evaluateOtpSend(['ip' => self::IP]);
        self::assertTrue($probe->isAllow());
        self::assertTrue($probe->isFailOpen());
        self::assertSame(Decision::REASON_INVALID_RESPONSE, $probe->getFailOpenReason());
        self::assertFalse($evalBreaker->isOpen());
        self::assertNull($atomicStore->get($evalBreaker->getOpenUntilKey()));
        self::assertNull($atomicStore->get($evalBreaker->getProbeKey()));
        self::assertNull($atomicStore->get($evalBreaker->getFailuresKey()));

        // Next call must reach Argus immediately rather than hitting a held probe lease.
        $next = $client->evaluateOtpSend(['ip' => self::IP]);
        self::assertTrue($next->isBlock());
        self::assertFalse($next->isFailOpen());
        self::assertSame(2, $this->transport->count());
    }

    public function testUnknownVerdictResetsConsecutiveFailureStreak(): void
    {
        $this->transport->queue(
            FakeTransport::problem(503, 'Service Unavailable'),
            FakeTransport::decision(['decision' => 'foo']),
            FakeTransport::problem(503, 'Service Unavailable')
        );
        $client = $this->client(['breakerFailureThreshold' => 2]);

        $first = $client->evaluateOtpSend(['ip' => self::IP]);
        self::assertSame('http_503', $first->getFailOpenReason());
        self::assertFalse($client->getCircuitBreaker()->isOpen());

        $second = $client->evaluateOtpSend(['ip' => self::IP]);
        self::assertSame(Decision::REASON_INVALID_RESPONSE, $second->getFailOpenReason());
        self::assertFalse($client->getCircuitBreaker()->isOpen());

        $third = $client->evaluateOtpSend(['ip' => self::IP]);
        self::assertSame('http_503', $third->getFailOpenReason());
        self::assertFalse($client->getCircuitBreaker()->isOpen(), 'unknown HTTP 200 verdict resets the failure streak');
        self::assertSame(3, $this->transport->count());
    }

    /**
     * @dataProvider failOpenResponses
     *
     * @param Response|\Throwable $response
     */
    public function testFailsOpenOnAnyBadAnswer($response, string $expectedReason, string $expectedLevel, string $expectedLog): void
    {
        $this->transport->queue($response);

        $decision = $this->client()->evaluateOtpSend(['phone' => '+6281200000123', 'ip' => self::IP]);

        self::assertTrue($decision->isAllow());
        self::assertTrue($decision->isFailOpen());
        self::assertTrue($decision->isDegraded());
        self::assertNull($decision->getDecisionId());
        self::assertNull($decision->getRulesetVersion());
        self::assertSame($expectedReason, $decision->getFailOpenReason());
        self::assertSame(
            ['decision' => 'allow', 'decision_id' => null, 'shadow_decision' => 'allow', 'reasons' => [], 'degraded' => true, 'fail_open' => true, 'raw' => null, 'ruleset_version' => null],
            $decision->toArray()
        );

        $messages = $this->logger->messages($expectedLevel);
        self::assertNotSame([], $messages, 'expected a "' . $expectedLevel . '" record');
        self::assertStringContainsString($expectedLog, $messages[0]);
        $this->assertLogsAreClean(['6281200000123']);
    }

    /**
     * @return array<string, array{0: Response|\Throwable, 1: string, 2: string, 3: string}>
     */
    public static function failOpenResponses(): array
    {
        return [
            'timeout' => [
                Response::transportError('curl error 28: Operation timed out after 500 milliseconds'),
                'transport_error',
                'warning',
                'Argus /v1/evaluate fail-open: type=otp.send http=0 err=curl error 28',
            ],
            'transport throws an exception' => [
                new \RuntimeException('socket closed, request was {"phone":"+6281200000123"}'),
                'transport_error',
                'warning',
                'Argus /v1/evaluate fail-open: type=otp.send http=0 err=transport exception: RuntimeException',
            ],
            'transport throws an error' => [
                new \TypeError('boom'),
                'transport_error',
                'warning',
                'http=0 err=transport exception: TypeError',
            ],
            'HTTP 500' => [
                FakeTransport::problem(500, 'Internal Server Error'),
                'http_500',
                'warning',
                'Argus /v1/evaluate fail-open: type=otp.send http=500 err=Internal Server Error',
            ],
            'HTTP 503 with an HTML body' => [
                new Response(503, ['Content-Type' => 'text/html'], '<html>upstream +6281200000123 unavailable</html>'),
                'http_503',
                'warning',
                'Argus /v1/evaluate fail-open: type=otp.send http=503 err=',
            ],
            'redirect is never followed' => [
                new Response(302, ['Location' => 'https://elsewhere.example.com/']),
                'http_302',
                'warning',
                'http=302',
            ],
            '200 that is not JSON' => [
                new Response(200, [], 'OK'),
                'invalid_response',
                'warning',
                'Argus /v1/evaluate fail-open: type=otp.send http=200 err=response is not a decision',
            ],
            '200 without a decision' => [
                new Response(200, [], '{"status":"ok"}'),
                'invalid_response',
                'warning',
                'response is not a decision',
            ],
            'HTTP 422' => [
                FakeTransport::problem(422, 'Validation failed', [['field' => 'attributes.phone_prefix', 'code' => 'pii_rejected', 'message' => 'prefix +6281200000123 is too long']]),
                'http_422',
                'error',
                'Argus /v1/evaluate fail-open: type=otp.send http=422 err=Validation failed [attributes.phone_prefix:pii_rejected]',
            ],
            'HTTP 409' => [
                FakeTransport::problem(409, 'Idempotency key reused with a different payload'),
                'http_409',
                'error',
                'http=409 err=Idempotency key reused',
            ],
            'HTTP 401' => [
                FakeTransport::problem(401, 'Unauthorized'),
                'http_401',
                'error',
                'check baseUrl and apiKey',
            ],
            'HTTP 429' => [
                FakeTransport::problem(429, 'Too Many Requests', [], ['Retry-After' => '1']),
                'rate_limited',
                'warning',
                'Argus /v1/evaluate fail-open: type=otp.send http=429 err=Too Many Requests',
            ],
        ];
    }

    public function testClockSkewGetsAnActionableLogRecord(): void
    {
        $this->transport->queue(FakeTransport::problem(422, 'Validation failed', [['field' => 'occurred_at', 'code' => 'out_of_range', 'message' => 'x']]));

        $decision = $this->client()->evaluateOtpSend(['ip' => self::IP]);

        self::assertSame('http_422', $decision->getFailOpenReason());
        $errors = $this->logger->messages('error');
        self::assertCount(1, $errors);
        self::assertStringContainsString('[occurred_at:out_of_range]', $errors[0]);
        self::assertStringContainsString('clock of this host', $errors[0]);
        self::assertStringContainsString('argus-doctor', $errors[0]);
    }

    /**
     * @dataProvider invalidIps
     *
     * @param mixed $ip
     */
    public function testSkipsTheRequestWithoutAValidIp($ip): void
    {
        $decision = $this->client()->evaluateOtpSend(['phone' => '+6281200000123', 'ip' => $ip]);

        self::assertTrue($decision->isFailOpen());
        self::assertSame(Decision::REASON_INVALID_IP, $decision->getFailOpenReason());
        self::assertSame(0, $this->transport->count());
        self::assertSame(['Argus /v1/evaluate skipped: invalid or missing client IP'], $this->logger->messages('warning'));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidIps(): array
    {
        return [
            'missing' => [null],
            'empty' => [''],
            'host name' => ['example.com'],
            'with port' => ['203.0.113.7:443'],
            'CIDR' => ['203.0.113.0/24'],
            'forwarded list' => ['203.0.113.7, 198.51.100.2'],
            'bracketed IPv6' => ['[2001:db8::1]'],
            'array' => [['203.0.113.7']],
        ];
    }

    public function testAcceptsIpv6AndTrimsTheAddress(): void
    {
        $this->transport->always(FakeTransport::decision());
        $client = $this->client();

        $client->evaluateOtpSend(['ip' => ' 2001:db8::1 ']);
        self::assertSame('2001:db8::1', $this->transport->lastJson()['ip']);

        $client->evaluateOtpSend(['ip' => '::ffff:203.0.113.7']);
        self::assertSame('::ffff:203.0.113.7', $this->transport->lastJson()['ip']);
    }

    public function testIpResolverSuppliesTheAddressWhenNoneIsPassed(): void
    {
        $this->transport->always(FakeTransport::decision());
        $client = $this->client();
        $client->setIpResolver(static function (): string {
            return '198.51.100.23';
        });

        $client->evaluateOtpSend([]);
        self::assertSame('198.51.100.23', $this->transport->lastJson()['ip']);

        $client->evaluateOtpSend(['ip' => self::IP]);
        self::assertSame(self::IP, $this->transport->lastJson()['ip'], 'an explicit address wins');

        $client->setIpResolver(static function (): string {
            throw new \RuntimeException('no request');
        });
        self::assertSame(Decision::REASON_INVALID_IP, $client->evaluateOtpSend([])->getFailOpenReason());

        $client->setIpResolver(null);
        self::assertSame(Decision::REASON_INVALID_IP, $client->evaluateOtpSend([])->getFailOpenReason());
    }

    public function testRejectsAnUnsupportedEventTypeLocally(): void
    {
        $decision = $this->client()->evaluate('otp.verify', ['ip' => self::IP]);

        self::assertSame(Decision::REASON_INVALID_EVENT_TYPE, $decision->getFailOpenReason());
        self::assertSame(0, $this->transport->count());
    }

    public function testDisabledClientNeverTouchesTheNetwork(): void
    {
        $client = new Client(Config::disabled(), $this->transport, $this->store, $this->logger);

        $decision = $client->evaluateOtpSend(['phone' => '+6281200000123', 'ip' => self::IP]);

        self::assertTrue($decision->isAllow());
        self::assertTrue($decision->isFailOpen());
        self::assertSame(Decision::REASON_DISABLED, $decision->getFailOpenReason());
        self::assertSame(0, $this->transport->count());
        self::assertSame([], $this->logger->records);
        self::assertNull($client->getHasher());
    }

    public function testConfiguredTimeoutsReachTheTransport(): void
    {
        $this->transport->always(FakeTransport::decision());

        $this->client(['connectTimeoutMs' => 700, 'timeoutMs' => 1000])->evaluateOtpSend(['ip' => self::IP]);
        self::assertSame([700, 1000], [$this->transport->last()['connectTimeoutMs'], $this->transport->last()['timeoutMs']]);

        $this->client(['connectTimeoutMs' => 0, 'timeoutMs' => 0])->evaluateOtpSend(['ip' => self::IP]);
        self::assertSame([20, 20], [$this->transport->last()['connectTimeoutMs'], $this->transport->last()['timeoutMs']], 'zero would mean "no timeout" to cURL');

        $this->client(['connectTimeoutMs' => 900, 'timeoutMs' => 400])->evaluateOtpSend(['ip' => self::IP]);
        self::assertSame([400, 400], [$this->transport->last()['connectTimeoutMs'], $this->transport->last()['timeoutMs']]);
    }

    public function testBaseUrlWithAPathPrefix(): void
    {
        $this->transport->always(FakeTransport::decision());

        $this->client(['baseUrl' => 'https://gateway.example.com/argus/'])->evaluateOtpSend(['ip' => self::IP]);

        self::assertSame('https://gateway.example.com/argus/v1/evaluate', $this->transport->last()['url']);
    }

    public function testBreakerOpensAfterConsecutiveFailuresAndSkipsTheNetwork(): void
    {
        $this->transport->always(Response::transportError('curl error 7: connection refused'));
        $client = $this->client(['breakerFailureThreshold' => 3, 'breakerOpenSeconds' => 30]);

        for ($i = 0; $i < 3; $i++) {
            self::assertSame('transport_error', $client->evaluateOtpSend(['ip' => self::IP])->getFailOpenReason());
        }
        self::assertSame(3, $this->transport->count());
        self::assertTrue($client->getCircuitBreaker()->isOpen());

        $decision = $client->evaluateLoginAttempt(['ip' => self::IP]);
        self::assertSame(Decision::REASON_BREAKER_OPEN, $decision->getFailOpenReason());
        self::assertTrue($decision->isAllow());
        self::assertSame(3, $this->transport->count(), 'no request while the breaker is open');
        self::assertStringContainsString('circuit breaker opened for 30 s', implode("\n", $this->logger->messages('warning')));
    }

    public function testASuccessBetweenFailuresKeepsTheBreakerClosed(): void
    {
        $failure = FakeTransport::problem(503, 'Service Unavailable');
        $this->transport->queue($failure, $failure, FakeTransport::decision(), $failure, $failure);
        $client = $this->client(['breakerFailureThreshold' => 3]);

        for ($i = 0; $i < 5; $i++) {
            $client->evaluateOtpSend(['ip' => self::IP]);
        }

        self::assertFalse($client->getCircuitBreaker()->isOpen());
        self::assertSame(5, $this->transport->count());
    }

    public function testValidationErrorsDoNotOpenTheBreaker(): void
    {
        $this->transport->always(FakeTransport::problem(422, 'Validation failed'));
        $client = $this->client(['breakerFailureThreshold' => 2]);

        for ($i = 0; $i < 6; $i++) {
            $client->evaluateOtpSend(['ip' => self::IP]);
        }

        self::assertFalse($client->getCircuitBreaker()->isOpen());
        self::assertSame(6, $this->transport->count());
    }

    /**
     * @dataProvider misconfigurationStatuses
     */
    public function testConfigurationErrorOpensTheBreakerAfterConsecutiveThresholdAndIsLoud(int $status): void
    {
        $this->transport->always(FakeTransport::problem($status, 'Rejected'));
        $client = $this->client(['breakerMisconfigOpenSeconds' => 120]);

        $first = $client->evaluateOtpSend(['ip' => self::IP]);
        self::assertSame('http_' . $status, $first->getFailOpenReason());
        self::assertFalse($client->getCircuitBreaker()->isOpen(), 'a single 401/403/404 must not trip the breaker by default');
        self::assertSame(1, $this->transport->count());

        $second = $client->evaluateOtpSend(['ip' => self::IP]);
        self::assertSame('http_' . $status, $second->getFailOpenReason());
        self::assertTrue($client->getCircuitBreaker()->isOpen(), 'two consecutive 401/403/404 responses open the breaker');
        self::assertSame(2, $this->transport->count());
        self::assertEqualsWithDelta(120, $client->getCircuitBreaker()->getRemainingOpenSeconds(), 1);

        $third = $client->evaluateOtpSend(['ip' => self::IP]);
        self::assertSame(Decision::REASON_BREAKER_OPEN, $third->getFailOpenReason());
        self::assertSame(2, $this->transport->count(), 'a rejected key is not retried while the breaker is open');

        $errors = $this->logger->messages('error');
        self::assertCount(2, $errors);
        self::assertStringContainsString('http=' . $status, $errors[0]);
        self::assertStringContainsString('Argus rejected the request with HTTP ' . $status . ': check baseUrl and apiKey', $errors[0]);
        self::assertStringContainsString('Argus rejected the request with HTTP ' . $status . ': check baseUrl and apiKey', $errors[1]);
        self::assertStringContainsString('next attempt in 120 s', $errors[1]);
        $this->assertLogsAreClean();
    }

    public function testInterveningSuccessResetsMisconfigurationStreakAndThresholdIsConfigurable(): void
    {
        $this->transport->queue(
            FakeTransport::problem(401, 'Unauthorized'),
            FakeTransport::decision(),
            FakeTransport::problem(401, 'Unauthorized')
        );
        $client = $this->client();

        self::assertSame('http_401', $client->evaluateOtpSend(['ip' => self::IP])->getFailOpenReason());
        self::assertFalse($client->evaluateOtpSend(['ip' => self::IP])->isFailOpen());
        self::assertSame('http_401', $client->evaluateOtpSend(['ip' => self::IP])->getFailOpenReason());
        self::assertFalse($client->getCircuitBreaker()->isOpen(), 'an intervening 200 resets the misconfiguration streak');

        // Custom threshold = 1 trips on the first misconfiguration response.
        $this->transport->always(FakeTransport::problem(403, 'Forbidden'));
        $strictClient = $this->client([
            'baseUrl' => 'https://strict-misconfig.example.com',
            'breakerMisconfigurationThreshold' => 1,
            'breakerMisconfigOpenSeconds' => 90,
        ]);
        self::assertSame('http_403', $strictClient->evaluateOtpSend(['ip' => self::IP])->getFailOpenReason());
        self::assertTrue($strictClient->getCircuitBreaker()->isOpen());
        self::assertEqualsWithDelta(90, $strictClient->getCircuitBreaker()->getRemainingOpenSeconds(), 1);
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function misconfigurationStatuses(): array
    {
        return ['unauthorized' => [401], 'forbidden' => [403], 'wrong base URL' => [404]];
    }

    /**
     * @dataProvider retryAfterValues
     */
    public function testRateLimitRespectsRetryAfter(?string $retryAfter, int $expectedSeconds): void
    {
        $headers = $retryAfter === null ? [] : ['Retry-After' => $retryAfter];
        $this->transport->always(FakeTransport::problem(429, 'Too Many Requests', [], $headers));
        $client = $this->client();

        $first = $client->evaluateOtpSend(['ip' => self::IP]);
        $second = $client->evaluateOtpSend(['ip' => self::IP]);

        self::assertSame(Decision::REASON_RATE_LIMITED, $first->getFailOpenReason());
        self::assertSame(Decision::REASON_BREAKER_OPEN, $second->getFailOpenReason());
        self::assertSame(1, $this->transport->count());
        self::assertEqualsWithDelta($expectedSeconds, $client->getCircuitBreaker()->getRemainingOpenSeconds(), 1);
    }

    /**
     * @return array<string, array{0: string|null, 1: int}>
     */
    public static function retryAfterValues(): array
    {
        return [
            'seconds' => ['7', 7],
            'missing header' => [null, 1],
            'zero' => ['0', 1],
            'garbage' => ['soon', 1],
            'negative' => ['-5', 1],
            'default cap is 30 seconds' => ['86400', 30],
            'HTTP date' => [gmdate('D, d M Y H:i:s \G\M\T', time() + 20), 20],
            'HTTP date capped at 30 seconds' => [gmdate('D, d M Y H:i:s \G\M\T', time() + 120), 30],
        ];
    }

    public function testRateLimitRespectsConfiguredBreakerMaxRetryAfter(): void
    {
        $this->transport->always(FakeTransport::problem(429, 'Too Many Requests', [], ['Retry-After' => '180']));

        $custom = $this->client(['breakerMaxRetryAfter' => 120]);
        $custom->evaluateOtpSend(['ip' => self::IP]);
        self::assertEqualsWithDelta(120, $custom->getCircuitBreaker()->getRemainingOpenSeconds(), 1);

        $maxed = $this->client(['baseUrl' => 'https://max-retry.example.com', 'breakerMaxRetryAfter' => 9999]);
        $this->transport->always(FakeTransport::problem(429, 'Too Many Requests', [], ['Retry-After' => '86400']));
        $maxed->evaluateOtpSend(['ip' => self::IP]);
        self::assertEqualsWithDelta(300, $maxed->getCircuitBreaker()->getRemainingOpenSeconds(), 1);
    }

    public function testStrictPsr16StoreWorksForAllRoutesWithoutReservedCharacters(): void
    {
        $cache = new ArrayCache();
        $cache->strictKeys = true;
        $client = new Client(
            new Config(self::KEY, self::SECRET, ['breakerFailureThreshold' => 2]),
            $this->transport,
            new Psr16StateStore($cache),
            $this->logger
        );

        $this->transport->queue(
            FakeTransport::problem(429, 'Too Many Requests', [], ['Retry-After' => '20']),
            FakeTransport::problem(503, 'Service Unavailable'),
            FakeTransport::problem(503, 'Service Unavailable'),
            FakeTransport::problem(404, 'Not Found'),
            FakeTransport::problem(404, 'Not Found')
        );

        $client->evaluateOtpSend(['ip' => self::IP]);
        $client->recordOtpVerify(FakeTransport::DECISION_ID);
        $client->recordOtpVerify(FakeTransport::DECISION_ID);
        $client->netIntel('8.8.8.8');
        $client->netIntel('8.8.8.8');

        self::assertTrue($client->getCircuitBreaker(CircuitBreaker::ROUTE_EVALUATE)->isOpen());
        self::assertTrue($client->getCircuitBreaker(CircuitBreaker::ROUTE_EVENTS)->isOpen());
        self::assertTrue($client->getCircuitBreaker(CircuitBreaker::ROUTE_NETINTEL)->isOpen());
        self::assertSame([], $cache->rejectedKeys);
        self::assertNotSame([], $cache->keys);

        foreach ($cache->keys as $key) {
            self::assertMatchesRegularExpression('/\A[A-Za-z0-9_.]{1,64}\z/', $key);
            self::assertFalse(strpbrk($key, '{}()/\\@:'));
        }
    }

    public function testNeverThrowsWhateverHappensInside(): void
    {
        $this->transport->always(FakeTransport::decision());
        $exploding = new class {
            public function __toString(): string
            {
                throw new \LogicException('cannot stringify, phone +6281200000123');
            }
        };

        $decision = $this->client()->evaluateOtpSend(['phone' => $exploding, 'ip' => self::IP]);

        self::assertTrue($decision->isAllow());
        self::assertTrue($decision->isFailOpen());
        self::assertSame(Decision::REASON_INTERNAL_ERROR, $decision->getFailOpenReason());
        self::assertSame('internal_error', $decision->getFailOpenReason());
        self::assertSame(Decision::REASON_INTERNAL_ERROR, Decision::REASON_EXCEPTION);
        $errors = $this->logger->messages('error');
        self::assertCount(1, $errors);
        self::assertStringContainsString('Argus /v1/evaluate fail-open: http=0 err=unexpected LogicException at ', $errors[0]);
        $this->assertLogsAreClean(['6281200000123', 'cannot stringify']);
    }

    public function testAThrowingLoggerCannotBreakTheCall(): void
    {
        $this->transport->queue(Response::transportError('down'), FakeTransport::decision(['decision' => 'block']));
        $client = new Client(
            new Config(self::KEY, self::SECRET),
            $this->transport,
            $this->store,
            static function (): void {
                throw new \RuntimeException('log disk is full');
            }
        );

        self::assertTrue($client->evaluateOtpSend(['ip' => self::IP])->isFailOpen());
        self::assertTrue($client->evaluateOtpSend(['ip' => self::IP])->isBlock());
    }

    public function testAThrowingPhoneNormalizerOnlyCostsThePhoneSignals(): void
    {
        $this->transport->queue(FakeTransport::decision());
        $normalizer = new class implements PhoneNormalizerInterface {
            public function normalize(string $raw, ?string $defaultCountryIso = null): ?string
            {
                throw new \RuntimeException('metadata missing');
            }
        };
        $client = new Client(new Config(self::KEY, self::SECRET), $this->transport, $this->store, $this->logger, $normalizer);

        $decision = $client->evaluateOtpSend(['phone' => '+6281200000123', 'account_id' => 'u-1', 'ip' => self::IP]);

        self::assertFalse($decision->isFailOpen());
        $body = $this->transport->lastJson();
        self::assertSame(['account_hash'], array_keys($body['entities']));
        self::assertArrayNotHasKey('attributes', $body);
    }

    public function testACustomNormalizerMustReturnStrictE164(): void
    {
        $this->transport->always(FakeTransport::decision());
        $normalizer = new class implements PhoneNormalizerInterface {
            public ?string $result = null;

            /**
             * @var list<string|null>
             */
            public array $hints = [];

            public function normalize(string $raw, ?string $defaultCountryIso = null): ?string
            {
                $this->hints[] = $defaultCountryIso;

                return $this->result;
            }
        };
        $client = new Client(
            new Config(self::KEY, self::SECRET, ['defaultCountryIso' => 'TH']),
            $this->transport,
            $this->store,
            $this->logger,
            $normalizer
        );

        $normalizer->result = '0812 000 0123';
        $client->evaluateOtpSend(['phone' => 'x', 'ip' => self::IP]);
        self::assertArrayNotHasKey('entities', $this->transport->lastJson());

        $normalizer->result = '+6281200000123';
        $client->evaluateOtpSend(['phone' => 'x', 'phone_country_iso' => 'ID', 'ip' => self::IP]);
        self::assertSame(self::PHONE_HASH_ID, $this->transport->lastJson()['entities']['phone_hash']);
        self::assertSame(['TH', 'ID'], $normalizer->hints);
        self::assertSame('+6281200000123', $client->normalizePhone('anything'));
    }

    public function testNormalizePhoneUsesTheConfiguredDefaultCountry(): void
    {
        self::assertSame('+6281200000123', $this->client(['defaultCountryIso' => 'ID'])->normalizePhone('0812-0000-0123'));
        self::assertNull($this->client()->normalizePhone('0812-0000-0123'));
        self::assertSame('+79000000123', $this->client()->normalizePhone('89000000123', 'RU'));
    }

    public function testDebugOutputContainsNoSecrets(): void
    {
        $client = $this->client();

        ob_start();
        var_dump($client);
        $dump = (string) ob_get_clean();

        self::assertStringNotContainsString(self::KEY, $dump);
        self::assertStringNotContainsString(self::SECRET, $dump);
        self::assertStringContainsString(Client::VERSION, $dump);
    }

    public function testRefusesSerialization(): void
    {
        $client = $this->client();

        try {
            serialize($client);
            self::fail('Expected LogicException');
        } catch (\LogicException $e) {
            self::assertStringNotContainsString(self::KEY, $e->getMessage());
            self::assertStringNotContainsString(self::SECRET, $e->getMessage());
        }

        $this->expectException(\LogicException::class);
        unserialize('O:' . strlen(Client::class) . ':"' . Client::class . '":0:{}');
    }

    public function testVersionIsSemantic(): void
    {
        self::assertMatchesRegularExpression('/\A[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?\z/', Client::VERSION);
    }
}
