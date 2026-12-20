<?php

declare(strict_types=1);

namespace Panoptid\Argus\Yii2;

use Panoptid\Argus\CircuitBreaker\StateStoreInterface;
use Panoptid\Argus\Client;
use Panoptid\Argus\Config;
use Panoptid\Argus\Crypto\EntityHasher;
use Panoptid\Argus\Dto\Decision;
use Panoptid\Argus\Log\LoggerAdapter;
use Panoptid\Argus\Phone\DefaultPhoneNormalizer;
use Panoptid\Argus\Phone\DialCodeMap;
use Panoptid\Argus\Phone\PhoneNormalizerInterface;
use Panoptid\Argus\Transport\TransportInterface;
use Yii;
use yii\base\Component;
use yii\base\InvalidConfigException;
use yii\web\Request;

/**
 * Yii2 application component for PanoptID Argus.
 *
 * Register it as a component:
 *
 *     'argus' => [
 *         'class' => \Panoptid\Argus\Yii2\ArgusClient::class,
 *         'apiKey' => getenv('ARGUS_API_KEY'),
 *         'hmacSecret' => getenv('ARGUS_HMAC_SECRET'),
 *     ],
 *
 * It is a drop-in replacement for the `common\components\ArgusClient` class that was
 * distributed as a single file: same public properties, same methods, same array
 * results. To migrate without touching your call sites, keep that class as an empty
 * subclass of this one.
 *
 * Public properties are read on every call, not copied once in init(), so changing
 * one at run time (`Yii::$app->argus->enabled = false`) takes effect immediately.
 *
 * @property-read Client $coreClient The framework-agnostic client behind this component.
 */
class ArgusClient extends Component
{
    /**
     * @var string Argus endpoint. HTTPS is required; plain HTTP is accepted for a loopback address only.
     */
    public $baseUrl = Config::DEFAULT_BASE_URL;

    /**
     * @var string Bearer API key.
     */
    public $apiKey = '';

    /**
     * @var string Secret used to hash phone, account and device identifiers. Argus never sees it.
     */
    public $hmacSecret = '';

    /**
     * @var string Version label of the HMAC secret, "v1", "v2", ...
     */
    public $hmacKeyVersion = 'v1';

    /**
     * @var bool|int|string Master switch. When false every call fails open without touching the network.
     */
    public $enabled = true;

    /**
     * @var int|string Number of digits of the phone prefix sent to Argus, clamped to 2..7.
     */
    public $phonePrefixDigits = 5;

    /**
     * Country used to read phone numbers written in national format.
     *
     * "RU" keeps the historical behaviour of this component (an eleven-digit number
     * starting with 8 becomes +7). Set it to the country you serve, or to null when
     * your numbers are always stored in international format.
     */
    public ?string $defaultCountryIso = 'RU';

    /**
     * @var int|string Time allowed for DNS, TCP and TLS, in milliseconds.
     */
    public $connectTimeoutMs = Config::DEFAULT_CONNECT_TIMEOUT_MS;

    /**
     * @var int|string Time allowed for POST /v1/evaluate, in milliseconds.
     */
    public $timeoutMs = Config::DEFAULT_TIMEOUT_MS;

    /**
     * @var int|string Time allowed for POST /v1/events, in milliseconds.
     */
    public $eventsTimeoutMs = Config::DEFAULT_EVENTS_TIMEOUT_MS;

    /**
     * @var int|string Time allowed for GET /v1/netintel/{ip}, in milliseconds.
     */
    public $netIntelTimeoutMs = Config::DEFAULT_NETINTEL_TIMEOUT_MS;

    /**
     * @var int|string Consecutive transport or 5xx failures that open the circuit breaker.
     */
    public $breakerFailureThreshold = 5;

    /**
     * @var int|string Seconds the circuit breaker stays open.
     */
    public $breakerOpenSeconds = 15;

    /**
     * @var int|string Seconds the circuit breaker stays open after a 401, 403 or 404 response.
     */
    public $breakerMisconfigOpenSeconds = 60;

    /**
     * @var bool|int|string Send record*() outcomes after the response has been delivered to the user.
     */
    public $deferEvents = false;

    /**
     * @var string Prefix added to every Idempotency-Key, up to 64 characters of [A-Za-z0-9._:-].
     */
    public $idempotencyKeyPrefix = '';

    /**
     * @var bool|int|string Reuse connections (and, on PHP 8.5+, keep them between PHP-FPM requests).
     */
    public $persistentConnections = true;

    /**
     * @var \yii\caching\CacheInterface|string|null Cache that carries circuit breaker state between
     *      requests: a component id, an instance, or null to disable the breaker.
     */
    public $cache = 'cache';

    /**
     * @var TransportInterface|null Replaces the cURL transport, mainly for tests.
     */
    public $transport;

