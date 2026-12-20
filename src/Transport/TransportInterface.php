<?php

declare(strict_types=1);

namespace Panoptid\Argus\Transport;

/**
 * Sends one HTTP request and reports the outcome as a Response.
 *
 * Implement this interface to route Argus traffic through your own HTTP stack, or to
 * fake Argus in tests. An implementation must not follow redirects and must honour
 * both timeouts. It should report failures through Response::transportError() rather
 * than throw, although the client survives a throwing transport too.
 */
interface TransportInterface
{
    /**
     * @param string $method "GET" or "POST".
     * @param string $url Absolute URL.
     * @param array<string, string> $headers Header name => value.
     * @param string|null $body Request body for POST, null otherwise.
     * @param int $connectTimeoutMs Time allowed for DNS, TCP and TLS, in milliseconds (positive).
     * @param int $timeoutMs Time allowed for the whole request, in milliseconds (positive).
     */
    public function request(
        string $method,
        string $url,
        #[\SensitiveParameter]
        array $headers,
        ?string $body,
        int $connectTimeoutMs,
        int $timeoutMs
    ): Response;
}
