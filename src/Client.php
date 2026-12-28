<?php

declare(strict_types=1);

namespace Panoptid\Argus;

use Panoptid\Argus\CircuitBreaker\ApcuStateStore;
use Panoptid\Argus\CircuitBreaker\CircuitBreaker;
use Panoptid\Argus\CircuitBreaker\InMemoryStateStore;
use Panoptid\Argus\CircuitBreaker\StateStoreInterface;
use Panoptid\Argus\Crypto\EntityHasher;
use Panoptid\Argus\Dto\Decision;
use Panoptid\Argus\Dto\EventOutcomeResult;
use Panoptid\Argus\Dto\NetIntel;
use Panoptid\Argus\Log\LoggerAdapter;
use Panoptid\Argus\Phone\DefaultPhoneNormalizer;
use Panoptid\Argus\Phone\DialCodeMap;
use Panoptid\Argus\Phone\PhoneNormalizerInterface;
use Panoptid\Argus\Transport\CurlTransport;
use Panoptid\Argus\Transport\Response;
use Panoptid\Argus\Transport\TransportInterface;

/**
 * Framework-agnostic client of the PanoptID Argus antifraud API.
 *
 * Typical flow:
 *
 *     $decision = $client->evaluateOtpSend(['phone' => $phone, 'ip' => $ip, 'channel' => 'sms']);
 *     if ($decision->isBlock()) { ... refuse ... }
 *     // send the OTP, keep $decision->getDecisionId() next to it
 *     $client->recordOtpVerify($decisionId);   // when the user enters the right code
 *
 * Fail-open contract: evaluate*(), record*(), netIntel() and lookup() never throw and
 * never wait longer than the configured timeouts. Whatever goes wrong (network,
 * Argus, cache, logger, an error handler that turns warnings into exceptions), the
 * caller gets an "allow" decision, a negative result or null.
 *
 * Privacy contract: phone numbers, account identifiers and device identifiers never
 * leave your server. Argus receives HMAC-SHA256 hashes and a short phone prefix.
 */
class Client
{
    public const VERSION = '2.3.0';

    public const EVENT_OTP_SEND = 'otp.send';
    public const EVENT_LOGIN_ATTEMPT = 'auth.login_attempt';

    public const OUTCOME_OTP_VERIFY = 'otp.verify';
    public const OUTCOME_OTP_SEND_FAILED = 'otp.send_failed';
    public const OUTCOME_LOGIN_SUCCEEDED = 'auth.login_succeeded';
    public const OUTCOME_LOGIN_FAILED = 'auth.login_failed';
    public const OUTCOME_FRAUD_CONFIRMED = 'feedback.fraud_confirmed';
    public const OUTCOME_FALSE_POSITIVE = 'feedback.false_positive';

