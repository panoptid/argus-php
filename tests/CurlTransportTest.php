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
