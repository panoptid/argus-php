<?php

declare(strict_types=1);

namespace Panoptid\Argus\Tests\Yii2;

use Panoptid\Argus\CircuitBreaker\CircuitBreaker;
use Panoptid\Argus\CircuitBreaker\InMemoryStateStore;
use Panoptid\Argus\Client;
use Panoptid\Argus\Phone\PhoneNormalizerInterface;
use Panoptid\Argus\Tests\Support\FakeTransport;
use Panoptid\Argus\Tests\Support\TestCase;
use Panoptid\Argus\Transport\Response;
use Panoptid\Argus\Yii2\ArgusClient;
use Panoptid\Argus\Yii2\YiiCacheStateStore;
use Yii;
use yii\base\Component;
use yii\base\InvalidConfigException;
use yii\caching\ArrayCache;
use yii\caching\Cache;
use yii\helpers\VarDumper;
use yii\log\Logger;
use yii\web\Application;
use yii\web\ErrorHandler;

/**
 * Runs the Yii2 component inside a real yii\web\Application.
 */
final class ArgusClientTest extends TestCase
{
    private const KEY = 'arg_test_0123456789abcdef';
    private const SECRET = 'argus-php-golden-test-secret';
    private const REMOTE_ADDR = '198.51.100.23';
    private const ID = FakeTransport::DECISION_ID;
    private const PHONE_HASH_RU = 'v1:85d10cb7d836c7b91f600b33d29312f85423805c8a62fc6ea4548a94ba78a603';
    private const FAIL_OPEN = [
        'decision' => 'allow',
        'decision_id' => null,
        'shadow_decision' => 'allow',
        'reasons' => [],
        'degraded' => true,
        'fail_open' => true,
        'raw' => null,
        'ruleset_version' => null,
    ];

    private FakeTransport $transport;

    /**
     * @var mixed
     */
    private $previousRemoteAddr;

    protected function setUp(): void
    {
        parent::setUp();

        if (!class_exists(Application::class)) {
            self::markTestSkipped('yiisoft/yii2 is not installed.');
        }

        $this->transport = new FakeTransport();
        $this->previousRemoteAddr = $_SERVER['REMOTE_ADDR'] ?? null;
        $_SERVER['REMOTE_ADDR'] = self::REMOTE_ADDR;
        Yii::setLogger(new Logger());
    }

