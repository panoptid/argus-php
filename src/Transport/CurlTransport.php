<?php

declare(strict_types=1);

namespace Panoptid\Argus\Transport;

use Panoptid\Argus\Client;

/**
 * Default transport, built directly on ext-curl.
 *
 * Hardening applied to every request:
 *
 *  - TLS certificate and host name are always verified, TLS 1.2 is the minimum;
 *  - redirects are never followed, so the API key cannot be replayed elsewhere;
 *  - only http(s) URLs are accepted;
 *  - an empty "Expect:" header removes the 100-continue round trip;
 *  - both timeouts are passed in milliseconds and are never zero (zero means
 *    "wait forever" to cURL);
 *  - a response body larger than 1 MiB aborts the transfer.
 *
 * Connection reuse: the cURL handle is kept for the life of the PHP process, which
 * saves the TCP and TLS handshake for the second call of a request (evaluate, then
 * record an outcome) and for every call in a long-running worker. On PHP 8.5 and
 * later a persistent share handle additionally keeps DNS results, TLS sessions and
 * connections alive between PHP-FPM requests.
 */
final class CurlTransport implements TransportInterface
{
    private const MAX_RESPONSE_BYTES = 1048576;

    private bool $persistent;

    /**
     * @var non-empty-string
     */
    private string $userAgent;

    /**
     * cURL handle: a resource on PHP 7.4, a CurlHandle object on PHP 8.0 and later.
     *
     * @var mixed
     */
    private $handle = null;

    /**
     * Persistent share handle (PHP 8.5 and later), or null.
     *
     * @var mixed
     */
    private $share = null;

    private bool $shareResolved = false;