    /**
     * Well-known OTP delivery channel presets. Any custom lowercase slug matching
     * `^[a-z][a-z0-9_-]{1,31}$` (e.g. local messengers like `vk`, `max`, `signal`)
     * is also accepted by evaluate*().
     */
    public const CHANNELS = [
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
    public const ATTESTATION_STATUSES = ['pass', 'fail', 'none'];
    public const ATTESTATION_PROVIDERS = ['app_attest', 'play_integrity', 'firebase_app_check', 'custom'];

    private const EVALUATE_EVENTS = [self::EVENT_OTP_SEND, self::EVENT_LOGIN_ATTEMPT];

    private const OUTCOME_EVENTS = [
        self::OUTCOME_OTP_VERIFY,
        self::OUTCOME_OTP_SEND_FAILED,
        self::OUTCOME_LOGIN_SUCCEEDED,
        self::OUTCOME_LOGIN_FAILED,
        self::OUTCOME_FRAUD_CONFIRMED,
        self::OUTCOME_FALSE_POSITIVE,
    ];

    private const MAX_TOKEN_BYTES = 128;
    private const MAX_DEFERRED_EVENTS = 100;
    private const CHANNEL_PATTERN = '/\A[a-z][a-z0-9_-]{1,31}\z/';
    private const LOCALE_PATTERN = '/\A[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8}){0,3}\z/';
    private const JA4_PATTERN = '/\A[tq][0-9a-z]{9}_[0-9a-f]{12}_[0-9a-f]{12}\z/';
    private const RFC3339_PATTERN =
        '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}[Tt][0-9]{2}:[0-9]{2}:[0-9]{2}(\.[0-9]{1,9})?([Zz]|[+-][0-9]{2}:[0-9]{2})\z/';

    private Config $config;

    private TransportInterface $transport;

    /**
     * @var array{evaluate: CircuitBreaker, events: CircuitBreaker, netintel: CircuitBreaker}
     */
    private array $breakers;

    private LoggerAdapter $logger;

    private PhoneNormalizerInterface $phoneNormalizer;

    private ?EntityHasher $hasher = null;

    /**
     * @var callable|null
     */
    private $ipResolver = null;

    /**
     * @var list<array{eventType: string, payload: array<string, string>}>
     */
    private array $deferred = [];

    private bool $shutdownRegistered = false;

    /**
     * @param TransportInterface|null $transport Defaults to CurlTransport.
     * @param StateStoreInterface|null $stateStore Where circuit breaker state lives. Defaults to
     *                                             APCu when it is enabled, to process memory otherwise.
     * @param object|callable|null $logger A PSR-3 logger (Psr\Log\LoggerInterface, any version),
     *        or a callable `function (string $level, string $message, array $context): void`.
     * @param PhoneNormalizerInterface|null $phoneNormalizer Defaults to DefaultPhoneNormalizer.
     */
    public function __construct(
        Config $config,
        ?TransportInterface $transport = null,
        ?StateStoreInterface $stateStore = null,
        $logger = null,
        ?PhoneNormalizerInterface $phoneNormalizer = null
    ) {
        $this->config = $config;
        $this->logger = (new LoggerAdapter($logger))->withSecrets([$config->getApiKey(), $config->getHmacSecret()]);
        $this->transport = $transport ?? new CurlTransport($config->isPersistentConnections());

        if ($stateStore === null) {
            $stateStore = ApcuStateStore::isAvailable() ? new ApcuStateStore() : new InMemoryStateStore();
        }
        $this->breakers = [
            CircuitBreaker::ROUTE_EVALUATE => $this->createBreaker($stateStore, $config, CircuitBreaker::ROUTE_EVALUATE),
            CircuitBreaker::ROUTE_EVENTS => $this->createBreaker($stateStore, $config, CircuitBreaker::ROUTE_EVENTS),
            CircuitBreaker::ROUTE_NETINTEL => $this->createBreaker($stateStore, $config, CircuitBreaker::ROUTE_NETINTEL),
        ];

        $this->phoneNormalizer = $phoneNormalizer ?? new DefaultPhoneNormalizer();
        if ($config->getHmacSecret() !== '') {
            $this->hasher = new EntityHasher($config->getHmacSecret(), $config->getHmacKeyVersion());
        }
    }

    /**
     * Sets a callback that supplies the client IP when a call does not pass "ip".
     *
     * @param callable|null $resolver `function (): ?string`
     */
    public function setIpResolver(?callable $resolver): void
    {
        $this->ipResolver = $resolver;
    }

    /**
     * Asks Argus whether an OTP may be sent (event type "otp.send").
     *
     * Call it before you send the SMS, WhatsApp, Telegram, voice call, push or e-mail OTP.
     *
     * @param array<string, mixed> $params
     *   - phone (string): the number as entered; normalized and hashed locally, never sent
     *   - phone_country_iso (string): ISO 3166-1 alpha-2 country of the phone, when known
     *   - market_country_iso (string): optional ISO 3166-1 alpha-2 country of the business market/flow
     *     (strictly opt-in, never derived automatically; requires Argus engine >= v3.1.0)
     *   - channel (string): OTP delivery channel — well-known channels are sms, whatsapp,
     *     telegram, viber, voice, flashcall, push, rcs, email, line, zalo, wechat, kakaotalk,
     *     or any custom lowercase slug matching ^[a-z][a-z0-9_-]{1,31}$ (e.g. vk, max, signal;
     *     non-legacy channels require Argus engine >= v3.1.1)
     *   - context (array<string|int, mixed>): optional universal lowercase key/value dimensions
     *     (attributes.context, max 16 pairs; e.g. brand, locale, flow, platform). Keys and values
     *     are ASCII-trimmed and ASCII-lowercased locally; invalid or sensitive/PII entries are
     *     omitted without failing the evaluation or logging key names. Requires Argus engine >= v3.2.0.
     *   - account_id (string|int): your user identifier; hashed locally
     *   - device_id (string): app installation or device identifier; hashed locally
     *   - ip (string): client IPv4 or IPv6 address (required unless an IP resolver is set)
     *   - event_id (string): your correlation id, generated when omitted
     *   - idempotency_key (string): makes a retry of the same request return the same decision
     *   - ja4 (string): TLS JA4 fingerprint from your edge proxy
     *   - attestation (array): ['status' => pass|fail|none, 'provider' => ..., 'verified_at' => ...]
     *   - occurred_at (int): Unix time of the event, defaults to now
     */
    public function evaluateOtpSend(
        #[\SensitiveParameter]
        array $params
    ): Decision {
        return $this->evaluate(self::EVENT_OTP_SEND, $params);
    }

    /**
     * Asks Argus whether a login attempt may proceed (event type "auth.login_attempt").
     *
     * @param array<string, mixed> $params Same keys as evaluateOtpSend().
     */
    public function evaluateLoginAttempt(
        #[\SensitiveParameter]
        array $params
    ): Decision {
        return $this->evaluate(self::EVENT_LOGIN_ATTEMPT, $params);
    }

    /**
     * POST /v1/evaluate for the given event type.
     *
     * @param array<string, mixed> $params Same keys as evaluateOtpSend().
     */
    public function evaluate(
        string $eventType,
        #[\SensitiveParameter]
        array $params
    ): Decision {
        try {
            return $this->doEvaluate($eventType, $params);
        } catch (\Throwable $e) {
            $this->logThrowable('evaluate', 'Argus /v1/evaluate fail-open', $e);

            return Decision::failOpen(Decision::REASON_INTERNAL_ERROR);
        }
    }

    /**
     * The user entered the right OTP code.
     */
    public function recordOtpVerify(?string $decisionId, ?int $occurredAt = null): EventOutcomeResult
    {
        return $this->recordOutcome($decisionId, self::OUTCOME_OTP_VERIFY, $occurredAt);
    }

    /**
     * Your gateway could not deliver the OTP.
     */
    public function recordOtpSendFailed(?string $decisionId, ?int $occurredAt = null): EventOutcomeResult
    {
        return $this->recordOutcome($decisionId, self::OUTCOME_OTP_SEND_FAILED, $occurredAt);
    }

    public function recordLoginSucceeded(?string $decisionId, ?int $occurredAt = null): EventOutcomeResult
    {
        return $this->recordOutcome($decisionId, self::OUTCOME_LOGIN_SUCCEEDED, $occurredAt);
    }

    public function recordLoginFailed(?string $decisionId, ?int $occurredAt = null): EventOutcomeResult
    {
        return $this->recordOutcome($decisionId, self::OUTCOME_LOGIN_FAILED, $occurredAt);
    }

    /**
     * An analyst confirmed that the event was fraud.
     */
    public function recordFraudConfirmed(?string $decisionId, ?int $occurredAt = null): EventOutcomeResult
    {
        return $this->recordOutcome($decisionId, self::OUTCOME_FRAUD_CONFIRMED, $occurredAt);
    }

    /**
     * An analyst confirmed that a challenged or blocked event was legitimate.
     */
    public function recordFalsePositive(?string $decisionId, ?int $occurredAt = null): EventOutcomeResult
    {
        return $this->recordOutcome($decisionId, self::OUTCOME_FALSE_POSITIVE, $occurredAt);
    }

    /**
     * POST /v1/events: reports what happened after a decision.
     *
     * @param string|null $decisionId The id returned by evaluate*(). Null (a fail-open
     *                                decision) is accepted and ignored.
     * @param string $eventType One of the OUTCOME_* constants.
     * @param int|null $occurredAt Unix time of the outcome, defaults to now.
     */
    public function recordOutcome(?string $decisionId, string $eventType, ?int $occurredAt = null): EventOutcomeResult
    {
        try {
            return $this->doRecordOutcome($decisionId, $eventType, $occurredAt);
        } catch (\Throwable $e) {
            $this->logThrowable('events', 'Argus /v1/events failed', $e);

            return EventOutcomeResult::failed(0, EventOutcomeResult::REASON_INTERNAL_ERROR);
        }
    }

    /**
     * GET /v1/netintel/{ip}: geolocation, autonomous system and network type of an address.
     *
     * @return NetIntel|null Null when the address is invalid or Argus gave no usable answer.
     */
    public function netIntel(string $ip): ?NetIntel
    {
        try {
            if (!$this->config->isEnabled()) {
                return null;
            }
            $ip = trim($ip);
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                $this->logger->debug('Argus /v1/netintel skipped: invalid IP address', ['operation' => 'netintel']);

                return null;
            }
            $breaker = $this->getCircuitBreaker(CircuitBreaker::ROUTE_NETINTEL);
            if (!$breaker->allowRequest()) {
                return null;
            }

            // The address goes into the path verbatim. An IPv6 address must not be
            // percent-encoded: the server parses the raw path segment.
            $response = $this->send(
                'GET',
                '/v1/netintel/' . $ip,
                $this->authHeaders(),
                null,
                $this->config->getNetIntelTimeoutMs()
            );

            $body = $response->getDecodedBody();
            if ($response->getStatusCode() === 200 && is_array($body) && is_string($body['ip'] ?? null)) {
                $breaker->recordSuccess();

                return NetIntel::fromResponse($body);
            }

            $this->handleFailure(CircuitBreaker::ROUTE_NETINTEL, 'Argus /v1/netintel failed:', $response);

            return null;
        } catch (\Throwable $e) {
            $this->logThrowable('netintel', 'Argus /v1/netintel failed', $e);

            return null;
        }
    }

