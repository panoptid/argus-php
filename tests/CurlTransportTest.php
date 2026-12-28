<?php

declare(strict_types=1);

namespace Panoptid\Argus\Tests;

use Panoptid\Argus\Client;
use Panoptid\Argus\Config;
use Panoptid\Argus\CircuitBreaker\InMemoryStateStore;
use Panoptid\Argus\Tests\Support\LoopbackServer;
use Panoptid\Argus\Tests\Support\RecordingLogger;
use Panoptid\Argus\Tests\Support\TestCase;
use Panoptid\Argus\Transport\CurlTransport;
use Panoptid\Argus\Transport\Response;
use Panoptid\Argus\Transport\TransportInterface;

/**
 * Exercises the real cURL transport against a server on the loopback interface.
 *
 * Any warning or deprecation raised by ext-curl fails these tests, which is what
 * keeps the transport clean on the newest PHP versions.
 */
final class CurlTransportTest extends TestCase
{
    private static ?LoopbackServer $server = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$server = LoopbackServer::start();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            self::$server->stop();
            self::$server = null;
        }
        parent::tearDownAfterClass();
    }

    private function url(string $path): string
    {
        if (self::$server === null) {
            self::markTestSkipped('The loopback test server could not be started.');
        }

        return self::$server->getBaseUrl() . $path;
    }

    public function testPostRoundTrip(): void
    {
        $transport = new CurlTransport();
        $body = '{"event_id":"otp-0001","ip":"203.0.113.7"}';

        $response = $transport->request(
            'POST',
            $this->url('/echo'),
            ['Authorization' => 'Bearer test-api-key', 'Content-Type' => 'application/json', 'Idempotency-Key' => 'otp-0001'],
            $body,
            2000,
            3000
        );

        self::assertInstanceOf(TransportInterface::class, $transport);
        self::assertSame(200, $response->getStatusCode(), $response->getError());
        self::assertFalse($response->isTransportError());
        self::assertSame('', $response->getError());
        self::assertStringContainsString('application/json', (string) $response->getHeader('Content-Type'));

        $echo = $response->getDecodedBody() ?? [];
        self::assertSame('POST', $echo['method']);
        self::assertSame($body, $echo['body']);
        self::assertSame('Bearer test-api-key', $echo['headers']['authorization']);
        self::assertSame('application/json', $echo['headers']['content-type']);
        self::assertSame('otp-0001', $echo['headers']['idempotency-key']);
        self::assertSame((string) strlen($body), $echo['headers']['content-length']);
        self::assertArrayNotHasKey('expect', $echo['headers'], 'no 100-continue round trip');
        self::assertSame(
            'panoptid-argus-php/' . Client::VERSION . ' (PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . ')',
            $echo['headers']['user-agent']
        );

        $timings = $response->getTimings();
        self::assertSame(['namelookup_ms', 'connect_ms', 'appconnect_ms', 'starttransfer_ms', 'total_ms'], array_keys($timings));
        self::assertGreaterThan(0.0, $timings['total_ms']);
        self::assertGreaterThan(0.0, $timings['connect_ms']);
    }

    public function testGetKeepsAnIpv6PathVerbatim(): void
    {
        $response = (new CurlTransport())->request(
            'GET',
            $this->url('/v1/netintel/2001:db8::1'),
            ['Authorization' => 'Bearer test-api-key', 'Accept' => 'application/json'],
            null,
            2000,
            3000
        );

        self::assertSame(200, $response->getStatusCode(), $response->getError());
        self::assertSame(['ip' => '2001:db8::1', 'degraded_signals' => []], $response->getDecodedBody());
        self::assertNotNull($response->getHeader('date'), 'header names are case-insensitive');
    }

    public function testEmptyPostBody(): void
    {
        $response = (new CurlTransport())->request('POST', $this->url('/echo'), [], null, 2000, 3000);

        $echo = $response->getDecodedBody() ?? [];
        self::assertSame('POST', $echo['method']);
        self::assertSame('', $echo['body']);
    }

    public function testHandleIsReusedAcrossRequestsWithoutLeakingState(): void
    {
        $transport = new CurlTransport();

        $first = $transport->request('POST', $this->url('/echo'), ['X-First' => '1'], 'first', 2000, 3000);
        $second = $transport->request('GET', $this->url('/echo'), ['X-Second' => '2'], null, 2000, 3000);
        $third = $transport->request('GET', $this->url('/status/503'), [], null, 2000, 3000);

        self::assertSame('first', ($first->getDecodedBody() ?? [])['body']);
        $echo = $second->getDecodedBody() ?? [];
        self::assertSame('GET', $echo['method']);
        self::assertSame('', $echo['body']);
        self::assertArrayNotHasKey('x-first', $echo['headers'], 'headers of the previous request are gone');
        self::assertSame('2', $echo['headers']['x-second']);
        self::assertSame(503, $third->getStatusCode());
    }

    public function testNonPersistentTransport(): void
    {
        $transport = new CurlTransport(false, "custom-agent/1.0\r\nX-Injected: 1");

        $first = $transport->request('GET', $this->url('/echo'), [], null, 2000, 3000);
        $second = $transport->request('GET', $this->url('/echo'), [], null, 2000, 3000);

        self::assertSame(200, $first->getStatusCode(), $first->getError());
        self::assertSame(200, $second->getStatusCode(), $second->getError());
        $headers = ($second->getDecodedBody() ?? [])['headers'];
        self::assertSame('custom-agent/1.0X-Injected: 1', $headers['user-agent']);
        self::assertArrayNotHasKey('x-injected', $headers);
    }

    public function testErrorStatusAndHeadersArePassedThrough(): void
    {
        $response = (new CurlTransport())->request('GET', $this->url('/status/429'), [], null, 2000, 3000);

        self::assertSame(429, $response->getStatusCode());
        self::assertFalse($response->isTransportError());
        self::assertSame('7', $response->getHeader('Retry-After'));
        self::assertSame('7', $response->getHeaders()['retry-after']);
        self::assertSame('Status 429', ($response->getDecodedBody() ?? [])['title']);
    }

    public function testTimeoutIsEnforcedInMilliseconds(): void
    {
        $started = microtime(true);

        $response = (new CurlTransport())->request('GET', $this->url('/slow'), [], null, 100, 200);

        $elapsedMs = (microtime(true) - $started) * 1000;
        self::assertTrue($response->isTransportError());
        self::assertSame(0, $response->getStatusCode());
        self::assertStringContainsString('curl error 28', $response->getError());
        self::assertLessThan(1200, $elapsedMs, 'the call must return long before the server answers');
        self::assertNull($response->getDecodedBody());
    }

    public function testZeroTimeoutNeverMeansWaitForever(): void
    {
        $started = microtime(true);

        $response = (new CurlTransport())->request('GET', $this->url('/slow'), [], null, 0, 0);

        self::assertTrue($response->isTransportError(), 'a zero timeout must not be handed to cURL as "no timeout"');
        self::assertLessThan(1200, (microtime(true) - $started) * 1000);
    }

    public function testRedirectsAreNeverFollowed(): void
    {
        $response = (new CurlTransport())->request(
            'POST',
            $this->url('/redirect'),
            ['Authorization' => 'Bearer test-api-key'],
            '{}',
            2000,
            3000
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/echo', $response->getHeader('Location'));
        self::assertNull($response->getDecodedBody(), 'the API key was not replayed to the redirect target');
    }

    public function testOversizedResponseIsAborted(): void
    {
        $response = (new CurlTransport())->request('GET', $this->url('/large'), [], null, 2000, 5000);

        self::assertTrue($response->isTransportError());
        self::assertSame('response body exceeds 1048576 bytes', $response->getError());
    }

    public function testOversizedResponseHeadersAreAborted(): void
    {
        $response = (new CurlTransport(false))->request('GET', $this->url('/large-headers'), [], null, 2000, 5000);

        self::assertTrue($response->isTransportError());
        self::assertSame('response headers exceed 65536 bytes', $response->getError());
    }

    public function testExcessiveResponseHeaderCountIsAborted(): void
    {
        $response = (new CurlTransport(false))->request('GET', $this->url('/many-headers'), [], null, 2000, 5000);

        self::assertTrue($response->isTransportError());
        self::assertSame('response header count exceeds 256', $response->getError());
    }

    public function testHeaderParserResetsOn1xxStatusLineAndTracksCumulativeLimits(): void
    {
        $headers = [];
        $bytes = 0;
        $lines = 0;
        $error = '';

        $sequence = [
            "HTTP/1.1 100 Continue\r\n",
            "X-Interim: leaked\r\n",
            "Retry-After: 999\r\n",
            "\r\n",
            "HTTP/1.1 200 OK\r\n",
            "Content-Type: application/json\r\n",
            "Retry-After: 12\r\n",
            " HTTP/1.1 folded-continuation\r\n",
            "X-Final: ok\r\n",
            "\r\n",
        ];
        foreach ($sequence as $line) {
            self::assertSame(
                strlen($line),
                CurlTransport::consumeHeaderLine($line, $headers, $bytes, $lines, $error)
            );
        }
        self::assertSame('', $error);
        self::assertSame(['content-type' => 'application/json', 'retry-after' => '12', 'x-final' => 'ok'], $headers);
        self::assertSame(count($sequence), $lines);
        self::assertSame(strlen(implode('', $sequence)), $bytes);

        // Cumulative line cap must NOT reset across repeated 1xx status lines.
        $headers = [];
        $bytes = 0;
        $lines = 0;
        $error = '';
        $aborted = false;
        for ($i = 0; $i < 200; $i++) {
            $r1 = CurlTransport::consumeHeaderLine("HTTP/1.1 100 Continue\r\n", $headers, $bytes, $lines, $error);
            $r2 = $r1 === 0 ? 0 : CurlTransport::consumeHeaderLine("\r\n", $headers, $bytes, $lines, $error);
            if ($r1 === 0 || $r2 === 0) {
                $aborted = true;
                break;
            }
        }
        self::assertTrue($aborted);
        self::assertSame('response header count exceeds 256', $error);

        // Cumulative byte cap must NOT reset across repeated 1xx status lines.
        $headers = [];
        $bytes = 0;
        $lines = 0;
        $error = '';
        $aborted = false;
        $bigLine = 'X-Interim: ' . str_repeat('a', 8192) . "\r\n";
        for ($i = 0; $i < 20; $i++) {
            $r1 = CurlTransport::consumeHeaderLine("HTTP/1.1 100 Continue\r\n", $headers, $bytes, $lines, $error);
            $r2 = $r1 === 0 ? 0 : CurlTransport::consumeHeaderLine($bigLine, $headers, $bytes, $lines, $error);
            if ($r1 === 0 || $r2 === 0) {
                $aborted = true;
                break;
            }
        }
        self::assertTrue($aborted);
        self::assertSame('response headers exceed 65536 bytes', $error);
    }

    public function testInterim100ContinueHeadersDoNotLeakIntoFinalResponse(): void
    {
        $raw = "HTTP/1.1 100 Continue\r\n"
            . "X-Interim: leaked\r\n"
            . "Retry-After: 999\r\n"
            . "\r\n"
            . "HTTP/1.1 200 OK\r\n"
            . "Content-Type: application/json\r\n"
            . "Content-Length: 11\r\n"
            . "Connection: close\r\n"
            . "\r\n"
            . '{"ok":true}';

        $response = self::requestAgainstRawTcpServer($raw);
        if ($response === null) {
            self::markTestSkipped('Raw TCP loopback server could not be started.');
        }

        self::assertSame(200, $response->getStatusCode(), $response->getError());
        self::assertNull($response->getHeader('X-Interim'));
        self::assertNull($response->getHeader('Retry-After'));
        self::assertSame('application/json', $response->getHeader('Content-Type'));
        self::assertSame(['ok' => true], $response->getDecodedBody());
    }

    public function testRepeated1xxHeaderFloodAbortsTransfer(): void
    {
        $block = "HTTP/1.1 100 Continue\r\n";
        for ($i = 0; $i < 30; $i++) {
            $block .= 'X-Pad-' . $i . ": a\r\n";
        }
        $block .= "\r\n";

        // 10 interim responses x 32 lines = 320 lines (> 256) while staying ~4 KiB (< 64 KiB).
        $raw = str_repeat($block, 10)
            . "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\n{}";

        $response = self::requestAgainstRawTcpServer($raw);
        if ($response === null) {
            self::markTestSkipped('Raw TCP loopback server could not be started.');
        }

        self::assertTrue($response->isTransportError());
        self::assertSame('response header count exceeds 256', $response->getError());
    }

    private static function requestAgainstRawTcpServer(string $rawResponse): ?Response
    {
        if (!function_exists('proc_open') || !function_exists('stream_socket_server')) {
            return null;
        }

        $script = <<<'PHP'
$srv = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($srv === false) {
    exit(1);
}
$name = (string) stream_socket_get_name($srv, false);
$colon = strrpos($name, ':');
fwrite(STDOUT, substr($name, (int) $colon + 1) . "\n");
fflush(STDOUT);
$payload = (string) stream_get_contents(STDIN);
$conn = @stream_socket_accept($srv, 5);
if (is_resource($conn)) {
    stream_set_timeout($conn, 2);
    @fread($conn, 4096);
    $offset = 0;
    $total = strlen($payload);
    while ($offset < $total) {
        $written = @fwrite($conn, substr($payload, $offset));
        if ($written === false || $written === 0) {
            break;
        }
        $offset += $written;
    }
    @fflush($conn);
    @fclose($conn);
}
@fclose($srv);
PHP;

        $process = @proc_open(
            [PHP_BINARY, '-r', $script],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            return null;
        }

        try {
            $portLine = fgets($pipes[1]);
            $port = is_string($portLine) ? (int) trim($portLine) : 0;
            if ($port <= 0) {
                return null;
            }
            fwrite($pipes[0], $rawResponse);
            fclose($pipes[0]);
            unset($pipes[0]);

            return (new CurlTransport(false))->request('GET', 'http://127.0.0.1:' . $port . '/test', [], null, 2000, 5000);
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            @proc_terminate($process);
            @proc_close($process);
        }
    }

    public function testConnectionRefusedIsATransportError(): void
    {
        $port = LoopbackServer::freePort();
        if ($port === 0) {
            self::markTestSkipped('No loopback port available.');
        }

        $response = (new CurlTransport())->request('GET', 'http://127.0.0.1:' . $port . '/echo', [], null, 500, 1000);

        self::assertTrue($response->isTransportError());
        self::assertStringContainsString('curl error 7', $response->getError());
    }

    public function testHeaderInjectionIsDropped(): void
    {
        $response = (new CurlTransport())->request(
            'GET',
            $this->url('/echo'),
            [
                'X-Safe' => 'ok',
                'X-Injected' => "a\r\nX-Smuggled: 1",
                "X-Bad\r\nName" => 'x',
                'X Space' => 'x',
            ],
            null,
            2000,
            3000
        );

        $headers = ($response->getDecodedBody() ?? [])['headers'];
        self::assertSame('ok', $headers['x-safe']);
        self::assertArrayNotHasKey('x-injected', $headers);
        self::assertArrayNotHasKey('x-smuggled', $headers);
        self::assertArrayNotHasKey('x-bad', $headers);
    }

    /**
     * @dataProvider refusedRequests
     */
    public function testRefusesAnythingButHttpGetAndPost(string $method, string $url, string $expectedError): void
    {
        $response = (new CurlTransport())->request($method, $url, [], null, 500, 1000);

        self::assertTrue($response->isTransportError());
        self::assertSame($expectedError, $response->getError());
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function refusedRequests(): array
    {
        return [
            'file scheme' => ['GET', 'file:///etc/hostname', 'invalid request URL'],
            'gopher scheme' => ['GET', 'gopher://127.0.0.1:70/', 'invalid request URL'],
            'no scheme' => ['GET', '127.0.0.1/echo', 'invalid request URL'],
            'line break in URL' => ['GET', "http://127.0.0.1/echo\r\nX: 1", 'invalid request URL'],
            'DELETE' => ['DELETE', 'http://127.0.0.1:9/echo', 'unsupported HTTP method'],
        ];
    }

    public function testPersistentShareDetection(): void
    {
        self::assertSame(function_exists('curl_share_init_persistent'), CurlTransport::supportsPersistentShare());
    }

    public function testClientEndToEndOverTheRealTransport(): void
    {
        $logger = new RecordingLogger();
        $client = new Client(
            new Config('test-api-key', 'argus-php-golden-test-secret', [
                'baseUrl' => $this->url(''),
                'connectTimeoutMs' => 2000,
                'timeoutMs' => 3000,
                'netIntelTimeoutMs' => 3000,
            ]),
            null,
            new InMemoryStateStore(),
            $logger
        );

        $result = $client->netIntel('2001:db8::1');
        self::assertNotNull($result, $logger->all());
        self::assertSame('2001:db8::1', $result->getIp());

        // The fixture has no /v1/evaluate route: two consecutive 404s must fail open, loudly,
        // and open the evaluate route's breaker (without tripping netintel).
        $first = $client->evaluateOtpSend(['phone' => '+6281200000123', 'ip' => '203.0.113.7']);
        self::assertTrue($first->isAllow());
        self::assertSame('http_404', $first->getFailOpenReason());
        self::assertFalse($client->getCircuitBreaker()->isOpen());

        $second = $client->evaluateOtpSend(['phone' => '+6281200000123', 'ip' => '203.0.113.7']);
        self::assertTrue($second->isAllow());
        self::assertSame('http_404', $second->getFailOpenReason());
        self::assertTrue($client->getCircuitBreaker()->isOpen());
        self::assertCount(2, $logger->messages('error'));
        self::assertNotNull($client->netIntel('2001:db8::1'), 'netintel route stays isolated from evaluate breaker');
    }

    public function testLoopbackEndpointNeverGoesThroughAProxyFromTheEnvironment(): void
    {
        $names = ['http_proxy', 'HTTP_PROXY', 'all_proxy', 'ALL_PROXY', 'no_proxy', 'NO_PROXY'];
        $saved = [];
        foreach ($names as $name) {
            $saved[$name] = getenv($name);
        }
        $url = $this->url('/echo');

        try {
            foreach (['no_proxy', 'NO_PROXY'] as $name) {
                putenv($name);
            }
            // Nothing listens on the discard port: a request sent to this proxy fails.
            putenv('http_proxy=http://127.0.0.1:9');
            putenv('all_proxy=http://127.0.0.1:9');

            $response = (new CurlTransport(false))->request('GET', $url, [], null, 2000, 3000);
        } finally {
            foreach ($saved as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }

        self::assertSame(200, $response->getStatusCode(), $response->getError());
    }

    public function testAForkedProcessNeverReusesTheHandleOfItsParent(): void
    {
        $transport = new CurlTransport();
        $first = $transport->request('GET', $this->url('/echo'), [], null, 2000, 3000);
        self::assertSame(200, $first->getStatusCode(), $first->getError());

        $handle = \Closure::bind(static function (CurlTransport $transport) {
            return $transport->handle;
        }, null, CurlTransport::class);
        $setPid = \Closure::bind(static function (CurlTransport $transport, int $pid): void {
            $transport->pid = $pid;
        }, null, CurlTransport::class);

        $parentHandle = $handle($transport);
        self::assertNotNull($parentHandle);
        $inherited = CurlTransport::getInheritedHandleCount();

        // What pcntl_fork() looks like from inside the object: getmypid() changed.
        $setPid($transport, (int) getmypid() + 1);
        $second = $transport->request('GET', $this->url('/echo'), [], null, 2000, 3000);

        self::assertSame(200, $second->getStatusCode(), $second->getError());
        self::assertSame($inherited + 1, CurlTransport::getInheritedHandleCount(), 'the parent handle is set aside, never freed');
        self::assertNotSame($parentHandle, $handle($transport), 'the child opens its own connection');

        $third = $transport->request('GET', $this->url('/echo'), [], null, 2000, 3000);
        self::assertSame(200, $third->getStatusCode(), $third->getError());
        self::assertSame($inherited + 1, CurlTransport::getInheritedHandleCount(), 'the child keeps reusing its own handle');
    }

    public function testJsonNestingIsBounded(): void
    {
        $nested = static function (int $depth): string {
            return str_repeat('[', $depth) . str_repeat(']', $depth);
        };

        self::assertIsArray((new Response(200, [], $nested(Response::MAX_JSON_DEPTH - 1)))->getDecodedBody());
        self::assertNull((new Response(200, [], $nested(Response::MAX_JSON_DEPTH)))->getDecodedBody());
        self::assertNull((new Response(200, [], $nested(10000)))->getDecodedBody());
        self::assertSame(
            ['decision' => 'allow', 'reasons' => [['code' => 'x', 'details' => ['a' => [1]]]]],
            (new Response(200, [], '{"decision":"allow","reasons":[{"code":"x","details":{"a":[1]}}]}'))->getDecodedBody()
        );
    }

    public function testResponseValueObject(): void
    {
        $response = new Response(200, ['X-Request-Id' => 'abc', 'RETRY-AFTER' => '3'], '[1,2]', '', ['total_ms' => 1.5]);

        self::assertSame('abc', $response->getHeader('x-request-id'));
        self::assertSame('3', $response->getHeader('Retry-After'));
        self::assertNull($response->getHeader('missing'));
        self::assertSame([1, 2], $response->getDecodedBody());
        self::assertSame('[1,2]', $response->getRawBody());
        self::assertSame(['total_ms' => 1.5], $response->getTimings());

        self::assertNull((new Response(200, [], '"text"'))->getDecodedBody());
        self::assertNull((new Response(200, [], '{broken'))->getDecodedBody());
        self::assertNull((new Response(204))->getDecodedBody());

        $error = Response::transportError('');
        self::assertTrue($error->isTransportError());
        self::assertSame('transport error', $error->getError());
    }
}
