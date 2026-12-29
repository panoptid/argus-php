<?php

declare(strict_types=1);

namespace Panoptid\Argus\Tests;

use Panoptid\Argus\Client;
use Panoptid\Argus\Crypto\EntityHasher;
use Panoptid\Argus\Doctor\Doctor;
use Panoptid\Argus\Tests\Support\FakeTransport;
use Panoptid\Argus\Tests\Support\LoopbackServer;
use Panoptid\Argus\Tests\Support\TestCase;
use Panoptid\Argus\Transport\Response;

final class DoctorTest extends TestCase
{
    private const KEY = 'arg_test_0123456789abcdef';
    private const SECRET = 'a-long-enough-hmac-secret-0123456789abcdef';
    private const NOW = 1800000000;

    /**
     * @var list<FakeTransport>
     */
    private array $transports = [];

    /**
     * @var list<int>
     */
    private array $sleeps = [];

    /**
     * @param list<Response|\Throwable> $responses One per cold request; the last one repeats.
     */
    private function doctor(array $responses): Doctor
    {
        $this->transports = [];
        $this->sleeps = [];

        return new Doctor(
            function () use (&$responses): FakeTransport {
                $response = count($responses) > 1 ? array_shift($responses) : $responses[0];
                $transport = (new FakeTransport())->queue($response);
                $this->transports[] = $transport;

                return $transport;
            },
            static function (): int {
                return self::NOW;
            },
            function (int $milliseconds): void {
                $this->sleeps[] = $milliseconds;
            }
        );
    }

    /**
     * @param array<string, float> $timings
     */
    private static function response(int $status, int $serverTime = self::NOW, array $timings = []): Response
    {
        $timings += ['namelookup_ms' => 2.0, 'connect_ms' => 42.0, 'appconnect_ms' => 120.0, 'starttransfer_ms' => 170.0, 'total_ms' => 171.0];

        return new Response(
            $status,
            ['Date' => gmdate('D, d M Y H:i:s \G\M\T', $serverTime), 'Content-Type' => 'application/json'],
            $status === 200 ? '{"ip":"8.8.8.8","degraded_signals":[]}' : '{"title":"Problem"}',
            '',
            $timings
        );
    }

    /**
     * @param array{checks: list<array{id: string, status: string, message: string}>} $report
     *
     * @return array{id: string, status: string, message: string}
     */
    private static function check(array $report, string $id): array
    {
        foreach ($report['checks'] as $check) {
            if ($check['id'] === $id) {
                return $check;
            }
        }
        self::fail('The report has no "' . $id . '" check.');
    }

    public function testHealthyHost(): void
    {
        $report = $this->doctor([self::response(200)])->run([
            'baseUrl' => 'https://api.panoptid.online/',
            'apiKey' => self::KEY,
            'hmacSecret' => self::SECRET,
            'samples' => 5,
        ]);

        self::assertTrue($report['ok']);
        self::assertSame(Client::VERSION, $report['version']);
        self::assertSame('https://api.panoptid.online', $report['baseUrl']);
        foreach (['php', 'extensions', 'tls', 'hmac', 'hmac-secret', 'config', 'reachability', 'api-key', 'clock'] as $id) {
            self::assertContains(self::check($report, $id)['status'], [Doctor::OK, Doctor::WARN], $id);
        }
        self::assertSame(Doctor::OK, self::check($report, 'hmac')['status']);
        self::assertSame(Doctor::OK, self::check($report, 'api-key')['status']);
        self::assertSame(Doctor::OK, self::check($report, 'clock')['status']);
        self::assertStringContainsString('5 of 5 cold request(s) answered', self::check($report, 'reachability')['message']);
        self::assertStringContainsString('connect+TLS p50 120 ms, p95 120 ms; total p50 171 ms, p95 171 ms', self::check($report, 'latency')['message']);
        self::assertSame(['connectTimeoutMs' => 300, 'timeoutMs' => 500, 'eventsTimeoutMs' => 1000], $report['recommendation']);

        // Every sample is a cold request on its own transport, spaced out, to the read-only route.
        self::assertCount(5, $this->transports);
        self::assertSame([150, 150, 150, 150], $this->sleeps);
        foreach ($this->transports as $transport) {
            self::assertSame(1, $transport->count());
            $request = $transport->last();
            self::assertSame('GET', $request['method']);
            self::assertSame('https://api.panoptid.online/v1/netintel/8.8.8.8', $request['url']);
            self::assertSame('Bearer ' . self::KEY, $request['headers']['Authorization']);
            self::assertNull($request['body']);
        }
    }

