<?php

declare(strict_types=1);

namespace Panoptid\Argus\Transport;

/**
 * Outcome of one HTTP request.
 *
 * A status code of 0 means no HTTP response was received (DNS, TCP, TLS or timeout
 * failure); getError() then describes what happened.
 */
final class Response
{
    /**
     * Nesting limit of a decoded body. Argus answers are a few levels deep; a deeper
     * document is refused instead of costing stack and memory.
     */
    public const MAX_JSON_DEPTH = 16;

    private int $statusCode;

    /**
     * @var array<string, string> lower-case header name => value
     */
    private array $headers = [];

    private string $body;

    private string $error;

    /**
     * @var array<string, float>
     */
    private array $timings;

    private bool $decoded = false;

    /**
     * @var array<mixed>|null
     */
    private ?array $decodedBody = null;

    /**
     * @param array<string, string> $headers
     * @param array<string, float> $timings Milliseconds, keyed by phase (see getTimings()).
     */
    public function __construct(
        int $statusCode,
        array $headers = [],
        string $body = '',
        string $error = '',
        array $timings = []
    ) {
        $this->statusCode = $statusCode;
        foreach ($headers as $name => $value) {
            $this->headers[self::lower((string) $name)] = (string) $value;
        }
        $this->body = $body;
        $this->error = $error;
        $this->timings = $timings;
    }

    /**
     * @param array<string, float> $timings
     */
    public static function transportError(string $error, array $timings = []): self
    {
        return new self(0, [], '', $error !== '' ? $error : 'transport error', $timings);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function isTransportError(): bool
    {
        return $this->statusCode === 0;
    }

    /**
     * @return array<string, string> lower-case header name => value
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /**
     * Case-insensitive header lookup, for example getHeader('Retry-After').
     */
    public function getHeader(string $name): ?string
    {
        return $this->headers[self::lower($name)] ?? null;
    }

    public function getRawBody(): string
    {
        return $this->body;
    }

    /**
     * The body decoded as a JSON object or array, or null when it is anything else,
     * including a document nested deeper than MAX_JSON_DEPTH levels.
     *
     * @return array<mixed>|null
     */
    public function getDecodedBody(): ?array
    {
        if (!$this->decoded) {
            $this->decoded = true;
            if ($this->body !== '') {
                $value = json_decode($this->body, true, self::MAX_JSON_DEPTH);
                $this->decodedBody = is_array($value) ? $value : null;
            }
        }

        return $this->decodedBody;
    }

    /**
     * Transport error description, empty when an HTTP response was received.
     */
    public function getError(): string
    {
        return $this->error;
    }

    /**
     * Timings in milliseconds when the transport provides them: "namelookup_ms",
     * "connect_ms" (TCP established), "appconnect_ms" (TLS established),
     * "starttransfer_ms" (first response byte) and "total_ms".
     *
     * @return array<string, float>
     */
    public function getTimings(): array
    {
        return $this->timings;
    }

    private static function lower(string $value): string
    {
        return strtr($value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    }
}
