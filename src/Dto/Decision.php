<?php

declare(strict_types=1);

namespace Panoptid\Argus\Dto;

/**
 * Result of POST /v1/evaluate, or the fail-open substitute for it.
 *
 * Act on getDecision() only: "allow", "challenge" or "block". When Argus could not be
 * reached, was disabled, or answered with an error, the SDK returns "allow" with
 * isFailOpen() true and a null decision id. Fail-open decisions cannot be reported
 * back, which the record*() methods handle for you by ignoring a null id.
 */
final class Decision
{
    public const ALLOW = 'allow';
    public const CHALLENGE = 'challenge';
    public const BLOCK = 'block';

    public const REASON_DISABLED = 'disabled';
    public const REASON_BREAKER_OPEN = 'breaker_open';
    public const REASON_INVALID_IP = 'invalid_ip';
    public const REASON_INVALID_EVENT_TYPE = 'invalid_event_type';
    public const REASON_INVALID_RESPONSE = 'invalid_response';
    public const REASON_TRANSPORT_ERROR = 'transport_error';
    public const REASON_RATE_LIMITED = 'rate_limited';
    public const REASON_INTERNAL_ERROR = 'internal_error';

    /**
     * @deprecated Use self::REASON_INTERNAL_ERROR ('internal_error').
     */
    public const REASON_EXCEPTION = self::REASON_INTERNAL_ERROR;

    private const UUID_V7 = '/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';

    private string $decision = self::ALLOW;

    private ?string $decisionId = null;

    private ?string $rulesetVersion = null;

    private string $shadowDecision = self::ALLOW;

    /**
     * @var list<array{rule_id: string, action: string, reason_code: string}>
     */
    private array $matchedRules = [];

    /**
     * @var list<string>
     */
    private array $reasons = [];

    private bool $degraded = false;

    /**
     * @var list<string>
     */
    private array $degradedComponents = [];

    /**
     * @var list<string>
     */
    private array $degradedSignals = [];

    /**
     * @var array<string, mixed>
     */
    private array $enrichment = [];

    private bool $failOpen = false;

    private ?string $failOpenReason = null;

    /**
     * @var array<mixed>|null
     */
    private ?array $raw = null;

    private function __construct()
    {
    }

    /**
     * Builds a decision from a decoded 200 response of POST /v1/evaluate.
     *
     * Unknown or malformed fields fall back to the safe value instead of failing.
     *
     * @param array<mixed> $body
     */
    public static function fromResponse(array $body): self
    {
        $decision = $body['decision'] ?? null;
        if (!self::isValidAction($decision)) {
            return self::failOpen(self::REASON_INVALID_RESPONSE);
        }

        $self = new self();
        $self->raw = $body;
        $self->decision = self::action($decision);

        $id = $body['decision_id'] ?? null;
        $self->decisionId = is_string($id) && self::isDecisionId($id) ? $id : null;

        $version = $body['ruleset_version'] ?? null;
        $self->rulesetVersion = is_string($version) && $version !== '' ? $version : null;

        $shadow = $body['shadow'] ?? null;
        if (is_array($shadow)) {
            $self->shadowDecision = self::action($shadow['decision'] ?? null);
            $rules = $shadow['matched_rules'] ?? null;
            if (is_array($rules)) {
                foreach ($rules as $rule) {
                    if (!is_array($rule)) {
                        continue;
                    }
                    $self->matchedRules[] = [
                        'rule_id' => self::str($rule['rule_id'] ?? null),
                        'action' => self::str($rule['action'] ?? null),
                        'reason_code' => self::str($rule['reason_code'] ?? null),
                    ];
                }
            }
        }

        $self->reasons = self::strings($body['reasons'] ?? null);
        $self->degraded = ($body['degraded'] ?? false) === true;
        $self->degradedComponents = self::strings($body['degraded_components'] ?? null);
        $self->degradedSignals = self::strings($body['degraded_signals'] ?? null);

        $enrichment = $body['enrichment'] ?? null;
        if (is_array($enrichment)) {
            foreach ($enrichment as $key => $value) {
                if (is_string($key)) {
                    $self->enrichment[$key] = $value;
                }
            }
        }

        return $self;
    }