    public function testFarAwayHostGetsLargerTimeouts(): void
    {
        $slow = self::response(200, self::NOW, ['connect_ms' => 190.0, 'appconnect_ms' => 590.0, 'total_ms' => 790.0]);

        $report = $this->doctor([$slow])->run(['apiKey' => self::KEY, 'samples' => 3]);

        self::assertSame(['connectTimeoutMs' => 900, 'timeoutMs' => 1200, 'eventsTimeoutMs' => 2400], $report['recommendation']);
        self::assertStringContainsString("connectTimeoutMs = 900\n", Doctor::render($report));
    }

    /**
     * @dataProvider timeoutRecommendations
     *
     * @param list<float> $tls
     * @param list<float> $total
     * @param array{connectTimeoutMs: int, timeoutMs: int, eventsTimeoutMs: int} $expected
     */
    public function testRecommendTimeouts(array $tls, array $total, array $expected): void
    {
        $actual = Doctor::recommendTimeouts($tls, $total);

        self::assertSame($expected, $actual);
        self::assertLessThanOrEqual($actual['timeoutMs'], $actual['connectTimeoutMs']);
        self::assertGreaterThanOrEqual(min(10000, 2 * $actual['timeoutMs']), $actual['eventsTimeoutMs']);
    }

    /**
     * @return array<string, array{0: list<float>, 1: list<float>, 2: array{connectTimeoutMs: int, timeoutMs: int, eventsTimeoutMs: int}}>
     */
    public static function timeoutRecommendations(): array
    {
        return [
            'same region: never below the defaults' => [[20.0, 25.0, 30.0], [40.0, 45.0, 60.0], ['connectTimeoutMs' => 300, 'timeoutMs' => 500, 'eventsTimeoutMs' => 1000]],
            'no measurements' => [[], [], ['connectTimeoutMs' => 300, 'timeoutMs' => 500, 'eventsTimeoutMs' => 1000]],
            'another continent' => [[400.0, 400.0, 400.0], [600.0, 600.0, 600.0], ['connectTimeoutMs' => 600, 'timeoutMs' => 900, 'eventsTimeoutMs' => 1800]],
            'p95 drives the result, not the median' => [
                [100.0, 100.0, 100.0, 100.0, 100.0, 100.0, 100.0, 100.0, 100.0, 800.0],
                [150.0, 150.0, 150.0, 150.0, 150.0, 150.0, 150.0, 150.0, 150.0, 900.0],
                ['connectTimeoutMs' => 1200, 'timeoutMs' => 1400, 'eventsTimeoutMs' => 2800],
            ],
            'capped at the SDK maximum' => [[9000.0], [9500.0], ['connectTimeoutMs' => 10000, 'timeoutMs' => 10000, 'eventsTimeoutMs' => 10000]],
        ];
    }

    public function testPercentile(): void
    {
        $values = [];
        for ($i = 20; $i >= 1; $i--) {
            $values[] = (float) $i;
        }

        self::assertSame(19.0, Doctor::percentile($values, 95.0));
        self::assertSame(10.0, Doctor::percentile($values, 50.0));
        self::assertSame(20.0, Doctor::percentile($values, 100.0));
        self::assertSame(1.0, Doctor::percentile($values, 0.0));
        self::assertSame(7.5, Doctor::percentile([7.5], 95.0));
        self::assertSame(0.0, Doctor::percentile([], 95.0));
    }

    /**
     * @dataProvider clockSkews
     */
    public function testClockSkewGuard(int $skew, string $expectedStatus, string $expectedText): void
    {
        [$status, $message] = Doctor::assessClockSkew($skew);

        self::assertSame($expectedStatus, $status);
        self::assertStringContainsString($expectedText, $message);
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: string}>
     */
    public static function clockSkews(): array
    {
        return [
            'in sync' => [0, Doctor::OK, '0 s ahead of'],
            'two minutes ahead' => [120, Doctor::OK, '120 s ahead of'],
            'drifting' => [121, Doctor::WARN, 'synchronise the clock'],
            'at the limit' => [300, Doctor::WARN, '300 s ahead of'],
            'beyond the limit' => [301, Doctor::FAIL, '422 out_of_range'],
            'behind' => [-301, Doctor::FAIL, '301 s behind'],
        ];
    }

    public function testClockSkewIsMeasuredAgainstTheServerDateHeader(): void
    {
        $report = $this->doctor([self::response(200, self::NOW - 400)])->run(['apiKey' => self::KEY, 'samples' => 3]);

        self::assertFalse($report['ok']);
        $clock = self::check($report, 'clock');
        self::assertSame(Doctor::FAIL, $clock['status']);
        self::assertStringContainsString('400 s ahead of the Argus server clock', $clock['message']);
    }

