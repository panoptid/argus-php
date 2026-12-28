<?php

declare(strict_types=1);

namespace Panoptid\Argus\Tests;

use Panoptid\Argus\CircuitBreaker\CircuitBreaker;
use Panoptid\Argus\Client;
use Panoptid\Argus\Config;
use Panoptid\Argus\Dto\NetIntel;
use Panoptid\Argus\Tests\Support\ClientTestCase;
use Panoptid\Argus\Tests\Support\FakeTransport;
use Panoptid\Argus\Transport\Response;

final class ClientNetIntelTest extends ClientTestCase
{
    /**
     * @param array<string, mixed> $body
     */
    private static function json(array $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    /**
     * @return array<string, mixed>
     */
    private static function netIntelBody(string $ip = '8.8.8.8'): array
    {
        return [
            'ip' => $ip,
            'geo' => ['country_iso' => 'US', 'city' => 'Mountain View', 'latitude' => 37.4056, 'longitude' => -122.0775],
            'network' => ['asn' => 15169, 'organization' => 'GOOGLE', 'registered_country' => 'US'],
            'net_type' => ['kind' => 'hosting', 'is_tor' => false, 'is_cloud' => true, 'cloud_provider' => 'gcp', 'peering_type' => 'content'],
            'degraded_signals' => [],
        ];
    }

    public function testNetIntelRequestAndResult(): void
    {
        $this->transport->queue(self::json(self::netIntelBody()));

        $result = $this->client()->netIntel(' 8.8.8.8 ');

        $request = $this->transport->last();
        self::assertSame('GET', $request['method']);
        self::assertSame('https://api.panoptid.online/v1/netintel/8.8.8.8', $request['url']);
        self::assertSame(['Authorization' => 'Bearer ' . self::KEY, 'Accept' => 'application/json'], $request['headers']);
        self::assertNull($request['body']);
        self::assertSame(300, $request['connectTimeoutMs']);
        self::assertSame(1000, $request['timeoutMs']);

        self::assertInstanceOf(NetIntel::class, $result);
        self::assertSame('8.8.8.8', $result->getIp());
        self::assertSame('US', $result->getCountryIso());
        self::assertSame('Mountain View', $result->getCity());
        self::assertSame(37.4056, $result->getLatitude());
        self::assertSame(-122.0775, $result->getLongitude());
        self::assertSame(15169, $result->getAsn());
        self::assertSame('GOOGLE', $result->getOrganization());
        self::assertSame('US', $result->getRegisteredCountry());
        self::assertSame('hosting', $result->getNetTypeKind());
        self::assertFalse($result->isTor());
        self::assertTrue($result->isCloud());
        self::assertSame('gcp', $result->getCloudProvider());
        self::assertSame('content', $result->getPeeringType());
        self::assertSame([], $result->getDegradedSignals());
        self::assertFalse($result->isPrivateIp());
        self::assertSame(self::netIntelBody(), $result->toArray());
    }

    /**
     * @dataProvider ipv6Addresses
     */
    public function testIpv6GoesIntoThePathVerbatim(string $ip): void
    {
        $this->transport->queue(self::json(self::netIntelBody($ip)), self::json(['ip' => $ip]));
        $client = $this->client();

        $client->netIntel($ip);
        self::assertSame('https://api.panoptid.online/v1/netintel/' . $ip, $this->transport->last()['url']);
        self::assertStringNotContainsString('%', $this->transport->last()['url'], 'the address must not be percent-encoded');

        $client->lookup($ip);
        self::assertSame('https://api.panoptid.online/lookup/' . $ip, $this->transport->last()['url']);
        self::assertStringNotContainsString('%', $this->transport->last()['url']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function ipv6Addresses(): array
    {
        return [
            'documentation prefix' => ['2001:db8::1'],
            'full form' => ['2001:0db8:0000:0000:0000:0000:0000:0001'],
            'loopback' => ['::1'],
            'IPv4-mapped' => ['::ffff:203.0.113.7'],
        ];
    }

    /**
     * @dataProvider notAnAddress
     */
    public function testAnythingThatIsNotAnAddressNeverReachesTheUrl(string $ip): void
    {
        $client = $this->client();

        self::assertNull($client->netIntel($ip));
        self::assertNull($client->lookup($ip));
        self::assertSame(0, $this->transport->count());
        self::assertSame([], $this->logger->messages('error'));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notAnAddress(): array
    {
        return [
            'empty' => [''],
            'host name' => ['example.com'],
            'path traversal' => ['8.8.8.8/../../v1/evaluate'],
            'query string' => ['8.8.8.8?debug=1'],
            'fragment' => ['8.8.8.8#x'],
            'line break' => ["8.8.8.8\r\nHost: evil.example.com"],
            'port' => ['8.8.8.8:80'],
            'bracketed IPv6' => ['[2001:db8::1]'],
            'zone identifier' => ['fe80::1%eth0'],
            'percent-encoded' => ['2001%3Adb8%3A%3A1'],
        ];
    }

    public function testPrivateAddressIsAnAnswerNotAnError(): void
    {
        $this->transport->queue(self::json(['ip' => '10.0.0.5', 'degraded_signals' => ['private_ip']]));

        $result = $this->client()->netIntel('10.0.0.5');

        self::assertNotNull($result);
        self::assertTrue($result->isPrivateIp());
        self::assertNull($result->getCountryIso());
        self::assertNull($result->getAsn());
        self::assertNull($result->getNetTypeKind());
        self::assertSame(['private_ip'], $result->getDegradedSignals());
    }

    public function testMalformedSectionsAreIgnored(): void
    {
        $this->transport->queue(self::json([
            'ip' => '8.8.8.8',
            'geo' => 'broken',
            'network' => ['asn' => '15169', 'organization' => 7],
            'net_type' => ['kind' => null, 'is_tor' => 'yes'],
            'degraded_signals' => ['geo_unavailable', 5],
        ]));

        $result = $this->client()->netIntel('8.8.8.8');

        self::assertNotNull($result);
        self::assertNull($result->getCountryIso());
        self::assertNull($result->getAsn());
        self::assertNull($result->getOrganization());
        self::assertNull($result->getNetTypeKind());
        self::assertFalse($result->isTor());
        self::assertSame(['geo_unavailable'], $result->getDegradedSignals());
    }

    /**
     * @dataProvider netIntelFailures
     *
     * @param Response|\Throwable $response
     */
    public function testNetIntelFailuresReturnNull($response, bool $breakerOpens, ?string $expectedLevel): void
    {
        $this->transport->queue($response);
        $client = $this->client(['breakerFailureThreshold' => 1, 'breakerMisconfigurationThreshold' => 1]);

        self::assertNull($client->netIntel('8.8.8.8'));
        self::assertSame($breakerOpens, $client->getCircuitBreaker(CircuitBreaker::ROUTE_NETINTEL)->isOpen());
        self::assertFalse($client->getCircuitBreaker(CircuitBreaker::ROUTE_EVALUATE)->isOpen(), 'netintel failures never open evaluate breaker');
        if ($expectedLevel !== null) {
            self::assertStringContainsString(
                'Argus /v1/netintel failed:',
                implode("\n", $this->logger->messages($expectedLevel))
            );
        }
        $this->assertLogsAreClean();
    }

    /**
     * @return array<string, array{0: Response|\Throwable, 1: bool, 2: string|null}>
     */
    public static function netIntelFailures(): array
    {
        return [
            'timeout' => [Response::transportError('curl error 28'), true, 'warning'],
            'exception' => [new \RuntimeException('down'), true, 'warning'],
            'HTTP 503' => [FakeTransport::problem(503, 'Service Unavailable'), true, 'warning'],
            'rejected key' => [FakeTransport::problem(401, 'Unauthorized'), true, 'error'],
            'rate limited' => [FakeTransport::problem(429, 'Too Many Requests'), true, 'warning'],
            'validation error' => [FakeTransport::problem(422, 'Validation failed'), false, 'error'],
            '200 without an address' => [new Response(200, [], '{"geo":{}}'), true, 'warning'],
        ];
    }

    /**
     * @dataProvider isolatedNetIntelFailureResponses
     *
     * @param list<Response> $responses
     */
    public function testNetIntelFailuresNeverOpenOrResetEvaluateBreaker(array $responses): void
    {
        $client = $this->client(['breakerFailureThreshold' => 2]);

        // Seed one failure on evaluate, then trip netintel, then fail evaluate once more:
        // netintel must neither open nor reset evaluate's failure streak.
        $this->transport->queue(FakeTransport::problem(503, 'Service Unavailable'));
        $client->evaluateOtpSend(['ip' => self::IP]);
        self::assertFalse($client->getCircuitBreaker(CircuitBreaker::ROUTE_EVALUATE)->isOpen());

        foreach ($responses as $response) {
            $this->transport->queue($response);
            self::assertNull($client->netIntel('8.8.8.8'));
        }

        self::assertTrue($client->getCircuitBreaker(CircuitBreaker::ROUTE_NETINTEL)->isOpen());
        self::assertFalse($client->getCircuitBreaker(CircuitBreaker::ROUTE_EVALUATE)->isOpen());

        $this->transport->queue(FakeTransport::problem(503, 'Service Unavailable'));
        $client->evaluateOtpSend(['ip' => self::IP]);
        self::assertTrue($client->getCircuitBreaker(CircuitBreaker::ROUTE_EVALUATE)->isOpen());
    }

    /**
     * @return array<string, array{0: list<Response>}>
     */
    public static function isolatedNetIntelFailureResponses(): array
    {
        return [
            'HTTP 429 on netintel' => [[FakeTransport::problem(429, 'Too Many Requests', [], ['Retry-After' => '25'])]],
            'HTTP 503 on netintel' => [[FakeTransport::problem(503, 'Service Unavailable'), FakeTransport::problem(503, 'Service Unavailable')]],
            'HTTP 404 on netintel' => [[FakeTransport::problem(404, 'Not Found'), FakeTransport::problem(404, 'Not Found')]],
        ];
    }

    public function testNetIntelSuccessNeverResetsEvaluateFailureStreak(): void
    {
        $this->transport->queue(
            FakeTransport::problem(503, 'Service Unavailable'),
            self::json(self::netIntelBody()),
            FakeTransport::problem(503, 'Service Unavailable')
        );
        $client = $this->client(['breakerFailureThreshold' => 2]);

        $client->evaluateOtpSend(['ip' => self::IP]);
        self::assertNotNull($client->netIntel('8.8.8.8'));
        $client->evaluateOtpSend(['ip' => self::IP]);

        self::assertTrue($client->getCircuitBreaker(CircuitBreaker::ROUTE_EVALUATE)->isOpen());
        self::assertFalse($client->getCircuitBreaker(CircuitBreaker::ROUTE_NETINTEL)->isOpen());
    }

    public function testOpenBreakerSkipsNetIntelButNotLookup(): void
    {
        $body = ['ip' => '8.8.8.8', 'country' => ['iso_code' => 'US']];
        $this->transport->queue(self::json($body));
        $client = $this->client();
        $client->getCircuitBreaker(CircuitBreaker::ROUTE_NETINTEL)->open(30);

        self::assertNull($client->netIntel('8.8.8.8'));
        self::assertSame(0, $this->transport->count());

        // The public route needs no API key: a breaker opened for the key, by a 401 for
        // example, must not hide it. Go and .NET behave the same way.
        self::assertSame($body, $client->lookup('8.8.8.8'));
        self::assertSame(1, $this->transport->count());
    }

    public function testLookupIsPublicAndSendsNoApiKey(): void
    {
        $body = ['ip' => self::IP, 'country' => ['iso_code' => 'ID', 'name' => 'Indonesia'], 'network' => ['asn' => 64496]];
        $this->transport->queue(self::json($body));

        $result = $this->client()->lookup(self::IP);

        self::assertSame($body, $result);
        $request = $this->transport->last();
        self::assertSame('GET', $request['method']);
        self::assertSame('https://api.panoptid.online/lookup/' . self::IP, $request['url']);
        self::assertSame(['Accept' => 'application/json'], $request['headers']);
        self::assertStringNotContainsString(self::KEY, (string) json_encode($request));
    }

    public function testLookupSupportsLocaleAndExtendedOptions(): void
    {
        $body = ['ip' => self::IP, 'country' => ['iso_code' => 'ID']];
        $this->transport->always(self::json($body));
        $client = $this->client();

        self::assertSame($body, $client->lookup(self::IP, ['locale' => 'ru', 'extended' => true]));
        self::assertSame('https://api.panoptid.online/lookup/' . self::IP . '?extended=1&locale=ru', $this->transport->last()['url']);
        self::assertSame(['Accept' => 'application/json'], $this->transport->last()['headers']);

        $client->lookup(self::IP, ['locale' => ' pt-BR ']);
        self::assertSame('https://api.panoptid.online/lookup/' . self::IP . '?locale=pt-BR', $this->transport->last()['url']);

        $client->lookup(self::IP, ['extended' => true]);
        self::assertSame('https://api.panoptid.online/lookup/' . self::IP . '?extended=1', $this->transport->last()['url']);

        $client->lookup('2001:db8::1', ['locale' => 'ru', 'extended' => true]);
        self::assertSame('https://api.panoptid.online/lookup/2001:db8::1?extended=1&locale=ru', $this->transport->last()['url']);

        // Malformed or injection-attempt locales are omitted fail-open.
        foreach (['', '   ', 'ru&evil=1', "ru\r\nX-Injected: 1", '../../v1/evaluate', 123] as $badLocale) {
            $client->lookup(self::IP, ['locale' => $badLocale, 'extended' => false]);
            self::assertSame('https://api.panoptid.online/lookup/' . self::IP, $this->transport->last()['url']);
        }
    }

    public function testLookupLogsWarningOnHttp400UnsupportedLocale(): void
    {
        $this->transport->queue(FakeTransport::problem(400, 'Invalid Parameter'));
        $client = $this->client(['breakerFailureThreshold' => 1]);

        self::assertNull($client->lookup(self::IP, ['locale' => 'id']));
        self::assertSame('https://api.panoptid.online/lookup/' . self::IP . '?locale=id', $this->transport->last()['url']);
        self::assertFalse($client->getCircuitBreaker(CircuitBreaker::ROUTE_EVALUATE)->isOpen());
        self::assertFalse($client->getCircuitBreaker(CircuitBreaker::ROUTE_NETINTEL)->isOpen());
        self::assertCount(1, $this->logger->records);
        self::assertSame('warning', $this->logger->records[0]['level']);
        self::assertSame('Argus /lookup failed: http=400 err=Invalid Parameter', $this->logger->records[0]['message']);
        self::assertSame(['operation' => 'lookup', 'http_status' => 400], $this->logger->records[0]['context']);
    }

    /**
     * @dataProvider lookupNonAnswers
     */
    public function testLookupTreatsNonSuccessResponsesAsNoDataWithoutTouchingBreaker(Response $response, int $expectedLogRecords): void
    {
        $this->transport->queue($response);
        $client = $this->client(['breakerFailureThreshold' => 1]);

        self::assertNull($client->lookup(self::IP));
        // Lookup never touches the circuit breaker of the API key.
        self::assertFalse($client->getCircuitBreaker(CircuitBreaker::ROUTE_EVALUATE)->isOpen());
        self::assertFalse($client->getCircuitBreaker(CircuitBreaker::ROUTE_NETINTEL)->isOpen());
        self::assertCount($expectedLogRecords, $this->logger->records);
        foreach ($this->logger->records as $record) {
            self::assertSame('warning', $record['level']);
            self::assertSame('lookup', $record['context']['operation'] ?? null);
        }
    }

    /**
     * @return array<string, array{0: Response, 1: int}>
     */
    public static function lookupNonAnswers(): array
    {
        return [
            'bad request (private IP or invalid parameter)' => [FakeTransport::problem(400, 'Bad Request'), 1],
            'unknown address' => [FakeTransport::problem(404, 'Not Found'), 0],
            // The public route is limited per client address: it says nothing about the API key.
            'rate limited' => [FakeTransport::problem(429, 'Too Many Requests'), 1],
            'server error' => [FakeTransport::problem(502, 'Bad Gateway'), 1],
            'transport error' => [Response::transportError('curl error 7'), 1],
            'not JSON' => [new Response(200, [], 'pong'), 1],
        ];
    }

    public function testFailingLookupsDoNotBlockEvaluate(): void
    {
        $this->transport->queue(
            FakeTransport::problem(502, 'Bad Gateway'),
            FakeTransport::problem(502, 'Bad Gateway'),
            Response::transportError('curl error 28')
        );
        $client = $this->client(['breakerFailureThreshold' => 1]);

        for ($i = 0; $i < 3; $i++) {
            self::assertNull($client->lookup(self::IP));
        }

        self::assertFalse($client->getCircuitBreaker()->isOpen());
        self::assertSame(0, $client->getCircuitBreaker()->getRemainingOpenSeconds());
    }

    public function testDisabledClientAnswersNull(): void
    {
        $client = new Client(Config::disabled(), $this->transport, $this->store, $this->logger);

        self::assertNull($client->netIntel('8.8.8.8'));
        self::assertNull($client->lookup('8.8.8.8'));
        self::assertSame(0, $this->transport->count());
    }

    public function testCustomNetIntelTimeout(): void
    {
        $this->transport->always(self::json(self::netIntelBody()));

        $this->client(['netIntelTimeoutMs' => 150])->netIntel('8.8.8.8');

        self::assertSame([150, 150], [$this->transport->last()['connectTimeoutMs'], $this->transport->last()['timeoutMs']]);
    }
}