    /**
     * The decision returned when Argus gave no usable answer: always "allow".
     *
     * @param string $reason One of the REASON_* constants, or "http_<status>".
     */
    public static function failOpen(string $reason): self
    {
        $self = new self();
        $self->degraded = true;
        $self->failOpen = true;
        $self->failOpenReason = $reason;

        return $self;
    }

    /**
     * Whether $value is one of the enforced verdict values ("allow", "challenge" or "block").
     *
     * @param mixed $value
     */
    public static function isValidAction($value): bool
    {
        return in_array($value, [self::ALLOW, self::CHALLENGE, self::BLOCK], true);
    }

    /**
     * Whether $value is a decision id the SDK can report an outcome for
     * (a lower-case UUID version 7).
     */
    public static function isDecisionId(string $value): bool
    {
        return preg_match(self::UUID_V7, $value) === 1;
    }

    /**
     * The verdict to enforce: "allow", "challenge" or "block".
     */
    public function getDecision(): string
    {
        return $this->decision;
    }

    public function isAllow(): bool
    {
        return $this->decision === self::ALLOW;
    }

    public function isChallenge(): bool
    {
        return $this->decision === self::CHALLENGE;
    }

    public function isBlock(): bool
    {
        return $this->decision === self::BLOCK;
    }

    /**
     * Identifier to store next to the OTP or login attempt and pass to record*().
     * Null for a fail-open decision.
     */
    public function getDecisionId(): ?string
    {
        return $this->decisionId;
    }

    /**
     * Version of the rule bundle that produced the decision, null when failing open.
     */
    public function getRulesetVersion(): ?string
    {
        return $this->rulesetVersion;
    }

    /**
     * What the rules running in shadow mode would have decided. Informational: never enforce it.
     */
    public function getShadowDecision(): string
    {
        return $this->shadowDecision;
    }

    /**
     * Rules matched in shadow mode.
     *
     * @return list<array{rule_id: string, action: string, reason_code: string}>
     */
    public function getMatchedRules(): array
    {
        return $this->matchedRules;
    }

    /**
     * Machine-readable reason codes of the enforced decision.
     *
     * @return list<string>
     */
    public function getReasons(): array
    {
        return $this->reasons;
    }

    /**
     * True when Argus answered with reduced accuracy, and always true when failing open.
     */
    public function isDegraded(): bool
    {
        return $this->degraded;
    }

    /**
     * @return list<string>
     */
    public function getDegradedComponents(): array
    {
        return $this->degradedComponents;
    }

    /**
     * @return list<string>
     */
    public function getDegradedSignals(): array
    {
        return $this->degradedSignals;
    }

    /**
     * IP enrichment summary: "ip_country_iso", "asn", "net_type" and "is_tor".
     *
     * @return array<string, mixed>
     */
    public function getEnrichment(): array
    {
        return $this->enrichment;
    }

    /**
     * True when this decision did not come from Argus.
     */
    public function isFailOpen(): bool
    {
        return $this->failOpen;
    }

    /**
     * Why the SDK failed open: a REASON_* constant or "http_<status>". Null otherwise.
     */
    public function getFailOpenReason(): ?string
    {
        return $this->failOpenReason;
    }

    /**
     * The decoded response body exactly as Argus sent it, null when failing open.
     *
     * @return array<mixed>|null
     */
    public function getRaw(): ?array
    {
        return $this->raw;
    }

    /**
     * Plain array with stable keys, the shape used by the Yii2 component.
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
    public function toArray(): array
    {
        return [
            'decision' => $this->decision,
            'decision_id' => $this->decisionId,
            'shadow_decision' => $this->shadowDecision,
            'reasons' => $this->reasons,
            'degraded' => $this->degraded,
            'fail_open' => $this->failOpen,
            'raw' => $this->raw,
            'ruleset_version' => $this->rulesetVersion,
        ];
    }

    /**
     * @param mixed $value
     */
    private static function action($value): string
    {
        return in_array($value, [self::ALLOW, self::CHALLENGE, self::BLOCK], true) ? $value : self::ALLOW;
    }

    /**
     * @param mixed $value
     */
    private static function str($value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * @param mixed $value
     *
     * @return list<string>
     */
    private static function strings($value): array
    {
        $out = [];
        if (is_array($value)) {
            foreach ($value as $item) {
                if (is_string($item)) {
                    $out[] = $item;
                }
            }
        }

        return $out;
    }
}