    public function testMissingDateHeaderIsAWarning(): void
    {
        $response = new Response(200, [], '{"ip":"8.8.8.8"}', '', ['total_ms' => 50.0, 'connect_ms' => 10.0]);

        $report = $this->doctor([$response])->run(['apiKey' => self::KEY, 'samples' => 3]);

        self::assertTrue($report['ok']);
        self::assertSame(Doctor::WARN, self::check($report, 'clock')['status']);
    }

    /**
     * @dataProvider apiKeyOutcomes
     */
    public function testApiKeyCheck(string $apiKey, int $status, string $expectedStatus, string $expectedText, bool $expectedOk): void
    {
        $report = $this->doctor([self::response($status)])->run(['apiKey' => $apiKey, 'samples' => 3]);

        $check = self::check($report, 'api-key');
        self::assertSame($expectedStatus, $check['status']);
        self::assertStringContainsString($expectedText, $check['message']);
        self::assertSame($expectedOk, $report['ok']);
        self::assertSame($apiKey !== '', isset($this->transports[0]->last()['headers']['Authorization']));
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: string, 3: string, 4: bool}>
     */
    public static function apiKeyOutcomes(): array
    {
        return [
            'accepted' => [self::KEY, 200, Doctor::OK, 'API key accepted', true],
            'rejected' => [self::KEY, 401, Doctor::FAIL, 'API key rejected (HTTP 401)', false],
            'forbidden' => [self::KEY, 403, Doctor::FAIL, 'API key rejected (HTTP 403)', false],
            'rate limited' => [self::KEY, 429, Doctor::WARN, 'rate limited', true],
            'server error' => [self::KEY, 503, Doctor::WARN, 'Unexpected HTTP 503', true],
            'wrong endpoint' => [self::KEY, 404, Doctor::FAIL, 'baseUrl does not point at an Argus API', false],
            'no key, endpoint asks for one' => ['', 401, Doctor::INFO, 'ARGUS_API_KEY is not set', true],
            'no key, endpoint is open' => ['', 200, Doctor::WARN, 'answered 200 instead of 401', true],
        ];
    }

    public function testUnreachableEndpoint(): void
    {
        $report = $this->doctor([Response::transportError('curl error 28: Connection timed out after 5001 milliseconds')])
            ->run(['apiKey' => self::KEY, 'samples' => 3]);

        self::assertFalse($report['ok']);
        self::assertNull($report['recommendation']);
        $check = self::check($report, 'reachability');
        self::assertSame(Doctor::FAIL, $check['status']);
        self::assertStringContainsString('No HTTP response from https://api.panoptid.online in 3 attempt(s): curl error 28', $check['message']);
        self::assertStringContainsString('Result: FAILED (1 failure(s)', Doctor::render($report));
    }

    public function testPartialFailuresAreAWarning(): void
    {
        $report = $this->doctor([
            self::response(200),
            Response::transportError('curl error 28: timed out'),
            new \RuntimeException('boom'),
            self::response(200),
        ])->run(['apiKey' => self::KEY, 'samples' => 4]);

        self::assertTrue($report['ok']);
        $check = self::check($report, 'reachability');
        self::assertSame(Doctor::WARN, $check['status']);
        self::assertStringContainsString('2 of 4 cold request(s) answered; 2 failed (last error: transport exception: RuntimeException)', $check['message']);
    }

    public function testSampleCountIsClamped(): void
    {
        $this->doctor([self::response(200)])->run(['apiKey' => self::KEY, 'samples' => 1]);
        self::assertCount(3, $this->transports);

        $this->doctor([self::response(200)])->run(['apiKey' => self::KEY, 'samples' => 5000]);
        self::assertCount(100, $this->transports);

        $this->doctor([self::response(200)])->run(['apiKey' => self::KEY]);
        self::assertCount(20, $this->transports);
    }

    public function testLocalChecksOnly(): void
    {
        $report = $this->doctor([self::response(200)])->run(['network' => false]);

        self::assertTrue($report['ok']);
        self::assertSame([], $this->transports);
        self::assertSame(Doctor::INFO, self::check($report, 'network')['status']);
        self::assertSame(Doctor::INFO, self::check($report, 'hmac-secret')['status']);
        self::assertNull($report['recommendation']);
        self::assertSame('https://api.panoptid.online', $report['baseUrl']);
    }

    public function testARejectedEndpointIsShownWithoutItsCredentials(): void
    {
        $report = $this->doctor([self::response(200)])->run([
            'network' => false,
            'baseUrl' => 'https://ops:hunter2-password@argus.example.com/path?token=leaked-token#frag',
        ]);

        self::assertFalse($report['ok']);
        self::assertSame(Doctor::FAIL, self::check($report, 'config')['status']);
        self::assertSame('https://[REDACTED]@argus.example.com/path?[REDACTED]', $report['baseUrl']);
        $rendered = Doctor::render($report) . Doctor::toJson($report);
        self::assertStringNotContainsString('hunter2-password', $rendered);
        self::assertStringNotContainsString('leaked-token', $rendered);
    }