    /**
     * GET /lookup/{ip}: public geolocation of an address. No API key is sent.
     *
     * The public route is independent of the circuit breaker in both directions, as in
     * the other PanoptID SDKs: an open breaker does not skip it, and its failures (it has
     * its own per-address rate limit) never open the breaker of the antifraud calls.
     *
     * @param array<string, mixed> $options Optional query parameters:
     *                                      - locale (string): preferred response language; the Argus server
     *                                        supports "en", "de", "es", "fr", "ja", "pt-BR", "ru", and "zh-CN"
     *                                        (case-sensitive). Unsupported values trigger HTTP 400 (logged at
     *                                        warning level) and return null.
     *                                      - extended (bool): request extended geolocation fields (extended=1)
     *
     * @return array<mixed>|null The decoded response ("ip", "country", "city", "location",
     *                           "network", ...), or null when the address is invalid,
     *                           private, unknown, or Argus gave no usable answer.
     */
    public function lookup(string $ip, array $options = []): ?array
    {
        try {
            if (!$this->config->isEnabled()) {
                return null;
            }
            $ip = trim($ip);
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                $this->logger->debug('Argus /lookup skipped: invalid IP address', ['operation' => 'lookup']);

                return null;
            }

            $path = '/lookup/' . $ip;
            $query = self::buildLookupQuery($options);
            if ($query !== '') {
                $path .= '?' . $query;
            }

            $response = $this->send(
                'GET',
                $path,
                ['Accept' => 'application/json'],
                null,
                $this->config->getNetIntelTimeoutMs()
            );

            $status = $response->getStatusCode();
            $body = $response->getDecodedBody();
            if ($status === 200 && is_array($body)) {
                return $body;
            }
            if ($status === 404 || ($status === 400 && strpos($query, 'locale=') === false)) {
                // An unknown or private/reserved address is a normal answer, not a failure;
                // HTTP 400 with an explicit locale logs a warning below so unsupported locales surface.
                return null;
            }

            $this->logger->warning(
                sprintf('Argus /lookup failed: http=%d err=%s', $status, self::describe($response)),
                ['operation' => 'lookup', 'http_status' => $status]
            );

            return null;
        } catch (\Throwable $e) {
            $this->logThrowable('lookup', 'Argus /lookup failed', $e);

            return null;
        }
    }

    /**
     * Sends the outcomes queued by deferEvents now.
     *
     * The SDK calls this by itself at the end of the PHP request. Call it yourself at
     * the end of each job in a long-running worker, where "end of request" never comes.
     *
     * An outcome that meets a transport error is sent once more: Argus deduplicates
     * outcomes, so the second attempt can never count one twice. Outcomes that are
     * still not accepted are dropped, with one warning that gives their number.
     *
     * @return int Number of outcomes Argus accepted.
     */
    public function flushDeferredEvents(): int
    {
        $pending = count($this->deferred);
        $accepted = 0;
        try {
            while ($this->deferred !== []) {
                $item = array_shift($this->deferred);
                $result = $this->sendOutcome($item['eventType'], $item['payload']);
                if ($result->getReason() === EventOutcomeResult::REASON_TRANSPORT_ERROR) {
                    $result = $this->sendOutcome($item['eventType'], $item['payload']);
                }
                if ($result->isAccepted()) {
                    $accepted++;
                }
            }
        } catch (\Throwable $e) {
            $this->deferred = [];
            $this->logThrowable('events', 'Argus /v1/events failed', $e);
        }

        $dropped = $pending - $accepted;
        if ($dropped > 0) {
            $this->logger->warning(
                sprintf('Argus /v1/events: %d of %d deferred outcome(s) dropped', $dropped, $pending),
                ['operation' => 'events', 'dropped' => $dropped]
            );
        }

        return $accepted;
    }

    /**
     * Number of outcomes waiting to be sent.
     */
    public function countDeferredEvents(): int
    {
        return count($this->deferred);
    }

    /**
     * Shutdown hook registered by deferEvents: lets the web server finish the response
     * and releases the session lock, then sends the queued outcomes.
     *
     * @internal
     */
    public function handleShutdown(): void
    {
        try {
            if ($this->deferred === []) {
                return;
            }
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            }
            if (function_exists('session_status') && session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
        } catch (\Throwable $e) {
            // Finishing the response early is an optimisation, never a requirement.
        }

        $this->flushDeferredEvents();
    }

    /**
     * Normalizes a phone number to strict E.164 with the configured normalizer.
     *
     * @param string|null $countryIso Country used to read a national format; defaults to
     *                                the configured defaultCountryIso.
     */
    public function normalizePhone(
        #[\SensitiveParameter]
        string $raw,
        ?string $countryIso = null
    ): ?string {
        try {
            $e164 = $this->phoneNormalizer->normalize($raw, $countryIso ?? $this->config->getDefaultCountryIso());

            return $e164 !== null && DefaultPhoneNormalizer::isE164($e164) ? $e164 : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function getConfig(): Config
    {
        return $this->config;
    }

    /**
     * Returns the circuit breaker for the given route ("evaluate", "events" or "netintel").
     *
     * Defaults to the "evaluate" route when omitted.
     */
    public function getCircuitBreaker(string $route = CircuitBreaker::ROUTE_EVALUATE): CircuitBreaker
    {
        if ($route === CircuitBreaker::ROUTE_EVENTS) {
            return $this->breakers[CircuitBreaker::ROUTE_EVENTS];
        }
        if ($route === CircuitBreaker::ROUTE_NETINTEL) {
            return $this->breakers[CircuitBreaker::ROUTE_NETINTEL];
        }

        return $this->breakers[CircuitBreaker::ROUTE_EVALUATE];
    }

    /**
     * The hasher used for entity identifiers, null when no HMAC secret is configured
     * (which is only possible for a disabled client).
     */
    public function getHasher(): ?EntityHasher
    {
        return $this->hasher;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'version' => self::VERSION,
            'config' => $this->config->toArray(),
            'transport' => get_class($this->transport),
            'breakerNamespace' => $this->getCircuitBreaker()->getNamespace(),
            'deferredEvents' => count($this->deferred),
        ];
    }

    /**
     * Refuses serialization so credentials and transport state cannot leak.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new \LogicException(static::class . ' cannot be serialized.');
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        throw new \LogicException(static::class . ' cannot be unserialized.');
    }

    private function createBreaker(StateStoreInterface $stateStore, Config $config, string $route): CircuitBreaker
    {
        return new CircuitBreaker(
            $stateStore,
            $config->getBaseUrl(),
            $config->getBreakerFailureThreshold(),
            $config->getBreakerOpenSeconds(),
            $this->logger,
            null,
            $config->getApiKey(),
            $route,
            $config->getBreakerMisconfigurationThreshold()
        );
    }

    /**
     * @param array<string, mixed> $params
     */
    private function doEvaluate(
        string $eventType,
        #[\SensitiveParameter]
        array $params
    ): Decision {
        if (!$this->config->isEnabled()) {
            return Decision::failOpen(Decision::REASON_DISABLED);
        }
        if (!in_array($eventType, self::EVALUATE_EVENTS, true)) {
            $this->logger->warning(
                'Argus /v1/evaluate skipped: unsupported event type',
                ['operation' => 'evaluate']
            );

            return Decision::failOpen(Decision::REASON_INVALID_EVENT_TYPE);
        }
        $breaker = $this->getCircuitBreaker(CircuitBreaker::ROUTE_EVALUATE);
        if (!$breaker->allowRequest()) {
            return Decision::failOpen(Decision::REASON_BREAKER_OPEN);
        }

        $ip = $this->resolveIp($params);
        if ($ip === null) {
            $this->logger->warning(
                'Argus /v1/evaluate skipped: invalid or missing client IP',
                ['operation' => 'evaluate', 'event_type' => $eventType]
            );

            return Decision::failOpen(Decision::REASON_INVALID_IP);
        }

        $payload = $this->buildEvaluatePayload($eventType, $params, $ip);
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            $this->logger->warning(
                sprintf('Argus /v1/evaluate fail-open: type=%s http=0 err=request could not be encoded', $eventType),
                ['operation' => 'evaluate', 'event_type' => $eventType]
            );

            return Decision::failOpen(Decision::REASON_INTERNAL_ERROR);
        }

        $headers = $this->authHeaders();
        $headers['Content-Type'] = 'application/json';
        $idempotencyKey = self::scalarString($params['idempotency_key'] ?? null);
        $idempotencyKey = $idempotencyKey !== null ? trim($idempotencyKey) : '';
        if ($idempotencyKey !== '') {
            $headers['Idempotency-Key'] = $this->sanitizeIdempotencyKey($idempotencyKey);
        }

        $response = $this->send('POST', '/v1/evaluate', $headers, $json, $this->config->getTimeoutMs());

        if ($response->getStatusCode() === 200) {
            $body = $response->getDecodedBody();
            $verdict = is_array($body) ? ($body['decision'] ?? null) : null;
            if (is_array($body) && is_string($verdict)) {
                $breaker->recordSuccess();
                if (!Decision::isValidAction($verdict)) {
                    $this->logger->warning(
                        sprintf('Argus /v1/evaluate fail-open: type=%s http=200 err=unknown decision verdict', $eventType),
                        ['operation' => 'evaluate', 'event_type' => $eventType, 'http_status' => 200]
                    );

                    return Decision::failOpen(Decision::REASON_INVALID_RESPONSE);
                }

                return Decision::fromResponse($body);
            }

            $breaker->recordFailure();
            $this->logger->warning(
                sprintf('Argus /v1/evaluate fail-open: type=%s http=200 err=response is not a decision', $eventType),
                ['operation' => 'evaluate', 'event_type' => $eventType, 'http_status' => 200]
            );

            return Decision::failOpen(Decision::REASON_INVALID_RESPONSE);
        }

        $reason = $this->handleFailure(
            CircuitBreaker::ROUTE_EVALUATE,
            sprintf('Argus /v1/evaluate fail-open: type=%s', $eventType),
            $response
        );

        return Decision::failOpen($reason);
    }

    /**
     * Builds the request body. Only fields defined by the API contract are produced:
     * the server rejects unknown fields, and an invalid optional signal must cost the
     * signal, never the whole evaluation.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function buildEvaluatePayload(
        string $eventType,
        #[\SensitiveParameter]
        array $params,
        string $ip
    ): array {
        $entities = [];
        $attributes = [];
        $signals = [];

        $explicitIso = self::countryIso($params['phone_country_iso'] ?? null);
        $phone = self::scalarString($params['phone'] ?? null);
        if ($phone !== null && trim($phone) !== '') {
            $e164 = $this->normalizePhone($phone, $explicitIso);
            if ($e164 === null) {
                $this->logger->debug(
                    'Argus /v1/evaluate: phone number could not be normalized; phone signals omitted',
                    ['operation' => 'evaluate', 'event_type' => $eventType]
                );
            } else {
                if ($this->hasher !== null) {
                    $entities['phone_hash'] = $this->hasher->hashPhone($e164);
                }
                // The prefix is sent whenever the number is valid, with or without a known
                // country: the server derives the country from the prefix itself. It never
                // reveals the last four digits, so a short number is cut further, or left out.
                $prefix = DialCodeMap::safePrefix($e164, $this->config->getPhonePrefixDigits());
                if ($prefix !== null) {
                    $attributes['phone_prefix'] = $prefix;
                }
                // As on the server and in the other SDKs, the country of the number itself
                // wins; the caller's country only fills in when the number resolves to none.
                $derivedIso = DialCodeMap::countryIsoFromPrefix($e164) ?? $explicitIso;
                if ($derivedIso !== null) {
                    $attributes['phone_country_iso'] = $derivedIso;
                }
            }
        }
        if ($explicitIso !== null && !isset($attributes['phone_country_iso'])) {
            $attributes['phone_country_iso'] = $explicitIso;
        }

        $marketIso = self::countryIso($params['market_country_iso'] ?? null);
        if ($marketIso !== null) {
            $attributes['market_country_iso'] = $marketIso;
        }

        $account = self::scalarString($params['account_id'] ?? null);
        if ($this->hasher !== null && $account !== null && trim($account) !== '') {
            $entities['account_hash'] = $this->hasher->hashAccount($account);
        }

        $device = self::scalarString($params['device_id'] ?? null);
        if ($this->hasher !== null && $device !== null && trim($device) !== '') {
            $entities['device_hash'] = $this->hasher->hashDevice($device);
        }

        $channel = $params['channel'] ?? null;
        if (is_string($channel)) {
            $channel = EntityHasher::asciiLower(trim($channel));
            if (preg_match(self::CHANNEL_PATTERN, $channel) === 1) {
                $attributes['channel'] = $channel;
            }
        }

        if (array_key_exists('context', $params)) {
            $sanitized = ContextSanitizer::sanitize($params['context']);
            if ($sanitized['context'] !== null) {
                $attributes['context'] = $sanitized['context'];
            }
            if ($sanitized['invalidContainer'] || $sanitized['dropped'] > 0) {
                $this->logger->warning(
                    $sanitized['invalidContainer']
                        ? 'Argus /v1/evaluate: context must be an array; omitted'
                        : 'Argus /v1/evaluate: invalid or sensitive context entries omitted',
                    [
                        'operation' => 'evaluate',
                        'event_type' => $eventType,
                        'dropped' => $sanitized['dropped'],
                    ]
                );
            }
        }

        $ja4 = $params['ja4'] ?? null;
        if (is_string($ja4) && preg_match(self::JA4_PATTERN, trim($ja4)) === 1) {
            $signals['ja4'] = trim($ja4);
        }

        $attestation = self::buildAttestation($params['attestation'] ?? null);
        if ($attestation !== null) {
            $signals['attestation'] = $attestation;
        }

        $eventId = self::scalarString($params['event_id'] ?? null);
        $eventId = $eventId !== null ? trim($eventId) : '';
        if ($eventId === '') {
            $eventId = 'evt_' . bin2hex(random_bytes(12));
        } elseif (!self::isCleanToken($eventId)) {
            $eventId = hash('sha256', $eventId);
        }

        $occurredAt = $params['occurred_at'] ?? null;
        $payload = [
            'event_id' => $eventId,
            'event_type' => $eventType,
            'occurred_at' => self::formatTime(is_int($occurredAt) && $occurredAt > 0 ? $occurredAt : time()),
            'ip' => $ip,
        ];

        // Empty groups are left out: PHP would encode an empty array as [] where the
        // API expects an object.
        if ($entities !== []) {
            $payload['entities'] = $entities;
        }
        if ($attributes !== []) {
            $payload['attributes'] = $attributes;
        }
        if ($signals !== []) {
            $payload['signals'] = $signals;
        }

        return $payload;
    }

    private function doRecordOutcome(?string $decisionId, string $eventType, ?int $occurredAt): EventOutcomeResult
    {
        if (!$this->config->isEnabled()) {
            return EventOutcomeResult::skipped(EventOutcomeResult::REASON_DISABLED);
        }
        if ($decisionId === null || trim($decisionId) === '') {
            return EventOutcomeResult::skipped(EventOutcomeResult::REASON_MISSING_DECISION_ID);
        }

        $decisionId = EntityHasher::asciiLower(trim($decisionId));
        if (!Decision::isDecisionId($decisionId)) {
            $this->logger->debug(
                'Argus /v1/events skipped: decision id is not a UUID version 7',
                ['operation' => 'events', 'event_type' => $eventType]
            );

            return EventOutcomeResult::skipped(EventOutcomeResult::REASON_INVALID_DECISION_ID);
        }
        if (!in_array($eventType, self::OUTCOME_EVENTS, true)) {
            $this->logger->warning(
                'Argus /v1/events skipped: unsupported outcome event type',
                ['operation' => 'events']
            );

            return EventOutcomeResult::skipped(EventOutcomeResult::REASON_INVALID_EVENT_TYPE);
        }

        $payload = [
            'decision_id' => $decisionId,
            'event_type' => $eventType,
            'occurred_at' => self::formatTime($occurredAt !== null && $occurredAt > 0 ? $occurredAt : time()),
        ];

        if (!$this->config->isDeferEvents()) {
            return $this->sendOutcome($eventType, $payload);
        }

        if (count($this->deferred) >= self::MAX_DEFERRED_EVENTS) {
            // A long-running worker that never reaches "end of request": keep memory bounded.
            $this->flushDeferredEvents();
        }
        $this->deferred[] = ['eventType' => $eventType, 'payload' => $payload];
        if (!$this->shutdownRegistered) {
            $this->shutdownRegistered = true;
            register_shutdown_function([$this, 'handleShutdown']);
        }

        return EventOutcomeResult::deferred();
    }

    /**
     * @param array<string, string> $payload
     */
    private function sendOutcome(string $eventType, array $payload): EventOutcomeResult
    {
        $breaker = $this->getCircuitBreaker(CircuitBreaker::ROUTE_EVENTS);
        if (!$breaker->allowRequest()) {
            return EventOutcomeResult::skipped(EventOutcomeResult::REASON_BREAKER_OPEN);
        }

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            return EventOutcomeResult::failed(0, EventOutcomeResult::REASON_INTERNAL_ERROR);
        }

        $headers = $this->authHeaders();
        $headers['Content-Type'] = 'application/json';
        $response = $this->send('POST', '/v1/events', $headers, $json, $this->config->getEventsTimeoutMs());

        if ($response->getStatusCode() === 202) {
            $body = $response->getDecodedBody();
            $accepted = is_array($body) ? ($body['accepted'] ?? null) : null;
            if (is_array($body) && is_bool($accepted)) {
                $breaker->recordSuccess();
                $deduplicated = ($body['deduplicated'] ?? false) === true;

                return $accepted
                    ? EventOutcomeResult::accepted($deduplicated)
                    : EventOutcomeResult::fromResponse(false, $deduplicated);
            }

            $breaker->recordFailure();
            $this->logger->warning(
                sprintf('Argus /v1/events failed: type=%s http=202 err=response is not an outcome acknowledgement', $eventType),
                ['operation' => 'events', 'event_type' => $eventType, 'http_status' => 202]
            );

            return EventOutcomeResult::failed(202, EventOutcomeResult::REASON_INVALID_RESPONSE);
        }

        $reason = $this->handleFailure(
            CircuitBreaker::ROUTE_EVENTS,
            sprintf('Argus /v1/events failed: type=%s', $eventType),
            $response
        );

        return EventOutcomeResult::failed($response->getStatusCode(), $reason);
    }

    /**
     * Sends one request and converts anything a transport may throw into a transport
     * error, so that the circuit breaker sees every failure.
     *
     * @param array<string, string> $headers
     */
    private function send(
        string $method,
        string $path,
        #[\SensitiveParameter]
        array $headers,
        ?string $body,
        int $timeoutMs
    ): Response {
        try {
            return $this->transport->request(
                $method,
                $this->config->getBaseUrl() . $path,
                $headers,
                $body,
                min($this->config->getConnectTimeoutMs(), $timeoutMs),
                $timeoutMs
            );
        } catch (\Throwable $e) {
            return Response::transportError('transport exception: ' . get_class($e));
        }
    }

    /**
     * Logs a non-success response of an authenticated call, updates the circuit breaker
     * and names the failure.
     *
     * @return string "transport_error", "rate_limited" or "http_<status>".
     */
    private function handleFailure(string $operation, string $summary, Response $response): string
    {
        $breaker = $this->getCircuitBreaker($operation);
        $status = $response->getStatusCode();
        $detail = self::describe($response);
        $message = sprintf('%s http=%d err=%s', $summary, $status, $detail);
        $context = ['operation' => $operation, 'http_status' => $status];

        if (in_array($status, [401, 403, 404], true)) {
            $seconds = $this->config->getBreakerMisconfigOpenSeconds();
            $opened = $breaker->recordMisconfiguration($seconds);
            if ($opened) {
                $this->logger->error(
                    sprintf(
                        '%s -- Argus rejected the request with HTTP %d: check baseUrl and apiKey. '
                        . 'Every call on this route fails open until this is fixed; next attempt in %d s.',
                        $message,
                        $status,
                        $seconds
                    ),
                    $context
                );
            } else {
                $this->logger->error(
                    sprintf(
                        '%s -- Argus rejected the request with HTTP %d: check baseUrl and apiKey.',
                        $message,
                        $status
                    ),
                    $context
                );
            }

            return 'http_' . $status;
        }

        if ($status === 429) {
            $breaker->open($this->retryAfterSeconds($response));
            $this->logger->warning($message, $context);

            return Decision::REASON_RATE_LIMITED;
        }

        if ($status === 0 || $status >= 500 || $status < 400) {
            $breaker->recordFailure();
            $this->logger->warning($message, $context);

            return $status === 0 ? Decision::REASON_TRANSPORT_ERROR : 'http_' . $status;
        }

        // Any other 4xx: Argus is healthy and refused this particular request, which
        // points at an integration problem worth an error record.
        $breaker->recordSuccess();
        if (strpos($detail, 'occurred_at:out_of_range') !== false) {
            $message .= ' -- the clock of this host differs from the Argus clock by more than the allowed'
                . ' window; synchronise it (NTP) and run argus-doctor';
        }
        $this->logger->error($message, $context);

        return 'http_' . $status;
    }

    /**
     * Describes a failed response without copying the response body into a log:
     * only the problem title and the "field:code" pairs of a validation error.
     */
    private static function describe(Response $response): string
    {
        if ($response->isTransportError()) {
            return $response->getError();
        }
        $body = $response->getDecodedBody();
        if ($body === null) {
            return '';
        }

        $parts = [];
        if (is_string($body['title'] ?? null)) {
            $parts[] = substr($body['title'], 0, 80);
        }
        if (is_array($body['errors'] ?? null)) {
            $fields = [];
            foreach (array_slice($body['errors'], 0, 5) as $error) {
                if (is_array($error) && is_string($error['field'] ?? null) && is_string($error['code'] ?? null)) {
                    $fields[] = substr($error['field'], 0, 64) . ':' . substr($error['code'], 0, 32);
                }
            }
            if ($fields !== []) {
                $parts[] = '[' . implode(', ', $fields) . ']';
            }
        }

        return implode(' ', $parts);
    }

    private function retryAfterSeconds(Response $response): int
    {
        $seconds = 1;
        $value = $response->getHeader('Retry-After');
        if ($value !== null) {
            $value = trim($value);
            if (preg_match('/\A[0-9]{1,9}\z/', $value) === 1) {
                $seconds = (int) $value;
            } elseif (preg_match('/\A[A-Za-z]{3,9},? [0-9A-Za-z:, \-]{10,40}\z/', $value) === 1) {
                // An HTTP date ("Sun, 06 Nov 1994 08:49:37 GMT"). Anything else, such as
                // "-5", must not reach strtotime(), which would read it as a relative time.
                $timestamp = strtotime($value);
                if ($timestamp !== false) {
                    $seconds = $timestamp - time();
                }
            }
        }

        return max(1, min($seconds, $this->config->getBreakerMaxRetryAfter()));
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(): array
    {
        return [
            'Authorization' => 'Bearer ' . $this->config->getApiKey(),
            'Accept' => 'application/json',
        ];
    }

    /**
     * @param array<string, mixed> $params
     */
    private function resolveIp(
        #[\SensitiveParameter]
        array $params
    ): ?string {
        $ip = self::scalarString($params['ip'] ?? null);
        $ip = $ip !== null ? trim($ip) : '';

        if ($ip === '' && $this->ipResolver !== null) {
            try {
                $resolved = ($this->ipResolver)();
            } catch (\Throwable $e) {
                $resolved = null;
            }
            $ip = is_string($resolved) ? trim($resolved) : '';
        }

        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        return $ip;
    }

    /**
     * An Idempotency-Key must be at most 128 bytes of printable ASCII. A key that is
     * longer, or that contains CR, LF or any other unsafe byte, is replaced by its
     * SHA-256 so that the same input still maps to the same key.
     */
    private function sanitizeIdempotencyKey(string $key): string
    {
        $prefix = $this->config->getIdempotencyKeyPrefix();
        $full = $prefix . $key;
        if (strlen($full) <= self::MAX_TOKEN_BYTES && preg_match('/\A[\x21-\x7E][\x20-\x7E]*\z/', $full) === 1) {
            return $full;
        }

        return $prefix . hash('sha256', $full);
    }

    /**
     * An event id must be at most 128 bytes of valid UTF-8 without control characters.
     */
    private static function isCleanToken(string $value): bool
    {
        return strlen($value) <= self::MAX_TOKEN_BYTES
            && preg_match('//u', $value) === 1
            && preg_match('/\p{Cc}/u', $value) !== 1;
    }

    /**
     * @param mixed $value
     *
     * @return array<string, string>|null
     */
    private static function buildAttestation($value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        $status = array_key_exists('status', $value) ? $value['status'] : 'none';
        if ($status === null) {
            $status = 'none';
        }
        if (!is_string($status)) {
            return null;
        }
        $status = EntityHasher::asciiLower(trim($status));
        if ($status === '') {
            $status = 'none';
        }
        if (!in_array($status, self::ATTESTATION_STATUSES, true)) {
            return null;
        }

        $attestation = ['status' => $status];

        $provider = $value['provider'] ?? null;
        if (is_string($provider)) {
            $provider = EntityHasher::asciiLower(trim($provider));
            if (in_array($provider, self::ATTESTATION_PROVIDERS, true)) {
                $attestation['provider'] = $provider;
            }
        }

        $verifiedAt = self::rfc3339($value['verified_at'] ?? null);
        if ($verifiedAt !== null) {
            $attestation['verified_at'] = $verifiedAt;
        }

        return $attestation;
    }

    /**
     * Accepts a Unix time, a DateTimeInterface or an RFC 3339 string and returns
     * RFC 3339 in UTC; null for anything else.
     *
     * @param mixed $value
     */
    private static function rfc3339($value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return self::formatTime($value->getTimestamp());
        }
        if (is_int($value)) {
            return $value > 0 ? self::formatTime($value) : null;
        }
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);
        if (preg_match('/\A[0-9]{9,11}\z/', $value) === 1) {
            return self::formatTime((int) $value);
        }
        if (preg_match(self::RFC3339_PATTERN, $value) !== 1) {
            return null;
        }
        try {
            return self::formatTime((new \DateTimeImmutable($value))->getTimestamp());
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function formatTime(int $timestamp): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }

    /**
     * @param mixed $value
     */
    private static function countryIso($value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $iso = strtr(trim($value), 'abcdefghijklmnopqrstuvwxyz', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ');

        return preg_match('/\A[A-Z]{2}\z/', $iso) === 1 ? $iso : null;
    }

    /**
     * Builds the optional query string for GET /lookup/{ip}.
     *
     * @param array<string, mixed> $options
     */
    private static function buildLookupQuery(array $options): string
    {
        $parts = [];
        if (($options['extended'] ?? false) === true) {
            $parts[] = 'extended=1';
        }
        $locale = $options['locale'] ?? null;
        if (is_string($locale)) {
            $locale = trim($locale);
            if (preg_match(self::LOCALE_PATTERN, $locale) === 1) {
                $parts[] = 'locale=' . $locale;
            }
        }

        return implode('&', $parts);
    }

    /**
     * @param mixed $value
     */
    private static function scalarString(
        #[\SensitiveParameter]
        $value
    ): ?string {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_object($value) && method_exists($value, '__toString')) {
            return (string) $value;
        }

        return null;
    }

    private function logThrowable(string $operation, string $summary, \Throwable $e): void
    {
        // The exception message is deliberately left out: it may quote request data.
        $this->logger->error(
            sprintf('%s: http=0 err=unexpected %s at %s:%d', $summary, get_class($e), basename($e->getFile()), $e->getLine()),
            ['operation' => $operation]
        );
    }
}