    protected function tearDown(): void
    {
        if ($this->previousRemoteAddr === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $this->previousRemoteAddr;
        }
        Yii::$app = null;
        Yii::setLogger(new Logger());

        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $argus Component configuration on top of the test defaults.
     * @param array<string, mixed> $components Extra or replacement application components.
     */
    private function app(array $argus = [], array $components = []): Application
    {
        return new Application([
            'id' => 'argus-php-test',
            'basePath' => dirname(__DIR__),
            'vendorPath' => dirname(__DIR__, 2) . '/vendor',
            'components' => $components + [
                'request' => [
                    'cookieValidationKey' => 'argus-php-test',
                    'scriptFile' => dirname(__DIR__) . '/index.php',
                    'scriptUrl' => '/index.php',
                ],
                'cache' => ['class' => ArrayCache::class],
                'argus' => $argus + [
                    'class' => ArgusClient::class,
                    'apiKey' => self::KEY,
                    'hmacSecret' => self::SECRET,
                    'transport' => $this->transport,
                ],
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $argus
     * @param array<string, mixed> $components
     */
    private function argus(array $argus = [], array $components = []): ArgusClient
    {
        $component = $this->app($argus, $components)->get('argus');
        self::assertInstanceOf(ArgusClient::class, $component);

        return $component;
    }

    /**
     * @return list<array{level: int, category: string, message: string}>
     */
    private function logs(?int $level = null): array
    {
        $records = [];
        foreach (Yii::getLogger()->messages as $message) {
            if (strpos((string) $message[2], 'ArgusClient::') === false) {
                continue;
            }
            if ($level === null || $message[1] === $level) {
                $records[] = ['level' => (int) $message[1], 'category' => (string) $message[2], 'message' => (string) $message[0]];
            }
        }

        return $records;
    }

    public function testIsAnOrdinaryApplicationComponent(): void
    {
        $argus = $this->argus();

        self::assertInstanceOf(Component::class, $argus);
        self::assertSame($argus, Yii::$app->get('argus'));
        self::assertTrue(Yii::$app->has('argus', true));
    }

    public function testKeepsThePublicPropertiesOfTheSingleFileComponent(): void
    {
        $defaults = (new \ReflectionClass(ArgusClient::class))->getDefaultProperties();
        $expected = [
            'baseUrl' => 'https://api.panoptid.online',
            'apiKey' => '',
            'hmacSecret' => '',
            'hmacKeyVersion' => 'v1',
            'enabled' => true,
            'phonePrefixDigits' => 5,
            'defaultCountryIso' => null,
            'connectTimeoutMs' => 300,
            'timeoutMs' => 500,
            'eventsTimeoutMs' => 1000,
            'breakerFailureThreshold' => 5,
            'breakerOpenSeconds' => 15,
        ];
        foreach ($expected as $name => $value) {
            $property = new \ReflectionProperty(ArgusClient::class, $name);
            self::assertTrue($property->isPublic(), $name . ' must stay public');
            self::assertSame($value, $defaults[$name], $name);
        }

        $type = (new \ReflectionProperty(ArgusClient::class, 'defaultCountryIso'))->getType();
        self::assertInstanceOf(\ReflectionNamedType::class, $type);
        self::assertSame('string', $type->getName());
        self::assertTrue($type->allowsNull(), 'defaultCountryIso is ?string so that it can be switched off');
    }

    public function testKeepsThePublicMethodsOfTheSingleFileComponent(): void
    {
        $methods = [
            'evaluateOtpSend' => 'array',
            'evaluateLoginAttempt' => 'array',
            'recordOtpVerify' => 'bool',
            'recordOtpSendFailed' => 'bool',
            'recordLoginSucceeded' => 'bool',
            'recordLoginFailed' => 'bool',
            'recordFraudConfirmed' => 'bool',
            'recordFalsePositive' => 'bool',
            'recordOutcome' => 'bool',
            'normalizeE164' => 'string',
            'safePhonePrefix' => 'string',
            'resolveCountryIso' => 'string',
            'hmacEntity' => 'string',
            'netIntel' => 'array',
            'getCoreClient' => Client::class,
        ];
        foreach ($methods as $name => $returnType) {
            $method = new \ReflectionMethod(ArgusClient::class, $name);
            self::assertTrue($method->isPublic(), $name);
            $type = $method->getReturnType();
            self::assertInstanceOf(\ReflectionNamedType::class, $type, $name);
            self::assertSame($returnType, $type->getName(), $name);
        }
    }

    public function testContextPassesThroughAndIsSanitized(): void
    {
        $this->transport->queue(FakeTransport::decision());
        $result = $this->argus()->evaluateOtpSend([
            'ip' => '203.0.113.10',
            'context' => [
                'Brand' => 'Acme',
                'sms_code' => '482910',
                'flow' => 'signup',
            ],
        ]);
        self::assertSame('allow', $result['decision']);
        self::assertSame(
            ['context' => ['brand' => 'acme', 'flow' => 'signup']],
            $this->transport->lastJson()['attributes']
        );
    }

    /**
     * @dataProvider invalidConfigurations
     *
     * @param array<string, mixed> $config
     */
    public function testStrictConfigRejectsAnInvalidEnabledComponentInInit(array $config, string $expectedMessage): void
    {
        try {
            $this->argus($config + ['strictConfig' => true]);
            self::fail('Expected yii\base\InvalidConfigException');
        } catch (InvalidConfigException $e) {
            self::assertSame($expectedMessage, $e->getMessage());
            self::assertStringNotContainsString(self::KEY, $e->getMessage());
            self::assertStringNotContainsString(self::SECRET, $e->getMessage());
        }
    }

    /**
     * @dataProvider invalidConfigurations
     *
     * @param array<string, mixed> $config
     */
    public function testAnInvalidEnabledComponentFailsOpenAndLogsOnceByDefault(array $config, string $expectedMessage): void
    {
        $argus = $this->argus($config);

        self::assertSame(self::FAIL_OPEN, $argus->evaluateOtpSend(['phone' => '+79000000123']));
        self::assertSame(self::FAIL_OPEN, $argus->evaluateLoginAttempt(['account_id' => 7]));
        self::assertFalse($argus->recordOtpVerify(self::ID));
        self::assertNull($argus->netIntel('8.8.8.8'));
        self::assertNull($argus->lookup('8.8.8.8'));
        self::assertSame(0, $this->transport->count());

        $logs = $this->logs(Logger::LEVEL_ERROR);
        self::assertCount(1, $logs, 'one error, not one per call');
        self::assertSame(ArgusClient::class . '::config', $logs[0]['category']);
        self::assertStringStartsWith($expectedMessage . ' Argus is disabled:', $logs[0]['message']);
        self::assertStringContainsString('strictConfig', $logs[0]['message']);
        self::assertStringNotContainsString(self::KEY, $logs[0]['message']);
        self::assertStringNotContainsString(self::SECRET, $logs[0]['message']);
    }

    /**
     * @dataProvider strictValues
     *
     * @param mixed $strict
     */
    public function testStrictConfigAcceptsTheUsualFlagSpellings($strict): void
    {
        $this->expectException(InvalidConfigException::class);

        $this->argus(['apiKey' => '', 'strictConfig' => $strict]);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function strictValues(): array
    {
        return [
            'true' => [true],
            'one' => [1],
            'string one' => ['1'],
            'string true' => ['true'],
        ];
    }

    public function testStrictConfigIsOffByDefault(): void
    {
        $defaults = (new \ReflectionClass(ArgusClient::class))->getDefaultProperties();

        self::assertFalse($defaults['strictConfig']);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidConfigurations(): array
    {
        return [
            'missing api key' => [['apiKey' => ''], 'ArgusClient requires apiKey and hmacSecret when enabled.'],
            'missing secret' => [['hmacSecret' => ''], 'ArgusClient requires apiKey and hmacSecret when enabled.'],
            'getenv() returned false' => [['apiKey' => false], 'ArgusClient requires apiKey and hmacSecret when enabled.'],
            'null secret' => [['hmacSecret' => null], 'ArgusClient requires apiKey and hmacSecret when enabled.'],
            'bad key version' => [['hmacKeyVersion' => '1'], 'ArgusClient::hmacKeyVersion must match ^v[1-9][0-9]*$.'],
            'plain http' => [
                ['baseUrl' => 'http://argus.example.com'],
                'ArgusClient: Argus baseUrl must use https://. Plain http:// is accepted only for localhost, 127.0.0.1 and [::1].',
            ],
            'unparsable timeout' => [['timeoutMs' => 'fast'], 'ArgusClient: Argus timeoutMs must be an integer.'],
        ];
    }

    /**
     * @dataProvider disabledValues
     *
     * @param mixed $enabled
     */
    public function testADisabledComponentNeverThrowsAndNeverCallsArgus($enabled): void
    {
        $argus = $this->argus([
            'enabled' => $enabled,
            'apiKey' => false,
            'hmacSecret' => null,
            'baseUrl' => 'http://not-configured.example.com',
            'hmacKeyVersion' => '',
        ]);

        self::assertSame(self::FAIL_OPEN, $argus->evaluateOtpSend(['phone' => '+79000000123', 'ip' => '203.0.113.7']));
        self::assertSame(self::FAIL_OPEN, $argus->evaluateLoginAttempt(['account_id' => 7]));
        self::assertFalse($argus->recordOtpVerify(self::ID));
        self::assertNull($argus->netIntel('8.8.8.8'));
        self::assertNull($argus->lookup('8.8.8.8'));
        self::assertSame('', $argus->hmacEntity('phone', '+79000000123'));
        self::assertSame(0, $this->transport->count());
        self::assertSame([], $this->logs());
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function disabledValues(): array
    {
        return [
            'false' => [false],
            'zero' => [0],
            'string 0 from the environment' => ['0'],
            'string false from the environment' => ['false'],
            'empty string' => [''],
            'null' => [null],
        ];
    }

    public function testBaseUrlTrailingSlashIsTrimmed(): void
    {
        self::assertSame('https://argus.example.com', $this->argus(['baseUrl' => 'https://argus.example.com/'])->baseUrl);
    }

    public function testEvaluateReturnsTheLegacyArray(): void
    {
        $this->transport->queue(FakeTransport::decision(['decision' => 'challenge', 'reasons' => ['velocity_phone_1h']]));

        $result = $this->argus(['defaultCountryIso' => 'RU'])->evaluateOtpSend(['phone' => '8 (900) 000-01-23', 'channel' => 'sms']);

        self::assertSame(
            ['decision', 'decision_id', 'shadow_decision', 'reasons', 'degraded', 'fail_open', 'raw', 'ruleset_version'],
            array_keys($result)
        );
        self::assertSame('challenge', $result['decision']);
        self::assertSame(self::ID, $result['decision_id']);
        self::assertSame('challenge', $result['shadow_decision']);
        self::assertSame(['velocity_phone_1h'], $result['reasons']);
        self::assertFalse($result['degraded']);
        self::assertFalse($result['fail_open']);
        self::assertSame('challenge', ($result['raw'] ?? [])['decision']);
        self::assertSame('2026-12-11.1', $result['ruleset_version']);

        $request = $this->transport->last();
        self::assertSame('https://api.panoptid.online/v1/evaluate', $request['url']);
        self::assertSame('Bearer ' . self::KEY, $request['headers']['Authorization']);
        self::assertSame([300, 500], [$request['connectTimeoutMs'], $request['timeoutMs']]);

        $body = $this->transport->lastJson();
        self::assertSame('otp.send', $body['event_type']);
        self::assertSame(self::REMOTE_ADDR, $body['ip'], 'the address comes from Yii::$app->request->userIP');
        self::assertSame(['phone_hash' => self::PHONE_HASH_RU], $body['entities']);
        self::assertSame(['phone_prefix' => '+79000', 'phone_country_iso' => 'RU', 'channel' => 'sms'], $body['attributes']);
    }

    public function testLoginAttempt(): void
    {
        $this->transport->queue(FakeTransport::decision());

        $result = $this->argus()->evaluateLoginAttempt(['account_id' => 42, 'ip' => '203.0.113.7']);

        self::assertSame('allow', $result['decision']);
        $body = $this->transport->lastJson();
        self::assertSame('auth.login_attempt', $body['event_type']);
        self::assertSame('203.0.113.7', $body['ip'], 'an explicit address wins over the request');
        self::assertSame($this->argus()->hmacEntity('account', '42'), $body['entities']['account_hash']);
    }

    public function testDefaultCountryIsNullAndCanBeConfigured(): void
    {
        $this->transport->always(FakeTransport::decision());
        $argus = $this->argus();

        // Without a default country, digits without '+' are read as international.
        $argus->evaluateOtpSend(['phone' => '6281200000123']);
        self::assertSame(['phone_prefix' => '+62812', 'phone_country_iso' => 'ID'], $this->transport->lastJson()['attributes']);

        $argus->evaluateOtpSend(['phone' => '89000000123']);
        $body = $this->transport->lastJson();
        self::assertSame($argus->hmacEntity('phone', '+89000000123'), $body['entities']['phone_hash']);
        self::assertSame(['phone_prefix' => '+89000'], $body['attributes'], 'the prefix is sent even without a country');

        $argus->defaultCountryIso = 'RU';
        $argus->evaluateOtpSend(['phone' => '89000000123']);
        self::assertSame(self::PHONE_HASH_RU, $this->transport->lastJson()['entities']['phone_hash']);

        // A foreign number with '+' is never forced into the default country.
        $argus->evaluateOtpSend(['phone' => '+6281200000123']);
        self::assertSame(['phone_prefix' => '+62812', 'phone_country_iso' => 'ID'], $this->transport->lastJson()['attributes']);

        $argus->defaultCountryIso = 'ID';
        $argus->evaluateOtpSend(['phone' => '0812-0000-0123']);
        self::assertSame(
            'v1:923fb98cfaf77595120b6d2b1fe09e6f1c58c322e5036ff330a9b3cb00fdd895',
            $this->transport->lastJson()['entities']['phone_hash']
        );

        $argus->defaultCountryIso = null;
        $argus->evaluateOtpSend(['phone' => '89000000123']);
        $body = $this->transport->lastJson();
        self::assertSame($argus->hmacEntity('phone', '+89000000123'), $body['entities']['phone_hash']);
        self::assertSame(['phone_prefix' => '+89000'], $body['attributes'], 'the prefix is sent even without a country');
    }

    public function testFailsOpenWithTheLegacyArrayAndLogRecord(): void
    {
        $this->transport->queue(Response::transportError('curl error 28: Operation timed out after 500 milliseconds'));

        $result = $this->argus()->evaluateOtpSend(['phone' => '+79000000123']);

        self::assertSame(self::FAIL_OPEN, $result);
        self::assertSame(
            [[
                'level' => Logger::LEVEL_WARNING,
                'category' => ArgusClient::class . '::evaluate',
                'message' => 'Argus /v1/evaluate fail-open: type=otp.send http=0 err=curl error 28: Operation timed out after 500 milliseconds',
            ]],
            $this->logs()
        );
    }

    public function testSkipsTheCallWithoutAClientAddress(): void
    {
        unset($_SERVER['REMOTE_ADDR']);

        $result = $this->argus()->evaluateOtpSend(['phone' => '+79000000123']);

        self::assertSame(self::FAIL_OPEN, $result);
        self::assertSame(0, $this->transport->count());
        self::assertSame(
            [[
                'level' => Logger::LEVEL_WARNING,
                'category' => ArgusClient::class . '::evaluate',
                'message' => 'Argus /v1/evaluate skipped: invalid or missing client IP',
            ]],
            $this->logs()
        );
    }

    public function testWorksWithoutAnApplication(): void
    {
        $this->transport->always(FakeTransport::decision());
        $argus = new ArgusClient(['apiKey' => self::KEY, 'hmacSecret' => self::SECRET, 'transport' => $this->transport]);
        Yii::$app = null;

        self::assertSame(self::FAIL_OPEN, $argus->evaluateOtpSend(['phone' => '+79000000123']));
        self::assertSame('allow', $argus->evaluateOtpSend(['phone' => '+79000000123', 'ip' => '203.0.113.7'])['decision']);
        self::assertFalse($argus->evaluateOtpSend(['ip' => '203.0.113.7'])['fail_open']);
    }

    public function testRecordMethodsReturnBool(): void
    {
        $this->transport->queue(
            FakeTransport::accepted(),
            FakeTransport::accepted(true),
            FakeTransport::problem(503, 'Service Unavailable'),
            FakeTransport::accepted(),
            FakeTransport::accepted(),
            FakeTransport::accepted(),
            FakeTransport::accepted()
        );
        $argus = $this->argus();

        self::assertTrue($argus->recordOtpVerify(self::ID, 1800000000));
        self::assertSame(
            ['decision_id' => self::ID, 'event_type' => 'otp.verify', 'occurred_at' => '2027-01-15T08:00:00Z'],
            $this->transport->lastJson()
        );
        self::assertSame('https://api.panoptid.online/v1/events', $this->transport->last()['url']);
        self::assertSame(1000, $this->transport->last()['timeoutMs']);

        self::assertTrue($argus->recordOtpSendFailed(self::ID), 'a deduplicated outcome is a success');
        self::assertFalse($argus->recordLoginFailed(self::ID));
        self::assertSame(
            [[
                'level' => Logger::LEVEL_WARNING,
                'category' => ArgusClient::class . '::recordOutcome',
                'message' => 'Argus /v1/events failed: type=auth.login_failed http=503 err=Service Unavailable',
            ]],
            $this->logs()
        );

        self::assertTrue($argus->recordLoginSucceeded(self::ID));
        self::assertSame('auth.login_succeeded', $this->transport->lastJson()['event_type']);
        self::assertTrue($argus->recordFraudConfirmed(self::ID));
        self::assertSame('feedback.fraud_confirmed', $this->transport->lastJson()['event_type']);
        self::assertTrue($argus->recordFalsePositive(self::ID));
        self::assertSame('feedback.false_positive', $this->transport->lastJson()['event_type']);
        self::assertTrue($argus->recordOutcome(self::ID, 'otp.verify'));

        $sent = $this->transport->count();
        self::assertFalse($argus->recordOtpVerify(null), 'a fail-open decision has nothing to report');
        self::assertFalse($argus->recordOtpVerify(''));
        self::assertFalse($argus->recordOtpVerify('not-a-uuid'));
        self::assertFalse($argus->recordOutcome(self::ID, 'unknown.type'));
        self::assertSame($sent, $this->transport->count());
    }

    public function testDeferEventsQueuesOutcomesUntilTheResponseIsSent(): void
    {
        $this->transport->always(FakeTransport::accepted());
        $argus = $this->argus(['deferEvents' => true]);

        self::assertTrue($argus->recordOtpVerify(self::ID));
        self::assertTrue($argus->recordLoginSucceeded(self::ID));
        self::assertSame(0, $this->transport->count());
        self::assertSame(2, $argus->getCoreClient()->countDeferredEvents());

        self::assertSame(2, $argus->flushDeferredEvents());
        self::assertSame(2, $this->transport->count());
        self::assertSame(0, $argus->flushDeferredEvents());
    }

    public function testPropertiesAreReadOnEveryCall(): void
    {
        $this->transport->always(FakeTransport::decision());
        $argus = $this->argus();

        $argus->evaluateOtpSend([]);
        $core = $argus->getCoreClient();
        self::assertSame($core, $argus->getCoreClient(), 'unchanged properties reuse the client and its connection');
        self::assertSame($core, $argus->coreClient);

        $argus->timeoutMs = 900;
        $argus->connectTimeoutMs = '600';
        $argus->apiKey = 'arg_test_rotated_key_0001';
        $argus->baseUrl = 'https://argus.example.com/';
        $argus->evaluateOtpSend([]);

        $request = $this->transport->last();
        self::assertSame([600, 900], [$request['connectTimeoutMs'], $request['timeoutMs']]);
        self::assertSame('Bearer arg_test_rotated_key_0001', $request['headers']['Authorization']);
        self::assertSame('https://argus.example.com/v1/evaluate', $request['url']);
        self::assertNotSame($core, $argus->getCoreClient());

        $sent = $this->transport->count();
        $argus->enabled = false;
        self::assertSame(self::FAIL_OPEN, $argus->evaluateOtpSend([]));
        self::assertFalse($argus->recordOtpVerify(self::ID));
        self::assertSame($sent, $this->transport->count(), 'switching the component off at run time works');

        $argus->enabled = true;
        self::assertFalse($argus->evaluateOtpSend([])['fail_open']);
    }

    public function testAnInvalidPropertySetAtRunTimeFailsOpen(): void
    {
        $argus = $this->argus();
        $argus->baseUrl = 'http://argus.example.com';

        self::assertSame(self::FAIL_OPEN, $argus->evaluateOtpSend(['phone' => '+79000000123']));
        self::assertFalse($argus->recordOtpVerify(self::ID));
        self::assertNull($argus->netIntel('8.8.8.8'));
        self::assertNull($argus->lookup('8.8.8.8'));
        self::assertSame(0, $this->transport->count());

        $logs = $this->logs(Logger::LEVEL_ERROR);
        self::assertCount(1, $logs);
        self::assertSame(ArgusClient::class . '::config', $logs[0]['category']);
        self::assertStringStartsWith('ArgusClient: Argus baseUrl must use https://.', $logs[0]['message']);

        // Fixing the property brings the protection back.
        $this->transport->always(FakeTransport::decision());
        $argus->baseUrl = 'https://argus.example.com';
        $argus->evaluateOtpSend(['phone' => '+79000000123']);
        self::assertSame(1, $this->transport->count());
        self::assertCount(1, $this->logs(Logger::LEVEL_ERROR));
    }

    public function testAnInvalidPropertySetAtRunTimeFailsOpenPerCallInStrictMode(): void
    {
        $argus = $this->argus(['strictConfig' => true]);
        $argus->baseUrl = 'http://argus.example.com';

        self::assertSame(self::FAIL_OPEN, $argus->evaluateOtpSend(['phone' => '+79000000123']));
        self::assertFalse($argus->recordOtpVerify(self::ID));
        self::assertNull($argus->netIntel('8.8.8.8'));
        self::assertNull($argus->lookup('8.8.8.8'));
        self::assertSame(0, $this->transport->count());

        $logs = $this->logs(Logger::LEVEL_ERROR);
        self::assertCount(4, $logs);
        self::assertSame(ArgusClient::class . '::evaluate', $logs[0]['category']);
        self::assertSame('Argus /v1/evaluate fail-open: http=0 err=unexpected Panoptid\Argus\Exception\InvalidConfigException', $logs[0]['message']);
        self::assertSame(ArgusClient::class . '::recordOutcome', $logs[1]['category']);
    }

    public function testBreakerStateLivesInTheYiiCache(): void
    {
        $this->transport->always(Response::transportError('curl error 7: connection refused'));
        $argus = $this->argus(['breakerFailureThreshold' => 2, 'breakerOpenSeconds' => 30]);
        $evalBreaker = $argus->getCoreClient()->getCircuitBreaker(CircuitBreaker::ROUTE_EVALUATE);
        $eventsBreaker = $argus->getCoreClient()->getCircuitBreaker(CircuitBreaker::ROUTE_EVENTS);

        $argus->evaluateOtpSend([]);
        self::assertSame(1, Yii::$app->cache->get($evalBreaker->getFailuresKey()));

        // A failure on /v1/events lives on its own route breaker and must not open /v1/evaluate.
        self::assertFalse($argus->recordOtpVerify(self::ID));
        self::assertSame(1, Yii::$app->cache->get($eventsBreaker->getFailuresKey()));
        self::assertFalse(Yii::$app->cache->get($evalBreaker->getOpenUntilKey()));

        $argus->evaluateOtpSend([]);
        self::assertGreaterThan(time(), Yii::$app->cache->get($evalBreaker->getOpenUntilKey()));
        self::assertSame(3, $this->transport->count());

        // Evaluate is skipped while its breaker is open; netIntel stays isolated on its own route.
        self::assertSame(self::FAIL_OPEN, $argus->evaluateOtpSend([]));
        self::assertSame(3, $this->transport->count(), 'no evaluate request while its breaker is open');
        self::assertNull($argus->netIntel('8.8.8.8'));
        self::assertSame(4, $this->transport->count(), 'netintel uses its own isolated route breaker');

        // A second component instance, as in the next PHP-FPM request, sees the same state.
        $next = new ArgusClient(['apiKey' => self::KEY, 'hmacSecret' => self::SECRET, 'transport' => $this->transport]);
        self::assertSame(self::FAIL_OPEN, $next->evaluateOtpSend([]));
        self::assertSame(4, $this->transport->count());

        $categories = array_column($this->logs(Logger::LEVEL_WARNING), 'category');
        self::assertContains(ArgusClient::class . '::circuitBreaker', $categories);
    }

    public function testARejectedKeyIsLoggedAsAnErrorAndOpensTheBreaker(): void
    {
        $this->transport->always(FakeTransport::problem(401, 'Unauthorized'));
        $argus = $this->argus();

        self::assertSame(self::FAIL_OPEN, $argus->evaluateOtpSend([]));
        self::assertSame(1, $this->transport->count(), 'first 401 does not open the breaker by default');
        self::assertSame(self::FAIL_OPEN, $argus->evaluateOtpSend([]));
        self::assertSame(2, $this->transport->count(), 'second consecutive 401 opens the breaker');
        self::assertSame(self::FAIL_OPEN, $argus->evaluateOtpSend([]));
        self::assertSame(2, $this->transport->count(), 'third call is skipped while the breaker is open');

        $errors = $this->logs(Logger::LEVEL_ERROR);
        self::assertCount(2, $errors);
        self::assertSame(ArgusClient::class . '::evaluate', $errors[0]['category']);
        self::assertStringContainsString('check baseUrl and apiKey', $errors[0]['message']);
        self::assertStringContainsString('next attempt in 60 s', $errors[1]['message']);
        self::assertStringNotContainsString(self::KEY, $errors[0]['message']);
    }

    public function testBreakerMaxRetryAfterAndMisconfigurationThresholdAreConfigurable(): void
    {
        $this->transport->always(FakeTransport::problem(429, 'Too Many Requests', [], ['Retry-After' => '180']));
        $argus = $this->argus([
            'breakerMaxRetryAfter' => 45,
            'breakerMisconfigurationThreshold' => 1,
        ]);

        self::assertSame(45, $argus->getCoreClient()->getConfig()->getBreakerMaxRetryAfter());
        self::assertSame(1, $argus->getCoreClient()->getConfig()->getBreakerMisconfigurationThreshold());

        $argus->evaluateOtpSend([]);
        self::assertEqualsWithDelta(45, $argus->getCoreClient()->getCircuitBreaker()->getRemainingOpenSeconds(), 1);
    }

    /**
     * @dataProvider cacheSettings
     *
     * @param mixed $cache
     */
    public function testWorksWithoutAUsableCache($cache): void
    {
        $this->transport->always(Response::transportError('curl error 7'));
        $argus = $this->argus(['cache' => $cache, 'breakerFailureThreshold' => 1]);

        for ($i = 0; $i < 3; $i++) {
            self::assertSame(self::FAIL_OPEN, $argus->evaluateOtpSend([]));
        }

        self::assertSame(3, $this->transport->count(), 'without a cache the breaker cannot open, and nothing breaks');
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function cacheSettings(): array
    {
        return [
            'null disables the breaker' => [null],
            'unknown component id' => ['noSuchCache'],
            'a component that is not a cache' => ['request'],
            'empty string' => [''],
        ];
    }

    public function testACacheInstanceCanBePassedDirectly(): void
    {
        $this->transport->always(Response::transportError('curl error 7'));
        $cache = new ArrayCache();
        $argus = $this->argus(['cache' => $cache, 'breakerFailureThreshold' => 1]);

        $argus->evaluateOtpSend([]);
        $argus->evaluateOtpSend([]);

        self::assertSame(1, $this->transport->count());
        self::assertGreaterThan(time(), $cache->get($argus->getCoreClient()->getCircuitBreaker()->getOpenUntilKey()));
    }

    public function testACustomStateStoreReplacesTheCache(): void
    {
        $this->transport->always(Response::transportError('curl error 7'));
        $argus = $this->argus(['stateStore' => new InMemoryStateStore(), 'breakerFailureThreshold' => 1]);

        $argus->evaluateOtpSend([]);
        $argus->evaluateOtpSend([]);

        self::assertSame(1, $this->transport->count());
        self::assertFalse(Yii::$app->cache->get($argus->getCoreClient()->getCircuitBreaker()->getOpenUntilKey()));
    }

    public function testAFailingCacheBackendNeverBreaksACall(): void
    {
        $this->transport->always(FakeTransport::decision(['decision' => 'block']));
        $argus = $this->argus([], ['cache' => ['class' => ThrowingCache::class]]);

        self::assertSame('block', $argus->evaluateOtpSend([])['decision']);

        $this->transport->always(Response::transportError('curl error 7'));
        self::assertSame(self::FAIL_OPEN, $argus->evaluateOtpSend([]));
        $this->transport->always(FakeTransport::accepted());
        self::assertTrue($argus->recordOtpVerify(self::ID));
    }

    public function testYiiErrorHandlerCannotTurnAWarningIntoAnException(): void
    {
        $argus = $this->argus([], ['cache' => ['class' => ThrowingCache::class, 'warnOnly' => true]]);
        $this->transport->queue(
            static function (): Response {
                trigger_error('curl_exec(): simulated warning', E_USER_WARNING);

                return FakeTransport::decision();
            },
            static function (): Response {
                trigger_error('curl_close(): simulated deprecation', E_USER_DEPRECATED);

                return FakeTransport::accepted();
            },
            FakeTransport::decision(['decision' => 'challenge'])
        );

        // Yii converts every warning, notice and deprecation into yii\base\ErrorException.
        set_error_handler([new ErrorHandler(), 'handleError']);
        try {
            $first = $argus->evaluateOtpSend(['phone' => '+79000000123']);
            $recorded = $argus->recordOtpVerify(self::ID);
            $second = $argus->evaluateOtpSend(['phone' => '+79000000123']);
        } finally {
            restore_error_handler();
        }

        self::assertSame(self::FAIL_OPEN, $first);
        self::assertFalse($recorded);
        self::assertSame('challenge', $second['decision'], 'warnings raised by the cache are contained too');
        self::assertStringContainsString(
            'http=0 err=transport exception: yii\base\ErrorException',
            $this->logs(Logger::LEVEL_WARNING)[0]['message']
        );
    }

    public function testASubclassKeepsItsOwnLogCategories(): void
    {
        $this->transport->queue(Response::transportError('down'), Response::transportError('down'));
        $argus = $this->argus(['class' => LegacyArgusClient::class]);

        $argus->evaluateOtpSend([]);
        $argus->recordOtpVerify(self::ID);

        self::assertSame(
            [LegacyArgusClient::class . '::evaluate', LegacyArgusClient::class . '::recordOutcome'],
            array_column($this->logs(Logger::LEVEL_WARNING), 'category')
        );
    }

    public function testHelperMethods(): void
    {
        $argus = $this->argus();

        self::assertSame('+79000000123', $argus->normalizeE164('+7 900 000-01-23'));
        self::assertSame('+6281200000123', $argus->normalizeE164('+62 812-0000-0123'));
        self::assertNull($argus->normalizeE164('not a phone'));
        self::assertNull($argus->normalizeE164(''));

        $argusRu = $this->argus(['defaultCountryIso' => 'RU']);
        self::assertSame('+79000000123', $argusRu->normalizeE164('8 (900) 000-01-23'));

        self::assertSame('+79000', $argus->safePhonePrefix('+79000000123'));
        self::assertSame('+79', $argus->safePhonePrefix('+79000000123', 2));
        self::assertSame('+7900000', $argus->safePhonePrefix('+79000000123', 12));
        $argus->phonePrefixDigits = '3';
        self::assertSame('+790', $argus->safePhonePrefix('+79000000123'));

        self::assertSame('RU', $argus->resolveCountryIso('+79000000123'));
        self::assertSame('KZ', $argus->resolveCountryIso('+77000000123'));
        self::assertSame('ID', $argus->resolveCountryIso('+6281200000123'));
        self::assertSame('SG', $argus->resolveCountryIso('+6281200000123', 'sg'));
        self::assertSame('ID', $argus->resolveCountryIso('+6281200000123', 'IDN'));
        self::assertNull($argus->resolveCountryIso('+999123456'));

        self::assertSame(self::PHONE_HASH_RU, $argus->hmacEntity('phone', '+79000000123'));
        $argus->hmacKeyVersion = 'v2';
        self::assertSame(
            'v2:6e21befaae1d54878c9f0d410ec6de31bbadc646f17710148b5a2d4bc51147c8',
            $argus->hmacEntity('phone', '+12025550123')
        );
    }

    /**
     * @dataProvider invalidHmacCredentials
     *
     * @param mixed $secret
     * @param mixed $version
     */
    public function testHmacEntityNeverHashesWithEmptySecretOrInvalidVersionWhenEnabledAndNotStrict($secret, $version): void
    {
        $emptySecretHmac = 'v1:' . hash_hmac('sha256', 'phone:+79000000123', '');
        $argus = $this->argus([
            'enabled' => true,
            'hmacSecret' => $secret,
            'hmacKeyVersion' => $version,
            'strictConfig' => false,
        ]);

        $beforeErrors = count($this->logs(Logger::LEVEL_ERROR));
        $hash = $argus->hmacEntity('phone', '+79000000123');

        self::assertSame('', $hash);
        self::assertNotSame($emptySecretHmac, $hash, 'hmacEntity() must never compute a hash keyed with ""');

        $errors = $this->logs(Logger::LEVEL_ERROR);
        self::assertGreaterThan($beforeErrors, count($errors), 'hmacEntity() must log an error on invalid credentials');
        $categories = array_column($errors, 'category');
        self::assertContains(ArgusClient::class . '::config', $categories);
        foreach ($errors as $record) {
            self::assertStringNotContainsString(self::SECRET, $record['message']);
        }
    }

    /**
     * @dataProvider invalidHmacCredentials
     *
     * @param mixed $secret
     * @param mixed $version
     */
    public function testHmacEntityThrowsInvalidConfigExceptionWhenEnabledAndStrict($secret, $version): void
    {
        $argus = $this->argus(['strictConfig' => true]);
        $argus->hmacSecret = $secret;
        $argus->hmacKeyVersion = $version;

        try {
            $argus->hmacEntity('phone', '+79000000123');
            self::fail('Expected yii\base\InvalidConfigException');
        } catch (InvalidConfigException $e) {
            self::assertStringNotContainsString(self::SECRET, $e->getMessage());
            self::assertStringStartsWith('ArgusClient: ', $e->getMessage());
        }
    }

    /**
     * @dataProvider invalidHmacCredentials
     *
     * @param mixed $secret
     * @param mixed $version
     */
    public function testHmacEntityReturnsEmptyWithoutThrowingWhenDisabledEvenWithStrictConfig($secret, $version): void
    {
        $emptySecretHmac = 'v1:' . hash_hmac('sha256', 'phone:+79000000123', '');

        foreach ([true, false] as $strictConfig) {
            $argus = $this->argus([
                'enabled' => false,
                'apiKey' => '',
                'hmacSecret' => $secret,
                'hmacKeyVersion' => $version,
                'strictConfig' => $strictConfig,
            ]);

            $hash = $argus->hmacEntity('phone', '+79000000123');

            self::assertSame('', $hash);
            self::assertNotSame($emptySecretHmac, $hash, 'hmacEntity() must never compute a hash keyed with ""');
        }

        self::assertSame([], $this->logs());
    }

    public function testHmacEntityStillHashesWhenDisabledIfCredentialsAreValid(): void
    {
        $argus = $this->argus([
            'enabled' => false,
            'apiKey' => '',
            'hmacSecret' => self::SECRET,
            'hmacKeyVersion' => 'v1',
            'strictConfig' => true,
        ]);

        self::assertSame(self::PHONE_HASH_RU, $argus->hmacEntity('phone', '+79000000123'));
        self::assertSame([], $this->logs());
    }

    /**
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    public static function invalidHmacCredentials(): array
    {
        return [
            'empty secret' => ['', 'v1'],
            'getenv false secret' => [false, 'v1'],
            'null secret' => [null, 'v1'],
            'non-string secret' => [12345, 'v1'],
            'empty key version' => [self::SECRET, ''],
            'missing v prefix' => [self::SECRET, '1'],
            'zero key version' => [self::SECRET, 'v0'],
            'uppercase key version' => [self::SECRET, 'V1'],
            'null key version' => [self::SECRET, null],
            'false key version' => [self::SECRET, false],
            'integer key version' => [self::SECRET, 2],
        ];
    }

    public function testACustomPhoneNormalizerIsUsedEverywhere(): void
    {
        $this->transport->always(FakeTransport::decision());
        $normalizer = new class implements PhoneNormalizerInterface {
            public function normalize(string $raw, ?string $defaultCountryIso = null): ?string
            {
                return $raw === 'alias' ? '+6281200000123' : null;
            }
        };
        $argus = $this->argus(['phoneNormalizer' => $normalizer]);

        self::assertSame('+6281200000123', $argus->normalizeE164('alias'));
        self::assertNull($argus->normalizeE164('+79000000123'));

        $argus->evaluateOtpSend(['phone' => 'alias']);
        self::assertSame($argus->hmacEntity('phone', '+6281200000123'), $this->transport->lastJson()['entities']['phone_hash']);
    }

    public function testNetIntelAndLookupReturnArrays(): void
    {
        $body = ['ip' => '2001:db8::1', 'geo' => ['country_iso' => 'ID'], 'degraded_signals' => []];
        $this->transport->queue(
            new Response(200, [], (string) json_encode($body)),
            new Response(200, [], '{"ip":"203.0.113.7","country":{"iso_code":"ID"}}'),
            new Response(200, [], '{"ip":"203.0.113.7","country":{"iso_code":"ID"}}'),
            FakeTransport::problem(404, 'Not Found')
        );
        $argus = $this->argus();

        self::assertSame($body, $argus->netIntel('2001:db8::1'));
        self::assertSame('https://api.panoptid.online/v1/netintel/2001:db8::1', $this->transport->last()['url']);

        self::assertSame(['ip' => '203.0.113.7', 'country' => ['iso_code' => 'ID']], $argus->lookup('203.0.113.7'));
        self::assertArrayNotHasKey('Authorization', $this->transport->last()['headers']);
        self::assertSame(
            ['ip' => '203.0.113.7', 'country' => ['iso_code' => 'ID']],
            $argus->lookup('203.0.113.7', ['locale' => 'ru', 'extended' => true])
        );
        self::assertSame('https://api.panoptid.online/lookup/203.0.113.7?extended=1&locale=ru', $this->transport->last()['url']);
        self::assertNull($argus->lookup('203.0.113.8'));
        self::assertNull($argus->netIntel('not an address'));
    }

    public function testSecretsStayOutOfDumps(): void
    {
        $argus = $this->argus();
        $argus->getCoreClient();

        ob_start();
        var_dump($argus);
        $dumps = [(string) ob_get_clean(), VarDumper::dumpAsString($argus), print_r($argus, true)];

        foreach ($dumps as $dump) {
            self::assertStringNotContainsString(self::KEY, $dump);
            self::assertStringNotContainsString(self::SECRET, $dump);
            self::assertStringContainsString('[REDACTED]', $dump);
        }
    }

    public function testRefusesSerialization(): void
    {
        $argus = $this->argus();
        $argus->getCoreClient();

        try {
            serialize($argus);
            self::fail('Expected LogicException');
        } catch (\LogicException $e) {
            self::assertStringNotContainsString(self::KEY, $e->getMessage());
            self::assertStringNotContainsString(self::SECRET, $e->getMessage());
        }

        $this->expectException(\LogicException::class);
        unserialize('O:' . strlen(ArgusClient::class) . ':"' . ArgusClient::class . '":0:{}');
    }

    public function testCacheStateStoreDirectly(): void
    {
        $this->app();
        $cache = new ArrayCache();

        $byInstance = new YiiCacheStateStore($cache);
        self::assertNull($byInstance->get('argus.cb.x.fails'));
        $byInstance->set('argus.cb.x.fails', 3, 60);
        self::assertSame(3, $byInstance->get('argus.cb.x.fails'));
        self::assertSame(3, $cache->get('argus.cb.x.fails'));
        $cache->set('argus.cb.x.fails', '4', 60);
        self::assertSame(4, $byInstance->get('argus.cb.x.fails'), 'some backends return integers as strings');
        $cache->set('argus.cb.x.fails', -100, 60);
        self::assertSame(0, $byInstance->get('argus.cb.x.fails'), 'corrupt negative ints are clamped to zero');
        $cache->set('argus.cb.x.fails', '-5', 60);
        self::assertNull($byInstance->get('argus.cb.x.fails'), 'negative numeric strings are rejected');
        $cache->set('argus.cb.x.fails', PHP_INT_MAX, 60);
        self::assertSame(PHP_INT_MAX, $byInstance->get('argus.cb.x.fails'));
        $cache->set('argus.cb.x.fails', ['unexpected'], 60);
        self::assertNull($byInstance->get('argus.cb.x.fails'));
        $byInstance->delete('argus.cb.x.fails');
        self::assertFalse($cache->get('argus.cb.x.fails'));

        $breaker = new CircuitBreaker($byInstance, 'https://api.panoptid.online', 2, 15, null, null, self::KEY, CircuitBreaker::ROUTE_EVALUATE, 2);
        $cache->set($breaker->getFailuresKey(), -100, 60);
        self::assertFalse($breaker->recordFailure());
        self::assertTrue($breaker->recordFailure());
        $breaker->reset();

        $cache->set($breaker->getFailuresKey(), PHP_INT_MAX, 60);
        self::assertTrue($breaker->recordFailure());
        $breaker->reset();

        $cache->set($breaker->getMisconfigKey(), '-5', 60);
        self::assertFalse($breaker->recordMisconfiguration(60));
        self::assertTrue($breaker->recordMisconfiguration(60));
        $breaker->reset();

        $cache->set($breaker->getMisconfigKey(), PHP_INT_MAX, 60);
        self::assertTrue($breaker->recordMisconfiguration(60));
        $breaker->reset();

        $byId = new YiiCacheStateStore();
        $byId->set('argus.cb.y.open', 5, 60);
        self::assertSame(5, Yii::$app->cache->get('argus.cb.y.open'));
        self::assertSame(5, $byId->get('argus.cb.y.open'));

        $none = new YiiCacheStateStore(null);
        $none->set('k', 1, 60);
        $none->delete('k');
        self::assertNull($none->get('k'));

        Yii::$app = null;
        self::assertNull($byId->get('argus.cb.y.open'), 'no application, no state, no error');
        $byId->set('argus.cb.y.open', 6, 60);
        $byId->delete('argus.cb.y.open');
    }
}

/**
 * Cache whose backend is down: every operation throws, or raises a PHP notice when
 * warnOnly is set (which Yii's error handler turns into an exception).
 */
final class ThrowingCache extends Cache
{
    /**
     * @var bool
     */
    public $warnOnly = false;

    /**
     * @return mixed
     */
    protected function getValue($key)
    {
        return $this->fail();
    }

    /**
     * @return bool
     */
    protected function setValue($key, $value, $duration)
    {
        return (bool) $this->fail();
    }

    /**
     * @return bool
     */
    protected function addValue($key, $value, $duration)
    {
        return (bool) $this->fail();
    }

    /**
     * @return bool
     */
    protected function deleteValue($key)
    {
        return (bool) $this->fail();
    }

    /**
     * @return bool
     */
    protected function flushValues()
    {
        return (bool) $this->fail();
    }

    /**
     * @return false
     */
    private function fail()
    {
        if ($this->warnOnly) {
            trigger_error('fwrite(): send of 24 bytes failed with errno=32 Broken pipe', E_USER_NOTICE);

            return false;
        }

        throw new \RuntimeException('Redis is down');
    }
}