    public function testAcceptedEndpointDisplayUrlIsRedactedWhileRawUrlIsProbed(): void
    {
        $pathToken = 'arg_live_0123456789';
        $report = $this->doctor([self::response(200)])->run([
            'baseUrl' => 'https://api.example.com/' . $pathToken . '/',
            'apiKey' => self::KEY,
            'hmacSecret' => self::SECRET,
            'samples' => 3,
        ]);

        self::assertTrue($report['ok']);
        self::assertSame('https://api.example.com/[REDACTED_KEY]', $report['baseUrl']);
        self::assertSame(Doctor::OK, self::check($report, 'config')['status']);
        self::assertSame(
            'Endpoint https://api.example.com/[REDACTED_KEY] is acceptable.',
            self::check($report, 'config')['message']
        );

        $json = Doctor::toJson($report);
        self::assertIsString($json);
        $decoded = json_decode($json, true);
        self::assertIsArray($decoded);
        self::assertSame('https://api.example.com/[REDACTED_KEY]', $decoded['base_url']);

        $rendered = Doctor::render($report) . $json;
        self::assertStringNotContainsString($pathToken, $rendered);
        self::assertStringNotContainsString(self::KEY, $rendered);
        self::assertStringNotContainsString(self::SECRET, $rendered);

        self::assertCount(3, $this->transports);
        foreach ($this->transports as $transport) {
            self::assertSame(
                'https://api.example.com/' . $pathToken . '/v1/netintel/8.8.8.8',
                $transport->last()['url']
            );
        }
    }

    public function testUnreachableAcceptedEndpointRedactsSecretsInReachabilityOutput(): void
    {
        $pathToken = 'arg_live_0123456789';
        $opaqueKey = 'opaque-secret-token-987654';
        $rawBase = 'https://api.example.com/' . $pathToken . '/' . $opaqueKey;
        $report = $this->doctor([
            Response::transportError('curl error 28: failed to connect to ' . $rawBase . '/v1/netintel/8.8.8.8'),
        ])->run([
            'baseUrl' => $rawBase . '/',
            'apiKey' => $opaqueKey,
            'hmacSecret' => self::SECRET,
            'samples' => 3,
        ]);

        self::assertFalse($report['ok']);
        self::assertSame('https://api.example.com/[REDACTED_KEY]/[REDACTED]', $report['baseUrl']);
        self::assertSame(
            'Endpoint https://api.example.com/[REDACTED_KEY]/[REDACTED] is acceptable.',
            self::check($report, 'config')['message']
        );
        $reachability = self::check($report, 'reachability');
        self::assertSame(Doctor::FAIL, $reachability['status']);
        self::assertStringContainsString(
            'No HTTP response from https://api.example.com/[REDACTED_KEY]/[REDACTED] in 3 attempt(s):',
            $reachability['message']
        );

        $rendered = Doctor::render($report) . (string) Doctor::toJson($report);
        self::assertStringNotContainsString($pathToken, $rendered);
        self::assertStringNotContainsString($opaqueKey, $rendered);
        self::assertStringNotContainsString(self::SECRET, $rendered);

        self::assertCount(3, $this->transports);
        foreach ($this->transports as $transport) {
            self::assertSame($rawBase . '/v1/netintel/8.8.8.8', $transport->last()['url']);
        }
    }

    public function testAcceptedEndpointStripsBidiControlsAndRedactsTokensWithoutNetwork(): void
    {
        $report = $this->doctor([self::response(200)])->run([
            'network' => false,
            'baseUrl' => "https://api.example.com/\u{202E}arg_live_0123456789",
        ]);

        self::assertTrue($report['ok']);
        self::assertSame('https://api.example.com/[REDACTED_KEY]', $report['baseUrl']);
        self::assertSame(
            'Endpoint https://api.example.com/[REDACTED_KEY] is acceptable.',
            self::check($report, 'config')['message']
        );
        $rendered = Doctor::render($report) . (string) Doctor::toJson($report);
        self::assertStringNotContainsString('arg_live_0123456789', $rendered);
        self::assertStringNotContainsString("\u{202E}", $rendered);
    }

    public function testRedactUrlMasksConfiguredSecretsLongestFirst(): void
    {
        self::assertSame(
            'https://api.example.com/[REDACTED]/v1',
            Doctor::redactUrl(
                'https://api.example.com/secret-prefix-extended/v1',
                ['secret-prefix', 'secret-prefix-extended']
            )
        );
    }

