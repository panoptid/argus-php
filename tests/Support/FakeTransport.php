<?php

declare(strict_types=1);

namespace Panoptid\Argus\Tests\Support;

use Panoptid\Argus\Transport\Response;
use Panoptid\Argus\Transport\TransportInterface;

/**
 * In-memory transport: records every request and replays queued responses.
 */
final class FakeTransport implements TransportInterface
{
    public const DECISION_ID = '019b1234-5678-7abc-8def-0123456789ab';

    /**
     * @var list<array{method: string, url: string, headers: array<string, string>, body: string|null, connectTimeoutMs: int, timeoutMs: int}>
     */
    public array $requests = [];

    /**
     * @var list<Response|\Throwable|callable>
     */
    private array $queue = [];

    private ?Response $fallback = null;

    /**
     * @param Response|\Throwable|callable ...$responses
     */
    public function queue(...$responses): self
    {
        foreach ($responses as $response) {
            $this->queue[] = $response;
        }

        return $this;
    }

    /**
     * Response returned once the queue is empty.
     */
    public function always(Response $response): self
    {
        $this->fallback = $response;

        return $this;
    }

    public function request(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $connectTimeoutMs,
        int $timeoutMs
    ): Response {
        $this->requests[] = [
            'method' => $method,
            'url' => $url,
            'headers' => $headers,
            'body' => $body,
            'connectTimeoutMs' => $connectTimeoutMs,
            'timeoutMs' => $timeoutMs,
        ];

        if ($this->queue !== []) {
            $next = array_shift($this->queue);
            if ($next instanceof \Throwable) {
                throw $next;
            }
            if ($next instanceof Response) {
                return $next;
            }

            return $next();
        }

        return $this->fallback ?? Response::transportError('FakeTransport: no response queued');
    }

    public function count(): int
    {
        return count($this->requests);
    }

    /**
     * @return array{method: string, url: string, headers: array<string, string>, body: string|null, connectTimeoutMs: int, timeoutMs: int}
     */
    public function last(): array
    {
        if ($this->requests === []) {
            throw new \LogicException('FakeTransport: no request was sent.');
        }

        return $this->requests[count($this->requests) - 1];
    }

    /**
     * Decoded JSON body of the last request.
     *
     * @return array<string, mixed>
     */
    public function lastJson(): array
    {
        $decoded = json_decode((string) $this->last()['body'], true);
        if (!is_array($decoded)) {
            throw new \LogicException('FakeTransport: the last request has no JSON body.');
        }

        return $decoded;
    }

    /**
     * A 200 response of POST /v1/evaluate, shaped like the API contract.
     *
     * @param array<string, mixed> $overrides
     */
    public static function decision(array $overrides = []): Response
    {
        $body = $overrides + [
            'decision_id' => self::DECISION_ID,
            'decision' => 'allow',
            'ruleset_version' => '2026-12-11.1',
            'reasons' => [],
            'shadow' => [
                'decision' => 'challenge',
                'matched_rules' => [
                    [
                        'rule_id' => 'otp_prefix_conversion_drop',
                        'action' => 'challenge',
                        'reason_code' => 'low_prefix_verify_rate',
                    ],
                ],
            ],
            'degraded' => false,
            'degraded_components' => [],
            'degraded_signals' => ['attestation_absent'],
            'enrichment' => ['ip_country_iso' => 'ID', 'asn' => 64496, 'net_type' => 'mobile', 'is_tor' => false],
        ];

        return new Response(200, ['Content-Type' => 'application/json; charset=utf-8'], (string) json_encode($body));
    }

    /**
     * A 202 response of POST /v1/events.
     */
    public static function accepted(bool $deduplicated = false): Response
    {
        return new Response(
            202,
            ['Content-Type' => 'application/json; charset=utf-8'],
            (string) json_encode(['accepted' => true, 'deduplicated' => $deduplicated])
        );
    }

    /**
     * An RFC 9457 problem response.
     *
     * @param list<array{field: string, code: string, message: string}> $errors
     * @param array<string, string> $headers
     */
    public static function problem(int $status, string $title, array $errors = [], array $headers = []): Response
    {
        $body = ['type' => 'https://argus.example/problems/test', 'title' => $title, 'status' => $status];
        if ($errors !== []) {
            $body['errors'] = $errors;
        }

        return new Response(
            $status,
            $headers + ['Content-Type' => 'application/problem+json'],
            (string) json_encode($body)
        );
    }
}