    /**
     * @var StateStoreInterface|null Replaces the Yii cache as circuit breaker store.
     */
    public $stateStore;

    /**
     * @var PhoneNormalizerInterface|null Replaces the built-in phone normalizer.
     */
    public $phoneNormalizer;

    private ?Client $core = null;

    /**
     * @var array<string, mixed>|null
     */
    private ?array $coreSnapshot = null;

    /**
     * Validates the configuration when the component is enabled.
     *
     * A disabled component never throws, so the same configuration file works in
     * environments that have no Argus credentials.
     *
     * @return void
     *
     * @throws InvalidConfigException
     */
    public function init()
    {
        parent::init();

        if (is_string($this->baseUrl)) {
            $this->baseUrl = rtrim($this->baseUrl, '/');
        }
        if (!$this->isEnabled()) {
            return;
        }

        if (!is_string($this->apiKey) || trim($this->apiKey) === ''
            || !is_string($this->hmacSecret) || $this->hmacSecret === ''
        ) {
            throw new InvalidConfigException('ArgusClient requires apiKey and hmacSecret when enabled.');
        }
        if (!is_string($this->hmacKeyVersion) || !EntityHasher::isValidKeyVersion($this->hmacKeyVersion)) {
            throw new InvalidConfigException('ArgusClient::hmacKeyVersion must match ^v[1-9][0-9]*$.');
        }

        try {
            Config::fromArray($this->collectOptions());
        } catch (\Throwable $e) {
            // SDK configuration messages never contain a secret.
            throw new InvalidConfigException('ArgusClient: ' . $e->getMessage());
        }
    }

    /**
     * Evaluates an OTP send (POST /v1/evaluate, event type "otp.send").
     *
     * Supported keys of $params, all optional:
     *  - phone (string): raw user phone; normalized to E.164 and hashed here, never sent
     *  - phone_country_iso (string): ISO 3166-1 alpha-2 country of the phone
     *  - channel (string): sms | whatsapp | voice | email | web | mobile
     *  - account_id (string|int): your user identifier, hashed here
     *  - device_id (string): app or device identifier, hashed here
     *  - ip (string): client address; defaults to Yii::$app->request->userIP
     *  - event_id (string): your correlation id, generated when omitted
     *  - idempotency_key (string): Idempotency-Key header
     *  - ja4 (string): TLS JA4 fingerprint from your edge proxy
     *  - attestation (array): ['status' => 'pass|fail|none', 'provider' => '...', 'verified_at' => '...']
     *
     * @param array<string, mixed> $params
     *
     * @return array{
     *     decision: string,
     *     decision_id: string|null,
     *     shadow_decision: string,
     *     reasons: list<string>,
     *     degraded: bool,
     *     fail_open: bool,
     *     raw: array<mixed>|null,
     *     ruleset_version: string|null
     * }
     */
    public function evaluateOtpSend(
        #[\SensitiveParameter]
        array $params
    ): array {
        return $this->evaluateEvent(Client::EVENT_OTP_SEND, $params);
    }

    /**
     * Evaluates a login attempt (POST /v1/evaluate, event type "auth.login_attempt").
     *
     * @param array<string, mixed> $params Same keys as evaluateOtpSend().
     *
     * @return array{
     *     decision: string,
     *     decision_id: string|null,
     *     shadow_decision: string,
     *     reasons: list<string>,
     *     degraded: bool,
     *     fail_open: bool,
     *     raw: array<mixed>|null,
     *     ruleset_version: string|null
     * }
     */
    public function evaluateLoginAttempt(
        #[\SensitiveParameter]
        array $params
    ): array {
        return $this->evaluateEvent(Client::EVENT_LOGIN_ATTEMPT, $params);
    }

    public function recordOtpVerify(?string $decisionId, ?int $occurredAt = null): bool
    {
        return $this->recordOutcome($decisionId, Client::OUTCOME_OTP_VERIFY, $occurredAt);
    }

    public function recordOtpSendFailed(?string $decisionId, ?int $occurredAt = null): bool
    {
        return $this->recordOutcome($decisionId, Client::OUTCOME_OTP_SEND_FAILED, $occurredAt);
    }

    public function recordLoginSucceeded(?string $decisionId, ?int $occurredAt = null): bool
    {
        return $this->recordOutcome($decisionId, Client::OUTCOME_LOGIN_SUCCEEDED, $occurredAt);
    }

    public function recordLoginFailed(?string $decisionId, ?int $occurredAt = null): bool
    {
        return $this->recordOutcome($decisionId, Client::OUTCOME_LOGIN_FAILED, $occurredAt);
    }

    public function recordFraudConfirmed(?string $decisionId, ?int $occurredAt = null): bool
    {
        return $this->recordOutcome($decisionId, Client::OUTCOME_FRAUD_CONFIRMED, $occurredAt);
    }