    public function testAcceptedEndpointRedactsPercentEncodedConfiguredSecretWhileProbingRaw(): void
    {
        $apiKey = 'k+y/with=chars';
        $encodedUpper = 'k%2By%2Fwith%3Dchars';
        $encodedLower = 'k%2by%2fwith%3dchars';

        self::assertSame(
            'https://api.example.com/[REDACTED]',
            Doctor::redactUrl('https://api.example.com/' . $encodedUpper, [$apiKey])
        );
        self::assertSame(
            'https://api.example.com/[REDACTED]',
            Doctor::redactUrl('https://api.example.com/' . $encodedLower, [$apiKey])
        );

        $rawBase = 'https://api.example.com/' . $encodedUpper;
        $report = $this->doctor([
            Response::transportError('curl error 28: failed to connect to ' . $rawBase . '/v1/netintel/8.8.8.8'),
        ])->run([
            'baseUrl' => $rawBase,
            'apiKey' => $apiKey,
            'hmacSecret' => self::SECRET,
            'samples' => 3,
        ]);

        self::assertFalse($report['ok']);
        self::assertSame('https://api.example.com/[REDACTED]', $report['baseUrl']);
        self::assertSame(
            'Endpoint https://api.example.com/[REDACTED] is acceptable.',
            self::check($report, 'config')['message']
        );
        self::assertStringContainsString(
            'No HTTP response from https://api.example.com/[REDACTED] in 3 attempt(s):',
            self::check($report, 'reachability')['message']
        );

        $rendered = Doctor::render($report) . (string) Doctor::toJson($report);
        self::assertStringNotContainsString($apiKey, $rendered);
        self::assertStringNotContainsString($encodedUpper, $rendered);
        self::assertStringNotContainsString(self::SECRET, $rendered);

        self::assertCount(3, $this->transports);
        foreach ($this->transports as $transport) {
            self::assertSame($rawBase . '/v1/netintel/8.8.8.8', $transport->last()['url']);
        }
    }

