<?php

declare(strict_types=1);

namespace Panoptid\Argus\Dto;

/**
 * Result of reporting an outcome with POST /v1/events.
 *
 * Reporting is best effort and never throws. isSuccess() is the only thing most
 * callers need; the rest explains what happened.
 */
final class EventOutcomeResult
{
    public const REASON_DISABLED = 'disabled';
    public const REASON_MISSING_DECISION_ID = 'missing_decision_id';
    public const REASON_INVALID_DECISION_ID = 'invalid_decision_id';
    public const REASON_INVALID_EVENT_TYPE = 'invalid_event_type';
    public const REASON_BREAKER_OPEN = 'breaker_open';
    public const REASON_TRANSPORT_ERROR = 'transport_error';
    public const REASON_RATE_LIMITED = 'rate_limited';
    public const REASON_INVALID_RESPONSE = 'invalid_response';
    public const REASON_INTERNAL_ERROR = 'internal_error';

    /**
     * @deprecated Use self::REASON_INTERNAL_ERROR ('internal_error').
     */
    public const REASON_EXCEPTION = self::REASON_INTERNAL_ERROR;

    private bool $accepted;

    private bool $deduplicated;

    private int $statusCode;

    private bool $deferred;

    private ?string $reason;

    private function __construct(bool $accepted, bool $deduplicated, int $statusCode, bool $deferred, ?string $reason)
    {
        $this->accepted = $accepted;
        $this->deduplicated = $deduplicated;
        $this->statusCode = $statusCode;
        $this->deferred = $deferred;
        $this->reason = $reason;
    }

    /**
     * Argus answered 202.
     */
    public static function accepted(bool $deduplicated = false): self
    {
        return new self(true, $deduplicated, 202, false, null);
    }

    /**
     * Builds a result from a valid structured 202 response of POST /v1/events.
     */
    public static function fromResponse(bool $accepted, bool $deduplicated = false): self
    {
        return new self($accepted, $deduplicated, 202, false, null);
    }

    /**
     * The outcome was queued and will be sent after the response (deferEvents).
     */
    public static function deferred(): self
    {
        return new self(false, false, 0, true, null);
    }

    /**
     * Nothing was sent, on purpose: the client is disabled, there is no decision to
     * report on, or the circuit breaker is open.
     */
    public static function skipped(string $reason): self
    {
        return new self(false, false, 0, false, $reason);
    }

    /**
     * The request was sent, or attempted, and did not succeed.
     */
    public static function failed(int $statusCode, string $reason): self
    {
        return new self(false, false, $statusCode, false, $reason);
    }

    /**
     * True when Argus accepted the outcome (HTTP 202).
     */
    public function isAccepted(): bool
    {
        return $this->accepted;
    }

    /**
     * True when Argus had already received this outcome for this decision.
     */
    public function isDeduplicated(): bool
    {
        return $this->deduplicated;
    }

    /**
     * True when the outcome is queued and has not been sent yet.
     */
    public function isDeferred(): bool
    {
        return $this->deferred;
    }

    /**
     * True when the outcome was accepted or is queued for delivery.
     */
    public function isSuccess(): bool
    {
        return $this->accepted || $this->deferred;
    }

    /**
     * HTTP status received, 0 when no response was received or nothing was sent.
     */
    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * Why the outcome was not accepted: a REASON_* constant or "http_<status>". Null on success.
     */
    public function getReason(): ?string
    {
        return $this->reason;
    }

    /**
     * @return array{accepted: bool, deduplicated: bool, deferred: bool, status_code: int, reason: string|null}
     */
    public function toArray(): array
    {
        return [
            'accepted' => $this->accepted,
            'deduplicated' => $this->deduplicated,
            'deferred' => $this->deferred,
            'status_code' => $this->statusCode,
            'reason' => $this->reason,
        ];
    }
}