    public function recordFalsePositive(?string $decisionId, ?int $occurredAt = null): bool
    {
        return $this->recordOutcome($decisionId, Client::OUTCOME_FALSE_POSITIVE, $occurredAt);
    }

    /**
     * Records an outcome or analyst feedback (POST /v1/events).
     *
     * @return bool True when Argus accepted the outcome, or when it was queued by deferEvents.
     */
    public function recordOutcome(?string $decisionId, string $eventType, ?int $occurredAt = null): bool
    {
        try {
            return $this->getCoreClient()->recordOutcome($decisionId, $eventType, $occurredAt)->isSuccess();
        } catch (\Throwable $e) {
            $this->logFailure('Argus /v1/events failed', 'recordOutcome', $e);

            return false;
        }
    }

    /**
     * Unified IP intelligence (GET /v1/netintel/{ip}).
     *
     * @return array<mixed>|null The response ("ip", "geo", "network", "net_type",
     *                           "degraded_signals"), or null when unavailable.
     */
    public function netIntel(string $ip): ?array
    {
        try {
            $intel = $this->getCoreClient()->netIntel($ip);

            return $intel !== null ? $intel->toArray() : null;
        } catch (\Throwable $e) {
            $this->logFailure('Argus /v1/netintel failed', 'netIntel', $e);

            return null;
        }
    }

    /**
     * Public geolocation of an address (GET /lookup/{ip}).
     *
     * @return array<mixed>|null
     */
    public function lookup(string $ip): ?array
    {
        try {
            return $this->getCoreClient()->lookup($ip);
        } catch (\Throwable $e) {
            $this->logFailure('Argus /lookup failed', 'lookup', $e);

            return null;
        }
    }