    /**
     * @dataProvider urlsToRedact
     */
    public function testRedactUrl(string $url, string $expected): void
    {
        self::assertSame($expected, Doctor::redactUrl($url));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function urlsToRedact(): array
    {
        return [
            'clean' => ['https://argus.example.com/base', 'https://argus.example.com/base'],
            'user and password' => ['https://user:secret@argus.example.com', 'https://[REDACTED]@argus.example.com'],
            'user only' => ['http://token@127.0.0.1:8080', 'http://[REDACTED]@127.0.0.1:8080'],
            'no scheme' => ['user:secret@argus.example.com', '[REDACTED]@argus.example.com'],
            'at sign in the path is kept' => ['https://argus.example.com/a@b', 'https://argus.example.com/a@b'],
            'query' => ['https://argus.example.com/?apiKey=secret', 'https://argus.example.com/?[REDACTED]'],
            'fragment' => ['https://argus.example.com/#secret', 'https://argus.example.com/?[REDACTED]'],
            'control characters' => ["https://argus.example.com/\r\nX: y", 'https://argus.example.com/%0D%0AX: y'],
            'C1 controls and Bidi overrides stripped' => ["https://argus.example.com/\u{009B}31m\u{0085}\u{202E}\u{2066}path", 'https://argus.example.com/path'],
            'raw 0x9B CSI in invalid UTF-8 stripped' => ["https://argus.example.com/\x9B31mpath", 'https://argus.example.com/path'],
            'raw 0x9B before query still redacts query' => ["https://argus.example.com/\x9B?token=SECRETVALUE", 'https://argus.example.com/?[REDACTED]'],
            'U+009B before query still redacts query' => ["https://argus.example.com/\u{009B}?token=SECRETVALUE", 'https://argus.example.com/?[REDACTED]'],
            'arg token in path redacted' => ['https://argus.example.com/arg_live_secret1234/v1', 'https://argus.example.com/[REDACTED_KEY]/v1'],
            'arg token preceded by control byte redacted' => ["https://argus.example.com/\x1barg_live_secret1234", 'https://argus.example.com/%1B[REDACTED_KEY]'],
            'long' => ['https://argus.example.com/' . str_repeat('a', 300), 'https://argus.example.com/' . str_repeat('a', 174) . '...'],
        ];
    }

    public function testJsonReportSurvivesInvalidUtf8(): void
    {
        $report = $this->doctor([self::response(200)])->run(['network' => false, 'baseUrl' => "ftp://argus.example.com/\xff\xfe"]);

        $json = Doctor::toJson($report);
        self::assertIsString($json);
        $decoded = json_decode($json, true);
        self::assertIsArray($decoded);
        self::assertSame("ftp://argus.example.com/\u{FFFD}\u{FFFD}", $decoded['base_url']);
    }

    public function testJsonSchemaV2NoNetwork(): void
    {
        $report = $this->doctor([self::response(200)])->run(['network' => false]);
        self::assertNull($report['latencyMs']);
        self::assertNull($report['recommendation']);

        $json = Doctor::toJson($report);
        self::assertIsString($json);
        $decoded = json_decode($json, true);
        self::assertIsArray($decoded);
        self::assertSame(
            ['schema_version', 'sdk', 'version', 'base_url', 'ok', 'checks'],
            array_keys($decoded)
        );
        self::assertSame(2, $decoded['schema_version']);
        self::assertSame('argus-php', $decoded['sdk']);
        self::assertSame(Client::VERSION, $decoded['version']);
        self::assertSame('https://api.panoptid.online', $decoded['base_url']);
        self::assertTrue($decoded['ok']);
        self::assertArrayNotHasKey('latency_ms', $decoded);
        self::assertArrayNotHasKey('recommended_timeouts_ms', $decoded);
        self::assertNotSame([], $decoded['checks']);
        foreach ($decoded['checks'] as $item) {
            self::assertSame(['id', 'status', 'message'], array_keys($item));
            self::assertContains($item['status'], [Doctor::OK, Doctor::INFO, Doctor::WARN, Doctor::FAIL]);
        }
    }

    public function testJsonSchemaV2WithMockedNetwork(): void
    {
        $report = $this->doctor([self::response(200)])->run([
            'baseUrl' => 'https://api.panoptid.online/',
            'apiKey' => self::KEY,
            'hmacSecret' => self::SECRET,
            'samples' => 3,
        ]);
        self::assertSame(['cold_connect_p95' => 120, 'cold_total_p95' => 171], $report['latencyMs']);

        $json = Doctor::toJson($report);
        self::assertIsString($json);
        $decoded = json_decode($json, true);
        self::assertIsArray($decoded);
        self::assertSame(
            ['schema_version', 'sdk', 'version', 'base_url', 'ok', 'checks', 'latency_ms', 'recommended_timeouts_ms'],
            array_keys($decoded)
        );
        self::assertSame(2, $decoded['schema_version']);
        self::assertSame('argus-php', $decoded['sdk']);
        self::assertSame(Client::VERSION, $decoded['version']);
        self::assertSame('https://api.panoptid.online', $decoded['base_url']);
        self::assertTrue($decoded['ok']);
        self::assertSame(['cold_connect_p95' => 120, 'cold_total_p95' => 171], $decoded['latency_ms']);
        self::assertSame(
            ['connect_timeout' => 300, 'eval_timeout' => 500, 'events_timeout' => 1000],
            $decoded['recommended_timeouts_ms']
        );
    }

    public function testProbeSanitizesTransportErrorsAndParsesHttpDatesSafely(): void
    {
        $dirtyError = "curl error 56: proxy \x1b[31mrejected\x1b[0m \u{009B}32m\x9B33m\u{202E}Bearer arg_live_supersecret123 " . self::KEY . "\r\nforged";
        $report = $this->doctor([Response::transportError($dirtyError)])->run([
            'apiKey' => self::KEY,
            'samples' => 3,
        ]);

        self::assertFalse($report['ok']);
        self::assertNull($report['latencyMs']);
        $reachability = self::check($report, 'reachability')['message'];
        $combined = $reachability . Doctor::render($report) . (string) Doctor::toJson($report);
        self::assertStringNotContainsString("\x1b", $combined);
        self::assertStringNotContainsString("\u{009B}", $combined);
        self::assertStringNotContainsString("\x9B", $combined);
        self::assertStringNotContainsString("\u{202E}", $combined);
        self::assertStringNotContainsString('arg_live_supersecret123', $combined);
        self::assertStringNotContainsString(self::KEY, $combined);
        self::assertStringNotContainsString("\r", $reachability);
        self::assertStringNotContainsString("\n", $reachability);

        // Relative, malformed or two-digit-year IMF-fixdate Date headers must not trigger PHP warnings
        // or be treated as valid server clocks.
        foreach (['not-a-date', 'yesterday', '+1 hour', 'Fri, 15 Jan 27 08:00:00 GMT', "Fri, 15 Jan 2027 08:00:00 GMT\r\nX: 1"] as $badDate) {
            $badDateResponse = new Response(200, ['Date' => $badDate], '{"ip":"8.8.8.8"}', '', ['total_ms' => 50.0, 'connect_ms' => 10.0]);
            $badReport = $this->doctor([$badDateResponse])->run(['apiKey' => self::KEY, 'samples' => 3]);
            self::assertSame(Doctor::WARN, self::check($badReport, 'clock')['status'], 'invalid date: ' . $badDate);
        }

        // RFC 2822 numeric offset Date header is accepted cleanly.
        $rfc2822 = new Response(200, ['Date' => gmdate('D, d M Y H:i:s +0000', self::NOW)], '{"ip":"8.8.8.8"}', '', ['total_ms' => 50.0, 'connect_ms' => 10.0]);
        $okReport = $this->doctor([$rfc2822])->run(['apiKey' => self::KEY, 'samples' => 3]);
        self::assertSame(Doctor::OK, self::check($okReport, 'clock')['status']);
    }

    /**
     * @dataProvider resolvers
     */
    public function testResolverCheck(int $features, string $ares, string $expectedStatus, string $expectedText): void
    {
        if (!defined('CURL_VERSION_ASYNCHDNS')) {
            self::markTestSkipped('ext-curl is not loaded.');
        }

        $check = Doctor::assessResolver($features, $ares);

        self::assertSame('dns', $check['id']);
        self::assertSame($expectedStatus, $check['status']);
        self::assertStringContainsString($expectedText, $check['message']);
        self::assertStringContainsString('options timeout:1 attempts:2', $check['message']);
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: string, 3: string}>
     */
    public static function resolvers(): array
    {
        $async = defined('CURL_VERSION_ASYNCHDNS') ? (int) constant('CURL_VERSION_ASYNCHDNS') : 0;

        return [
            'synchronous' => [0, '', Doctor::WARN, 'resolves host names synchronously'],
            'threaded' => [$async, '', Doctor::OK, 'Asynchronous DNS (threaded resolver)'],
            'c-ares' => [$async, '1.34.5', Doctor::OK, 'Asynchronous DNS (c-ares 1.34.5)'],
        ];
    }

    public function testReportIncludesTheResolverOfThisHost(): void
    {
        if (!extension_loaded('curl')) {
            self::markTestSkipped('ext-curl is not loaded.');
        }

        $report = $this->doctor([self::response(200)])->run(['network' => false]);

        self::assertContains(self::check($report, 'dns')['status'], [Doctor::OK, Doctor::WARN]);
    }

    public function testInsecureEndpointIsRefusedBeforeAnyRequest(): void
    {
        $report = $this->doctor([self::response(200)])->run(['baseUrl' => 'http://argus.example.com', 'apiKey' => self::KEY]);

        self::assertFalse($report['ok']);
        self::assertSame(Doctor::FAIL, self::check($report, 'config')['status']);
        self::assertSame([], $this->transports, 'the API key is never sent over plain HTTP');
    }

    /**
     * @dataProvider hmacSecrets
     */
    public function testHmacSecretChecks(string $secret, string $version, string $expectedStatus): void
    {
        $report = $this->doctor([self::response(200)])->run(['network' => false, 'hmacSecret' => $secret, 'hmacKeyVersion' => $version]);

        self::assertSame($expectedStatus, self::check($report, 'hmac-secret')['status']);
        self::assertStringNotContainsString($secret === '' ? 'never-present' : $secret, (string) json_encode($report));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function hmacSecrets(): array
    {
        return [
            'not set' => ['', '', Doctor::INFO],
            'strong' => [self::SECRET, 'v1', Doctor::OK],
            'default version' => [self::SECRET, '', Doctor::OK],
            'short' => ['short-secret', 'v1', Doctor::WARN],
            'bad version' => [self::SECRET, 'one', Doctor::FAIL],
        ];
    }

    public function testGoldenVectorIsTheOneOfTheSpecification(): void
    {
        self::assertSame(
            Doctor::VECTOR_HASH,
            (new EntityHasher(Doctor::VECTOR_SECRET))->hashPhone(Doctor::VECTOR_PHONE)
        );
        self::assertSame(
            Doctor::VECTOR_HASH,
            'v1:' . hash_hmac('sha256', 'phone:' . Doctor::VECTOR_PHONE, Doctor::VECTOR_SECRET)
        );
        self::assertSame('/v1/netintel/8.8.8.8', Doctor::PROBE_PATH);
    }

    public function testReportNeverContainsASecret(): void
    {
        $report = $this->doctor([self::response(401)])->run(['apiKey' => self::KEY, 'hmacSecret' => self::SECRET, 'samples' => 3]);

        foreach ([(string) json_encode($report), Doctor::render($report)] as $output) {
            self::assertStringNotContainsString(self::KEY, $output);
            self::assertStringNotContainsString(self::SECRET, $output);
        }
    }

    public function testRender(): void
    {
        $text = Doctor::render($this->doctor([self::response(200)])->run(['apiKey' => self::KEY, 'samples' => 3]));

        self::assertStringStartsWith('PanoptID Argus doctor (panoptid/argus-php ' . Client::VERSION . ")\nEndpoint: https://api.panoptid.online\n", $text);
        self::assertMatchesRegularExpression('/^\[ OK \] api-key\s+API key accepted/m', $text);
        self::assertStringContainsString("Recommended timeouts for this host:\n  connectTimeoutMs = 300\n  timeoutMs        = 500\n  eventsTimeoutMs  = 1000\n", $text);
        self::assertMatchesRegularExpression('/\nResult: OK \(0 failure\(s\), [0-9]+ warning\(s\)\)\n\z/', $text);
    }

    public function testCommandLine(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is not available.');
        }

        [$code, $output] = self::runCommand(['--no-network']);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('HMAC-SHA256 test vector matches the specification.', $output);
        self::assertStringContainsString('Result: OK', $output);

        [$code, $output] = self::runCommand(['--no-network', '--json'], ['ARGUS_HMAC_SECRET' => 'short']);
        self::assertSame(0, $code, $output);
        $report = json_decode($output, true);
        self::assertIsArray($report);
        self::assertSame(2, $report['schema_version']);
        self::assertSame('argus-php', $report['sdk']);
        self::assertSame(Client::VERSION, $report['version']);
        self::assertSame('https://api.panoptid.online', $report['base_url']);
        self::assertTrue($report['ok']);
        self::assertArrayNotHasKey('latency_ms', $report);
        self::assertArrayNotHasKey('recommended_timeouts_ms', $report);
        self::assertSame(Doctor::WARN, self::check($report, 'hmac-secret')['status']);

        [$code, $output] = self::runCommand(['--no-network', '--base-url=http://argus.example.com']);
        self::assertSame(1, $code, $output);
        self::assertStringContainsString('[FAIL] config', $output);

        [$code, $output] = self::runCommand(['--version']);
        self::assertSame(0, $code, $output);
        self::assertSame('argus-doctor ' . Client::VERSION . "\n", $output);

        [$code, $output] = self::runCommand(['--help']);
        self::assertSame(0, $code);
        self::assertStringContainsString('Usage: argus-doctor [options]', $output);

        [$code, $output] = self::runCommand(['--api-key=arg_secret_12345678']);
        self::assertSame(2, $code, 'secrets are accepted from the environment only');
        self::assertStringContainsString('Unknown or invalid option: --api-key', $output);
        self::assertStringNotContainsString('arg_secret_12345678', $output);

        [$code, $output] = self::runCommand(["--bad\x1b[31m\u{202E}=arg_secret_12345678"]);
        self::assertSame(2, $code);
        self::assertStringNotContainsString("\x1b", $output);
        self::assertStringNotContainsString("\u{202E}", $output);
        self::assertStringNotContainsString('arg_secret_12345678', $output);

        foreach (['-kSecretValue', '--api-key:SecretValue', 'BareSecretValue'] as $secretArg) {
            [$code, $output] = self::runCommand([$secretArg]);
            self::assertSame(2, $code);
            self::assertStringContainsString('Unknown or invalid option: argument #1', $output);
            self::assertStringNotContainsString('SecretValue', $output);
        }
    }

    public function testCommandLineAgainstALoopbackServer(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is not available.');
        }
        $server = LoopbackServer::start();
        if ($server === null) {
            self::markTestSkipped('The loopback test server could not be started.');
        }

        try {
            $arguments = ['--base-url=' . $server->getBaseUrl(), '--samples=3'];

            [$code, $output] = self::runCommand($arguments, ['ARGUS_API_KEY' => 'test-api-key']);
            self::assertSame(0, $code, $output);
            self::assertStringContainsString('3 of 3 cold request(s) answered.', $output);
            self::assertStringContainsString('API key accepted (/v1/netintel/8.8.8.8 answered 200).', $output);
            self::assertMatchesRegularExpression('/\[ OK \] clock\s+This host is [0-9] s (ahead of|behind) the Argus server clock/', $output);
            self::assertStringContainsString('connectTimeoutMs = 300', $output);

            [$code, $output] = self::runCommand($arguments, ['ARGUS_API_KEY' => 'wrong-api-key']);
            self::assertSame(1, $code, $output);
            self::assertStringContainsString('API key rejected (HTTP 401). Check ARGUS_API_KEY.', $output);
            self::assertStringNotContainsString('wrong-api-key', $output);
        } finally {
            $server->stop();
        }
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment
     *
     * @return array{0: int, 1: string}
     */
    private static function runCommand(array $arguments, array $environment = []): array
    {
        $command = [PHP_BINARY];
        $ini = php_ini_loaded_file();
        if (is_string($ini) && $ini !== '') {
            $command[] = '-c';
            $command[] = $ini;
        }
        $command[] = dirname(__DIR__) . '/bin/argus-doctor';
        foreach ($arguments as $argument) {
            $command[] = $argument;
        }

        $inherited = getenv();
        foreach (array_keys($inherited) as $name) {
            if (strncmp((string) $name, 'ARGUS_', 6) === 0) {
                unset($inherited[$name]);
            }
        }

        $process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__),
            $environment + $inherited
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }
}