    /**
     * @param bool $persistentConnections Reuse connections as described above. Pass false
     *                                    to open a fresh connection for every request.
     * @param string|null $userAgent Overrides the default User-Agent header.
     */
    public function __construct(bool $persistentConnections = true, ?string $userAgent = null)
    {
        $this->persistent = $persistentConnections;
        // Control characters are removed so that the value can never add a header line.
        $custom = $userAgent !== null ? (string) preg_replace('/[\x00-\x1F\x7F]/', '', $userAgent) : '';
        $this->userAgent = $custom !== ''
            ? $custom
            : 'panoptid-argus-php/' . Client::VERSION . ' (PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . ')';
    }

    public function __destruct()
    {
        $this->releaseHandle();
    }

    public function request(
        string $method,
        string $url,
        #[\SensitiveParameter]
        array $headers,
        ?string $body,
        int $connectTimeoutMs,
        int $timeoutMs
    ): Response {
        try {
            return $this->send($method, $url, $headers, $body, $connectTimeoutMs, $timeoutMs);
        } catch (\Throwable $e) {
            // An error handler that turns warnings into exceptions (Yii2 does) may have
            // interrupted cURL half-way: never reuse a handle in an unknown state.
            $this->releaseHandle();

            return Response::transportError('transport exception: ' . get_class($e));
        }
    }

    /**
     * Whether this PHP build can keep connections alive between PHP-FPM requests.
     */
    public static function supportsPersistentShare(): bool
    {
        return function_exists('curl_share_init_persistent');
    }

    /**
     * @param array<string, string> $headers
     */
    private function send(
        string $method,
        string $url,
        #[\SensitiveParameter]
        array $headers,
        ?string $body,
        int $connectTimeoutMs,
        int $timeoutMs
    ): Response {
        if (preg_match('/\Ahttps?:\/\/[^\s\x00-\x1F\x7F]+\z/i', $url) !== 1) {
            return Response::transportError('invalid request URL');
        }

        $handle = $this->acquireHandle();
        if ($handle === null) {
            return Response::transportError('curl_init failed');
        }

        $timeoutMs = max(1, $timeoutMs);
        $connectTimeoutMs = max(1, min($connectTimeoutMs, $timeoutMs));

        $headerLines = [];
        foreach ($headers as $name => $value) {
            $name = (string) $name;
            $value = (string) $value;
            // Never let a header value smuggle a second header or a request.
            if (preg_match('/\A[A-Za-z0-9!#$%&\'*+.^_`|~-]+\z/', $name) !== 1
                || preg_match('/[\x00-\x1F\x7F]/', $value) === 1
            ) {
                continue;
            }
            $headerLines[] = $name . ': ' . $value;
        }
        $headerLines[] = 'Expect:';

        $responseHeaders = [];
        $responseBody = '';
        $tooLarge = false;
        $limit = self::MAX_RESPONSE_BYTES;

        $options = [
            CURLOPT_URL => $url,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_HEADER => false,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_CONNECTTIMEOUT_MS => $connectTimeoutMs,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TCP_NODELAY => true,
            CURLOPT_USERAGENT => $this->userAgent,
            CURLOPT_HEADERFUNCTION => static function ($curl, $line) use (&$responseHeaders): int {
                $line = (string) $line;
                $colon = strpos($line, ':');
                if ($colon !== false && $colon > 0) {
                    $name = strtr(
                        trim(substr($line, 0, $colon)),
                        'ABCDEFGHIJKLMNOPQRSTUVWXYZ',
                        'abcdefghijklmnopqrstuvwxyz'
                    );
                    $responseHeaders[$name] = trim(substr($line, $colon + 1));
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, $chunk) use (&$responseBody, &$tooLarge, $limit): int {
                $chunk = (string) $chunk;
                if (strlen($responseBody) + strlen($chunk) > $limit) {
                    $tooLarge = true;

                    return 0;
                }
                $responseBody .= $chunk;

                return strlen($chunk);
            },
        ];

        if ($method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $body ?? '';
        } elseif ($method === 'GET') {
            $options[CURLOPT_HTTPGET] = true;
        } else {
            return Response::transportError('unsupported HTTP method');
        }

        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        if (defined('CURL_SSLVERSION_TLSv1_2')) {
            $options[CURLOPT_SSLVERSION] = CURL_SSLVERSION_TLSv1_2;
        }
        if (!$this->persistent) {
            $options[CURLOPT_FRESH_CONNECT] = true;
            $options[CURLOPT_FORBID_REUSE] = true;
        }

        if (curl_setopt_array($handle, $options) === false) {
            $this->releaseHandle();

            return Response::transportError('curl_setopt_array failed');
        }

        $share = $this->persistentShare();
        if ($share !== null) {
            curl_setopt($handle, CURLOPT_SHARE, $share);
        }

        $ok = curl_exec($handle);
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $timings = [
            'namelookup_ms' => self::milliseconds(curl_getinfo($handle, CURLINFO_NAMELOOKUP_TIME)),
            'connect_ms' => self::milliseconds(curl_getinfo($handle, CURLINFO_CONNECT_TIME)),
            'appconnect_ms' => self::milliseconds(curl_getinfo($handle, CURLINFO_APPCONNECT_TIME)),
            'starttransfer_ms' => self::milliseconds(curl_getinfo($handle, CURLINFO_STARTTRANSFER_TIME)),
            'total_ms' => self::milliseconds(curl_getinfo($handle, CURLINFO_TOTAL_TIME)),
        ];

        if (!$this->persistent) {
            $this->releaseHandle();
        }

        if ($ok === false || $errno !== 0) {
            if ($tooLarge) {
                return Response::transportError('response body exceeds ' . $limit . ' bytes', $timings);
            }

            return Response::transportError(
                sprintf('curl error %d: %s', $errno, $error !== '' ? $error : 'request failed'),
                $timings
            );
        }

        return new Response($status, $responseHeaders, $responseBody, '', $timings);
    }

    /**
     * @return mixed A cURL handle, or null when curl_init() failed.
     */
    private function acquireHandle()
    {
        if ($this->handle !== null) {
            curl_reset($this->handle);

            return $this->handle;
        }

        $handle = curl_init();
        if ($handle === false) {
            return null;
        }
        $this->handle = $handle;

        return $handle;
    }

    private function releaseHandle(): void
    {
        $handle = $this->handle;
        $this->handle = null;
        if ($handle === null) {
            return;
        }
        // curl_close() has had no effect since PHP 8.0 and is deprecated in PHP 8.5:
        // on PHP 8 the handle is freed when its last reference goes away.
        if (PHP_VERSION_ID < 80000) {
            try {
                curl_close($handle);
            } catch (\Throwable $e) {
                // Nothing to do: the handle is being discarded anyway.
            }
        }
    }

    /**
     * @return mixed A persistent share handle, or null when unavailable or disabled.
     */
    private function persistentShare()
    {
        if ($this->shareResolved) {
            return $this->share;
        }
        $this->shareResolved = true;

        if ($this->persistent && function_exists('curl_share_init_persistent')) {
            $locks = [];
            foreach (['CURL_LOCK_DATA_DNS', 'CURL_LOCK_DATA_SSL_SESSION', 'CURL_LOCK_DATA_CONNECT'] as $constant) {
                if (defined($constant)) {
                    $locks[] = constant($constant);
                }
            }
            if ($locks !== []) {
                try {
                    $share = curl_share_init_persistent($locks);
                    $this->share = is_object($share) ? $share : null;
                } catch (\Throwable $e) {
                    $this->share = null;
                }
            }
        }

        return $this->share;
    }

    /**
     * @param mixed $seconds
     */
    private static function milliseconds($seconds): float
    {
        return is_numeric($seconds) ? round(((float) $seconds) * 1000.0, 3) : 0.0;
    }
}