    /**
     * Sends the outcomes queued by deferEvents now. Needed only in long-running workers.
     *
     * @return int Number of outcomes Argus accepted.
     */
    public function flushDeferredEvents(): int
    {
        try {
            return $this->core !== null ? $this->core->flushDeferredEvents() : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Normalizes a raw phone string to strict E.164 (+[1-9][0-9]{6,14}).
     */
    public function normalizeE164(
        #[\SensitiveParameter]
        string $raw
    ): ?string {
        try {
            $normalizer = $this->phoneNormalizer instanceof PhoneNormalizerInterface
                ? $this->phoneNormalizer
                : new DefaultPhoneNormalizer();
            $e164 = $normalizer->normalize($raw, $this->defaultCountryIso);

            return $e164 !== null && DefaultPhoneNormalizer::isE164($e164) ? $e164 : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Returns the k-anonymous phone prefix: "+" and the first 2 to 7 digits.
     */
    public function safePhonePrefix(string $e164, ?int $digits = null): ?string
    {
        return DialCodeMap::safePrefix($e164, $digits ?? self::intOr($this->phonePrefixDigits, 5));
    }

    /**
     * Resolves the ISO 3166-1 alpha-2 country of an E.164 number; a valid explicit code wins.
     */
    public function resolveCountryIso(string $e164, ?string $explicitIso = null): ?string
    {
        if ($explicitIso !== null) {
            $iso = strtr(trim($explicitIso), 'abcdefghijklmnopqrstuvwxyz', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ');
            if (preg_match('/\A[A-Z]{2}\z/', $iso) === 1) {
                return $iso;
            }
        }

        return DialCodeMap::countryIsoFromPrefix($e164);
    }

    /**
     * Computes the key-versioned, domain-separated HMAC-SHA256 of a canonical value: "v1:<64 hex>".
     */
    public function hmacEntity(
        string $kind,
        #[\SensitiveParameter]
        string $canonical
    ): string {
        $secret = is_string($this->hmacSecret) ? $this->hmacSecret : '';
        $version = is_string($this->hmacKeyVersion) ? $this->hmacKeyVersion : 'v1';

        return $version . ':' . hash_hmac('sha256', $kind . ':' . $canonical, $secret);
    }

    /**
     * Returns the framework-agnostic client, rebuilt whenever a public property changed.
     *
     * @throws \Panoptid\Argus\Exception\InvalidConfigException When the current property values are invalid.
     */
    public function getCoreClient(): Client
    {
        $options = $this->collectOptions();
        $snapshot = $options + [
            '@cache' => $this->cache,
            '@transport' => $this->transport,
            '@stateStore' => $this->stateStore,
            '@phoneNormalizer' => $this->phoneNormalizer,
        ];

        if ($this->core === null || $snapshot !== $this->coreSnapshot) {
            $this->core = $this->createCoreClient(Config::fromArray($options));
            $this->coreSnapshot = $snapshot;
        }

        return $this->core;
    }

    /**
     * Keeps the secrets out of var_dump(), VarDumper and the Yii debug toolbar.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $info = [];
        foreach ($this->collectOptions() as $name => $value) {
            $info[$name] = $value;
        }
        foreach (['apiKey', 'hmacSecret'] as $secret) {
            $info[$secret] = ($info[$secret] ?? '') === '' ? '' : '[REDACTED]';
        }
        $info['cache'] = is_object($this->cache) ? get_class($this->cache) : $this->cache;

        return $info;
    }

    /**
     * Builds the core client. Override it to customise the collaborators.
     */
    protected function createCoreClient(Config $config): Client
    {
        $transport = $this->transport instanceof TransportInterface ? $this->transport : null;
        $stateStore = $this->stateStore instanceof StateStoreInterface
            ? $this->stateStore
            : new YiiCacheStateStore($this->cache);
        $phoneNormalizer = $this->phoneNormalizer instanceof PhoneNormalizerInterface ? $this->phoneNormalizer : null;

        $class = get_class($this);
        $logger = new LoggerAdapter(
            static function (string $level, string $message, array $context) use ($class): void {
                self::writeLog($class, $level, $message, $context);
            }
        );

        $client = new Client($config, $transport, $stateStore, $logger, $phoneNormalizer);
        $client->setIpResolver(
            static function (): ?string {
                return self::detectClientIp();
            }
        );

        return $client;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array{
     *     decision: string,
     *     decision_id: string|null,
     *     shadow_decision: string,
     *     reasons: list<string>,
     *     degraded: bool,
     *     fail_open: bool,
     *     raw: array<mixed>|null,
     *     ruleset_version: string|null
     * }
     */
    private function evaluateEvent(
        string $eventType,
        #[\SensitiveParameter]
        array $params
    ): array {
        try {
            return $this->getCoreClient()->evaluate($eventType, $params)->toArray();
        } catch (\Throwable $e) {
            $this->logFailure('Argus /v1/evaluate fail-open', 'evaluate', $e);

            return Decision::failOpen(Decision::REASON_EXCEPTION)->toArray();
        }
    }

    /**
     * The current public properties as SDK options.
     *
     * @return array<string, mixed>
     */
    private function collectOptions(): array
    {
        return [
            'enabled' => $this->isEnabled(),
            'baseUrl' => $this->baseUrl,
            'apiKey' => $this->apiKey,
            'hmacSecret' => $this->hmacSecret,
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
            'deferEvents' => $this->deferEvents,
            'idempotencyKeyPrefix' => $this->idempotencyKeyPrefix,
            'persistentConnections' => $this->persistentConnections,
        ];
    }

    private function isEnabled(): bool
    {
        $enabled = $this->enabled;
        if (is_bool($enabled)) {
            return $enabled;
        }
        if (is_string($enabled)) {
            return in_array(EntityHasher::asciiLower(trim($enabled)), ['1', 'true', 'yes', 'on'], true);
        }

        return (bool) $enabled;
    }

    /**
     * Logs with the category the single-file component used ("<class>::evaluate",
     * "<class>::recordOutcome"), computed from the concrete class so that existing
     * log target filters keep matching when this class is used through a subclass.
     *
     * @param array<string, mixed> $context
     */
    private static function writeLog(string $class, string $level, string $message, array $context): void
    {
        $methods = [
            'evaluate' => 'evaluate',
            'events' => 'recordOutcome',
            'netintel' => 'netIntel',
            'lookup' => 'lookup',
            'breaker' => 'circuitBreaker',
        ];
        $operation = is_string($context['operation'] ?? null) ? $context['operation'] : '';
        $category = $class . '::' . ($methods[$operation] ?? 'argus');

        if ($level === LoggerAdapter::ERROR) {
            Yii::error($message, $category);
        } elseif ($level === LoggerAdapter::WARNING) {
            Yii::warning($message, $category);
        } elseif ($level === LoggerAdapter::INFO) {
            Yii::info($message, $category);
        } else {
            Yii::debug($message, $category);
        }
    }

    private function logFailure(string $summary, string $method, \Throwable $e): void
    {
        try {
            // The exception message is left out on purpose: it may quote request data.
            Yii::error(
                sprintf('%s: http=0 err=unexpected %s', $summary, get_class($e)),
                get_class($this) . '::' . $method
            );
        } catch (\Throwable $ignored) {
            // Logging must never break an OTP or login flow.
        }
    }

    private static function detectClientIp(): ?string
    {
        $app = Yii::$app;
        if ($app === null || !$app->has('request')) {
            return null;
        }
        $request = $app->get('request', false);
        if ($request instanceof Request) {
            return $request->getUserIP();
        }

        return null;
    }

    /**
     * @param mixed $value
     */
    private static function intOr($value, int $default): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A\s*-?[0-9]{1,9}\s*\z/', $value) === 1) {
            return (int) trim($value);
        }

        return $default;
    }
}
