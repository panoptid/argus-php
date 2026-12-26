<?php

declare(strict_types=1);

namespace Panoptid\Argus\Tests;

use Panoptid\Argus\CircuitBreaker\ApcuStateStore;
use Panoptid\Argus\CircuitBreaker\AtomicStateStoreInterface;
use Panoptid\Argus\CircuitBreaker\CircuitBreaker;
use Panoptid\Argus\CircuitBreaker\InMemoryStateStore;
use Panoptid\Argus\CircuitBreaker\NullStateStore;
use Panoptid\Argus\CircuitBreaker\Psr16StateStore;
use Panoptid\Argus\CircuitBreaker\StateStoreInterface;
use Panoptid\Argus\Client;
use Panoptid\Argus\Config;
use Panoptid\Argus\Dto\Decision;
use Panoptid\Argus\Exception\InvalidConfigException;
use Panoptid\Argus\Log\LoggerAdapter;
use Panoptid\Argus\Tests\Support\ArrayCache;
use Panoptid\Argus\Tests\Support\FakeTransport;
use Panoptid\Argus\Tests\Support\RecordingLogger;
use Panoptid\Argus\Tests\Support\TestCase;
use Panoptid\Argus\Transport\Response;

final class CircuitBreakerTest extends TestCase
{
    private const URL = 'https://api.panoptid.online';

    private int $now = 1800000000;

    /**
     * @return callable(): int
     */
    private function clock(): callable
    {
        return function (): int {
            return $this->now;
        };
    }

    private function breaker(
        ?StateStoreInterface $store = null,
        int $threshold = 3,
        int $openSeconds = 15,
        ?RecordingLogger $logger = null,
        string $url = self::URL,
        string $apiKey = '',
        string $route = '',
        int $misconfigThreshold = 2
    ): CircuitBreaker {
        return new CircuitBreaker(
            $store ?? new InMemoryStateStore($this->clock()),
            $url,
            $threshold,
            $openSeconds,
            new LoggerAdapter($logger),
            $this->clock(),
            $apiKey,
            $route,
            $misconfigThreshold
        );
    }

    public function testOpensAfterTheThresholdOfConsecutiveFailures(): void
    {
        $logger = new RecordingLogger();
        $breaker = $this->breaker(null, 3, 15, $logger);

        self::assertFalse($breaker->isOpen());
        self::assertFalse($breaker->recordFailure());
        self::assertFalse($breaker->recordFailure());
        self::assertFalse($breaker->isOpen());
        self::assertSame([], $logger->records);

        self::assertTrue($breaker->recordFailure());
        self::assertTrue($breaker->isOpen());
        self::assertSame(15, $breaker->getRemainingOpenSeconds());
        self::assertCount(1, $logger->messages('warning'));
        self::assertStringContainsString('circuit breaker opened for 15 s after 3 consecutive failure(s)', $logger->all());
    }

    public function testASuccessResetsTheCounter(): void
    {
        $breaker = $this->breaker();

        $breaker->recordFailure();
        $breaker->recordFailure();
        $breaker->recordSuccess();
        $breaker->recordFailure();
        $breaker->recordFailure();

        self::assertFalse($breaker->isOpen());
    }

    public function testFailuresOlderThanTheWindowAreForgotten(): void
    {
        $breaker = $this->breaker();

        $breaker->recordFailure();
        $breaker->recordFailure();
        $this->now += CircuitBreaker::FAILURE_WINDOW_SECONDS + 1;
        $breaker->recordFailure();

        self::assertFalse($breaker->isOpen());
    }

    public function testClosesWhenTheOpenPeriodEndsAndReopensOnTheFirstFailure(): void
    {
        $breaker = $this->breaker();
        for ($i = 0; $i < 3; $i++) {
            $breaker->recordFailure();
        }
        self::assertTrue($breaker->isOpen());

        $this->now += 14;
        self::assertTrue($breaker->isOpen());
        self::assertSame(1, $breaker->getRemainingOpenSeconds());

        $this->now += 1;
        self::assertFalse($breaker->isOpen());
        self::assertSame(0, $breaker->getRemainingOpenSeconds());

        // Half-open: one failed probe is enough to open it again.
        self::assertTrue($breaker->recordFailure());
        self::assertTrue($breaker->isOpen());
    }

    public function testASuccessfulProbeClosesTheBreakerForGood(): void
    {
        $breaker = $this->breaker();
        for ($i = 0; $i < 3; $i++) {
            $breaker->recordFailure();
        }
        $this->now += 15;

        $breaker->recordSuccess();
        self::assertFalse($breaker->recordFailure());
        self::assertFalse($breaker->recordFailure());
        self::assertFalse($breaker->isOpen());
    }

    public function testOpenIsImmediateAndIsNeverShortened(): void
    {
        $breaker = $this->breaker();

        $breaker->open(60);
        self::assertTrue($breaker->isOpen());
        self::assertSame(60, $breaker->getRemainingOpenSeconds());

        $breaker->open(5);
        self::assertSame(60, $breaker->getRemainingOpenSeconds());

        $breaker->open(120);
        self::assertSame(120, $breaker->getRemainingOpenSeconds());

        $breaker->open(0);
        self::assertSame(120, $breaker->getRemainingOpenSeconds());
    }

    public function testResetClosesTheBreaker(): void
    {
        $breaker = $this->breaker();
        $breaker->open(60);

        $breaker->reset();

        self::assertFalse($breaker->isOpen());
        self::assertFalse($breaker->recordFailure());
    }

    public function testStateIsNamespacedByBaseUrl(): void
    {
        $store = new InMemoryStateStore($this->clock());
        $production = $this->breaker($store, 1);
        $staging = $this->breaker($store, 1, 15, null, 'https://argus-staging.example.com');
        $sameUrl = $this->breaker($store, 1);

        $production->recordFailure();

        self::assertTrue($production->isOpen());
        self::assertTrue($sameUrl->isOpen(), 'two clients of one endpoint share the state');
        self::assertFalse($staging->isOpen(), 'another endpoint is not affected');

        $namespace = substr(hash('sha256', self::URL . "\n"), 0, 24);
        self::assertSame($namespace, $production->getNamespace());
        self::assertSame('argus.cb.' . $namespace . '.fails', $production->getFailuresKey());
        self::assertSame('argus.cb.' . $namespace . '.open', $production->getOpenUntilKey());
        self::assertNotSame($production->getOpenUntilKey(), $staging->getOpenUntilKey());
    }

    public function testStateIsNamespacedByApiKey(): void
    {
        $store = new InMemoryStateStore($this->clock());
        $tenantA = $this->breaker($store, 1, 15, null, self::URL, 'key-a');
        $tenantB = $this->breaker($store, 1, 15, null, self::URL, 'key-b');
        $sameKey = $this->breaker($store, 1, 15, null, self::URL, 'key-a');

        $tenantA->open(60);

        self::assertTrue($sameKey->isOpen(), 'two clients of one key share the state');
        self::assertFalse($tenantB->isOpen(), 'a revoked key never opens the breaker of another key');
        self::assertNotSame($tenantA->getNamespace(), $tenantB->getNamespace());
    }

    public function testNamespaceMatchesTheGoAndDotNetSdks(): void
    {
        // Go and .NET: "argus:breaker:" + hex(sha256(baseURL + "\n" + apiKey)[:12]).
        $expected = substr(hash('sha256', self::URL . "\n" . 'ak_example'), 0, 24);

        self::assertSame($expected, CircuitBreaker::namespaceFor(self::URL, 'ak_example'));
        self::assertSame(24, strlen(CircuitBreaker::namespaceFor(self::URL, 'ak_example')));
        self::assertSame($expected, $this->breaker(null, 3, 15, null, self::URL, 'ak_example')->getNamespace());
        self::assertStringNotContainsString('ak_example', $this->breaker(null, 3, 15, null, self::URL, 'ak_example')->getOpenUntilKey());
    }

    public function testOpenPeriodIsCappedAtAnHour(): void
    {
        $breaker = $this->breaker();

        $breaker->open(86400);

        self::assertSame(CircuitBreaker::MAX_OPEN_SECONDS, $breaker->getRemainingOpenSeconds());
    }

    public function testAnOpenUntilFarInTheFutureIsTrustedForAnHourAtMost(): void
    {
        $store = new InMemoryStateStore($this->clock());
        $breaker = $this->breaker($store);
        // A corrupt or hostile shared cache entry, or a clock that jumped back.
        $store->set($breaker->getOpenUntilKey(), $this->now + 30 * 86400, 30 * 86400);

        self::assertTrue($breaker->isOpen());
        self::assertSame(CircuitBreaker::MAX_OPEN_SECONDS, $breaker->getRemainingOpenSeconds());
        self::assertSame($this->now + CircuitBreaker::MAX_OPEN_SECONDS, $store->get($breaker->getOpenUntilKey()));

        $this->now += CircuitBreaker::MAX_OPEN_SECONDS + 1;
        self::assertFalse($breaker->isOpen());
    }

    public function testKeysAreLegalForEveryCacheBackend(): void
    {
        $routes = ['', CircuitBreaker::ROUTE_EVALUATE, CircuitBreaker::ROUTE_EVENTS, CircuitBreaker::ROUTE_NETINTEL, 'bad:route/with@reserved{}()\\chars'];

        foreach ($routes as $route) {
            $breaker = $this->breaker(null, 3, 15, null, self::URL, 'ak_example', $route);
            foreach ([$breaker->getFailuresKey(), $breaker->getOpenUntilKey(), $breaker->getMisconfigKey(), $breaker->getProbeKey()] as $key) {
                // PSR-16 guarantees only A-Z, a-z, 0-9, "_" and "." in keys of up to 64 characters,
                // and strictly forbids {}()/\@:.
                self::assertMatchesRegularExpression('/\A[A-Za-z0-9_.]{1,64}\z/', $key);
                self::assertFalse(strpbrk($key, '{}()/\\@:'), 'PSR-16 reserved character in key: ' . $key);
            }
        }
    }

    public function testRouteKeysAreDotSeparatedDistinctAndWorkWithStrictPsr16Store(): void
    {
        $cache = new ArrayCache();
        $cache->strictKeys = true;
        $store = new Psr16StateStore($cache);

        $evaluate = $this->breaker($store, 2, 15, null, self::URL, 'ak_example', CircuitBreaker::ROUTE_EVALUATE);
        $events = $this->breaker($store, 2, 15, null, self::URL, 'ak_example', CircuitBreaker::ROUTE_EVENTS);
        $netIntel = $this->breaker($store, 2, 15, null, self::URL, 'ak_example', CircuitBreaker::ROUTE_NETINTEL);

        $ns = CircuitBreaker::namespaceFor(self::URL, 'ak_example');
        self::assertSame('argus.cb.' . $ns . '.evaluate.fails', $evaluate->getFailuresKey());
        self::assertSame('argus.cb.' . $ns . '.evaluate.open', $evaluate->getOpenUntilKey());
        self::assertSame('argus.cb.' . $ns . '.evaluate.misconfig', $evaluate->getMisconfigKey());
        self::assertSame('argus.cb.' . $ns . '.evaluate.probe', $evaluate->getProbeKey());
        self::assertSame('argus.cb.' . $ns . '.events.open', $events->getOpenUntilKey());
        self::assertSame('argus.cb.' . $ns . '.netintel.open', $netIntel->getOpenUntilKey());
        self::assertSame('evaluate', $evaluate->getRoute());

        // Exercise failures, misconfigs, successes, and resets on all routes against the strict store.
        self::assertFalse($events->recordFailure());
        self::assertTrue($events->recordFailure());
        self::assertTrue($events->isOpen());
        self::assertFalse($evaluate->isOpen(), 'events failure must not open evaluate breaker');
        self::assertFalse($netIntel->isOpen(), 'events failure must not open netintel breaker');

        self::assertFalse($netIntel->recordMisconfiguration(60));
        self::assertTrue($netIntel->recordMisconfiguration(60));
        self::assertTrue($netIntel->isOpen());
        self::assertFalse($evaluate->isOpen(), 'netintel misconfig must not open evaluate breaker');

        // A failure on evaluate followed by success on events must not reset evaluate's streak.
        self::assertFalse($evaluate->recordFailure());
        $events->recordSuccess();
        self::assertTrue($evaluate->recordFailure(), 'events success must not reset evaluate failure streak');
        self::assertTrue($evaluate->isOpen());

        $evaluate->reset();
        $events->reset();
        $netIntel->reset();

        self::assertSame([], $cache->rejectedKeys, 'strict PSR-16 cache must accept every generated key');
        self::assertNotSame([], $cache->keys);
        foreach ($cache->keys as $key) {
            self::assertMatchesRegularExpression('/\A[A-Za-z0-9_.]{1,64}\z/', $key);
            self::assertFalse(strpbrk($key, '{}()/\\@:'));
        }
    }

    public function testRecordMisconfigurationRequiresConsecutiveThresholdAndReopensOnHalfOpenProbe(): void
    {
        $breaker = $this->breaker(null, 5, 15, null, self::URL, '', CircuitBreaker::ROUTE_EVALUATE, 2);

        self::assertFalse($breaker->recordMisconfiguration(60));
        self::assertFalse($breaker->isOpen());

        // A healthy response resets the misconfiguration counter.
        $breaker->recordSuccess();
        self::assertFalse($breaker->recordMisconfiguration(60));
        self::assertFalse($breaker->isOpen());

        // Second consecutive misconfiguration opens the breaker.
        self::assertTrue($breaker->recordMisconfiguration(60));
        self::assertTrue($breaker->isOpen());
        self::assertSame(60, $breaker->getRemainingOpenSeconds());

        // After the open period ends, a single misconfiguration probe reopens it immediately.
        $this->now += 60;
        self::assertFalse($breaker->isOpen());
        self::assertTrue($breaker->recordMisconfiguration(60));
        self::assertTrue($breaker->isOpen());

        // A successful probe clears the misconfiguration streak for good.
        $this->now += 60;
        $breaker->recordSuccess();
        self::assertFalse($breaker->recordMisconfiguration(60));
        self::assertFalse($breaker->isOpen());

        // Failures older than the window are forgotten.
        $this->now += CircuitBreaker::FAILURE_WINDOW_SECONDS + 1;
        self::assertFalse($breaker->recordMisconfiguration(60));
        self::assertFalse($breaker->isOpen());
    }

    public function testRecordMisconfigurationWithThresholdOneOpensImmediately(): void
    {
        $breaker = $this->breaker(null, 5, 15, null, self::URL, '', CircuitBreaker::ROUTE_EVALUATE, 1);

        self::assertTrue($breaker->recordMisconfiguration(45));
        self::assertTrue($breaker->isOpen());
        self::assertSame(45, $breaker->getRemainingOpenSeconds());
    }

    public function testRecordMisconfigurationWithNullStoreReturnsFalse(): void
    {
        $breaker = $this->breaker(new NullStateStore(), 1, 15, null, self::URL, '', CircuitBreaker::ROUTE_EVALUATE, 1);

        self::assertFalse($breaker->recordMisconfiguration(60));
        self::assertFalse($breaker->isOpen());
    }

    public function testThresholdOfOneOpensOnTheFirstFailure(): void
    {
        $breaker = $this->breaker(null, 1);

        self::assertTrue($breaker->recordFailure());
        self::assertTrue($breaker->isOpen());
    }

    public function testNullStoreNeverOpens(): void
    {
        $breaker = $this->breaker(new NullStateStore(), 1);

        $breaker->recordFailure();
        $breaker->open(60);

        self::assertFalse($breaker->isOpen());
        self::assertSame(0, $breaker->getRemainingOpenSeconds());
    }

    public function testAThrowingStoreIsTreatedAsClosed(): void
    {
        $store = new class implements StateStoreInterface {
            public function get(string $key): ?int
            {
                throw new \RuntimeException('redis is down');
            }

            public function set(string $key, int $value, int $ttlSeconds): void
            {
                throw new \RuntimeException('redis is down');
            }

            public function delete(string $key): void
            {
                throw new \RuntimeException('redis is down');
            }
        };
        $breaker = $this->breaker($store, 1);

        self::assertFalse($breaker->recordFailure());
        self::assertFalse($breaker->recordMisconfiguration(60));
        $breaker->recordSuccess();
        $breaker->open(30);
        $breaker->reset();
        self::assertFalse($breaker->isOpen());
        self::assertTrue($breaker->allowRequest());
        self::assertSame(0, $breaker->getRemainingOpenSeconds());
    }

    public function testInMemoryStoreExpiresEntries(): void
    {
        $store = new InMemoryStateStore($this->clock());

        self::assertNull($store->get('k'));
        $store->set('k', 7, 10);
        self::assertSame(7, $store->get('k'));
        $this->now += 9;
        self::assertSame(7, $store->get('k'));
        $this->now += 1;
        self::assertNull($store->get('k'));

        $store->set('k', 1, 0);
        self::assertSame(1, $store->get('k'), 'a ttl below one second is raised to one second');
        $store->delete('k');
        self::assertNull($store->get('k'));
    }

    public function testPsr16StoreWorksWithAnyCompatibleCache(): void
    {
        $cache = new ArrayCache();
        $store = new Psr16StateStore($cache);

        self::assertNull($store->get('argus.cb.x.fails'));
        $store->set('argus.cb.x.fails', 4, 60);
        self::assertSame(4, $store->get('argus.cb.x.fails'));

        // Some backends hand integers back as strings.
        $cache->items['argus.cb.x.fails'] = '5';
        self::assertSame(5, $store->get('argus.cb.x.fails'));
        $cache->items['argus.cb.x.fails'] = -100;
        self::assertSame(0, $store->get('argus.cb.x.fails'), 'corrupt negative ints are clamped to zero');
        $cache->items['argus.cb.x.fails'] = '-5';
        self::assertNull($store->get('argus.cb.x.fails'), 'negative numeric strings are rejected');
        $cache->items['argus.cb.x.fails'] = PHP_INT_MAX;
        self::assertSame(PHP_INT_MAX, $store->get('argus.cb.x.fails'));
        $cache->items['argus.cb.x.fails'] = ['unexpected'];
        self::assertNull($store->get('argus.cb.x.fails'));
        $cache->items['argus.cb.x.fails'] = 'abc';
        self::assertNull($store->get('argus.cb.x.fails'));

        $store->delete('argus.cb.x.fails');
        self::assertSame([], $cache->items);
    }

    public function testCorruptNegativeAndMaxCountsAreClampedForFailuresAndMisconfigOnInMemoryStore(): void
    {
        $store = new InMemoryStateStore($this->clock());
        $logger = new RecordingLogger();
        $breaker = $this->breaker($store, 2, 15, $logger, self::URL, '', CircuitBreaker::ROUTE_EVALUATE, 2);

        // Negative failure count injected directly into store must not suppress opening.
        $store->set($breaker->getFailuresKey(), -100, 60);
        self::assertFalse($breaker->recordFailure());
        self::assertTrue($breaker->recordFailure());
        self::assertTrue($breaker->isOpen());
        $breaker->reset();

        // PHP_INT_MAX failure count must not overflow to float or raise TypeError.
        $store->set($breaker->getFailuresKey(), PHP_INT_MAX, 60);
        self::assertTrue($breaker->recordFailure());
        self::assertTrue($breaker->isOpen());
        self::assertStringContainsString((string) CircuitBreaker::MAX_FAILURE_COUNT, $logger->all());
        $breaker->reset();

        // Negative misconfig count must not suppress opening.
        $store->set($breaker->getMisconfigKey(), -100, 60);
        self::assertFalse($breaker->recordMisconfiguration(60));
        self::assertTrue($breaker->recordMisconfiguration(60));
        self::assertTrue($breaker->isOpen());
        $breaker->reset();

        // PHP_INT_MAX misconfig count must not overflow to float or raise TypeError.
        $store->set($breaker->getMisconfigKey(), PHP_INT_MAX, 60);
        self::assertTrue($breaker->recordMisconfiguration(60));
        self::assertTrue($breaker->isOpen());
        $breaker->reset();

        // Negative openUntil is treated as closed without underflow.
        $store->set($breaker->getOpenUntilKey(), -100, 60);
        self::assertFalse($breaker->isOpen());
        self::assertTrue($breaker->allowRequest());
        self::assertSame(0, $breaker->getRemainingOpenSeconds());
    }

    public function testCorruptNegativeAndMaxCountsAreClampedOnStrictPsr16Store(): void
    {
        $cache = new ArrayCache();
        $cache->strictKeys = true;
        $store = new Psr16StateStore($cache);
        $breaker = $this->breaker($store, 2, 15, null, self::URL, 'ak_example', CircuitBreaker::ROUTE_EVALUATE, 2);

        foreach ([-100, '-5'] as $corrupt) {
            $cache->items[$breaker->getFailuresKey()] = $corrupt;
            self::assertFalse($breaker->recordFailure());
            self::assertTrue($breaker->recordFailure());
            self::assertTrue($breaker->isOpen());
            $breaker->reset();

            $cache->items[$breaker->getMisconfigKey()] = $corrupt;
            self::assertFalse($breaker->recordMisconfiguration(60));
            self::assertTrue($breaker->recordMisconfiguration(60));
            self::assertTrue($breaker->isOpen());
            $breaker->reset();
        }

        $cache->items[$breaker->getFailuresKey()] = PHP_INT_MAX;
        self::assertTrue($breaker->recordFailure());
        self::assertTrue($breaker->isOpen());
        $breaker->reset();

        $cache->items[$breaker->getMisconfigKey()] = PHP_INT_MAX;
        self::assertTrue($breaker->recordMisconfiguration(60));
        self::assertTrue($breaker->isOpen());
        $breaker->reset();

        self::assertSame([], $cache->rejectedKeys);
    }

    public function testInFlightRecordSuccessDoesNotClearAnActiveOpenWindow(): void
    {
        foreach ([new InMemoryStateStore($this->clock()), new FakeAtomicStateStore($this->clock())] as $store) {
            $breaker = $this->breaker($store, 3, 15, null, self::URL, '', CircuitBreaker::ROUTE_EVALUATE, 2);
            $breaker->open(60);
            self::assertTrue($breaker->isOpen());
            self::assertFalse($breaker->allowRequest());

            // In-flight success arrives while the breaker is actively open (openUntil > now).
            $this->now += 10;
            $breaker->recordSuccess();

            self::assertTrue($breaker->isOpen(), 'active open window must survive an in-flight recordSuccess()');
            self::assertFalse($breaker->allowRequest());
            self::assertSame(50, $breaker->getRemainingOpenSeconds());

            // Half-open state stays armed: once the 60s window expires, one failure reopens immediately.
            $this->now += 50;
            self::assertFalse($breaker->isOpen());
            self::assertTrue($breaker->recordFailure(), 'in-flight recordSuccess() must not clear half-open failure count');
            self::assertTrue($breaker->isOpen());

            // Once half-open is reached again, a real probe success closes the breaker for good.
            $this->now += 15;
            self::assertTrue($breaker->allowRequest());
            $breaker->recordSuccess();
            self::assertFalse($breaker->isOpen());
            self::assertFalse($breaker->recordFailure());
            self::assertFalse($breaker->recordFailure());
            self::assertFalse($breaker->isOpen());
            $breaker->reset();

            // Same protection for a misconfiguration open window: in-flight recordSuccess()
            // must not clear .open or the half-open .misconfig count.
            self::assertFalse($breaker->recordMisconfiguration(60));
            self::assertTrue($breaker->recordMisconfiguration(60));
            $this->now += 10;
            $breaker->recordSuccess();
            self::assertTrue($breaker->isOpen());
            self::assertSame(50, $breaker->getRemainingOpenSeconds());
            $this->now += 50;
            self::assertTrue($breaker->recordMisconfiguration(60));
            self::assertTrue($breaker->isOpen());

            $this->now = 1800000000;
        }
    }

    public function testAtomicStoreOpenNeverShortensLongerWindowAndPreservesFailuresTtl(): void
    {
        $store = new FakeAtomicStateStore($this->clock());
        $breaker = $this->breaker($store, 3, 15, null, self::URL, 'ak_example', CircuitBreaker::ROUTE_EVALUATE, 2);

        $breaker->open(60);
        self::assertSame(60, $breaker->getRemainingOpenSeconds());
        $failsExpiryAfter60 = $store->expiresAt($breaker->getFailuresKey());

        // Concurrent shorter open(15) must never shorten open(60) or its half-open .fails TTL.
        $breaker->open(15);
        self::assertSame(60, $breaker->getRemainingOpenSeconds());
        self::assertSame($this->now + 60, $store->get($breaker->getOpenUntilKey()));
        self::assertSame($failsExpiryAfter60, $store->expiresAt($breaker->getFailuresKey()));

        // A longer open(120) extends the window monotonically.
        $breaker->open(120);
        self::assertSame(120, $breaker->getRemainingOpenSeconds());
        self::assertSame($this->now + 120, $store->get($breaker->getOpenUntilKey()));

        // Another shorter open(15) still cannot shorten open(120).
        $breaker->open(15);
        self::assertSame(120, $breaker->getRemainingOpenSeconds());
        self::assertGreaterThan(0, $store->setIntMaxCalls);
    }

    public function testAtomicStoreHalfOpenGrantsSingleWinnerProbeLease(): void
    {
        $store = new FakeAtomicStateStore($this->clock());
        $breaker = $this->breaker($store, 2, 15, null, self::URL, 'ak_example', CircuitBreaker::ROUTE_EVALUATE, 2);

        // Closed state allows every request without touching the probe lease.
        self::assertTrue($breaker->allowRequest());
        self::assertTrue($breaker->allowRequest());
        self::assertSame(0, $store->probeLeaseCalls);

        $breaker->open(15);
        self::assertTrue($breaker->isOpen());
        self::assertFalse($breaker->allowRequest());
        self::assertSame(0, $store->probeLeaseCalls, 'active open window rejects without acquiring probe lease');

        // Enter half-open: isOpen() is read-only and does not steal the probe lease.
        $this->now += 15;
        self::assertFalse($breaker->isOpen());
        self::assertSame(0, $store->probeLeaseCalls);

        // Only the first worker wins the probe lease; concurrent workers fail open.
        self::assertTrue($breaker->allowRequest());
        self::assertFalse($breaker->allowRequest());
        self::assertFalse($breaker->allowRequest());
        self::assertSame(3, $store->probeLeaseCalls);
        self::assertSame($breaker->getProbeKey(), $store->lastProbeKey);
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_.]{1,64}\z/', (string) $store->lastProbeKey);
        self::assertFalse(strpbrk((string) $store->lastProbeKey, '{}()/\\@:'));

        // A failed probe reopens the breaker and clears the probe lease for the next half-open turn.
        self::assertTrue($breaker->recordFailure());
        self::assertTrue($breaker->isOpen());
        self::assertNull($store->get($breaker->getProbeKey()));

        // Next half-open window grants a fresh single-winner lease.
        $this->now += 15;
        self::assertTrue($breaker->allowRequest());
        self::assertFalse($breaker->allowRequest());

        // If the probing worker crashes, lease expiry lets another worker probe.
        $this->now += CircuitBreaker::PROBE_LEASE_SECONDS;
        self::assertTrue($breaker->allowRequest());
        self::assertFalse($breaker->allowRequest());

        // A successful probe closes the breaker so all subsequent workers proceed freely.
        $breaker->recordSuccess();
        $probeCallsBefore = $store->probeLeaseCalls;
        self::assertTrue($breaker->allowRequest());
        self::assertTrue($breaker->allowRequest());
        self::assertSame($probeCallsBefore, $store->probeLeaseCalls);
    }

    public function testAtomicStoreIncrementsAndClampsFailsAndMisconfig(): void
    {
        $store = new FakeAtomicStateStore($this->clock());
        $breaker = $this->breaker($store, 3, 15, null, self::URL, 'ak_example', CircuitBreaker::ROUTE_EVALUATE, 2);

        // Normal atomic increments for .fails.
        self::assertFalse($breaker->recordFailure());
        self::assertFalse($breaker->recordFailure());
        self::assertTrue($breaker->recordFailure());
        self::assertTrue($breaker->isOpen());
        self::assertSame(3, $store->incrementCalls);
        $breaker->reset();

        // Normal atomic increments for .misconfig.
        self::assertFalse($breaker->recordMisconfiguration(60));
        self::assertTrue($breaker->recordMisconfiguration(60));
        self::assertTrue($breaker->isOpen());
        self::assertSame(5, $store->incrementCalls);
        $breaker->reset();

        // Corrupt negative and PHP_INT_MAX values on atomic store for both .fails and .misconfig.
        $store->setRaw($breaker->getFailuresKey(), -100, 60);
        self::assertFalse($breaker->recordFailure());
        self::assertFalse($breaker->recordFailure());
        self::assertTrue($breaker->recordFailure());
        $breaker->reset();

        $store->setRaw($breaker->getFailuresKey(), PHP_INT_MAX, 60);
        self::assertTrue($breaker->recordFailure());
        self::assertTrue($breaker->isOpen());
        $breaker->reset();

        $store->setRaw($breaker->getMisconfigKey(), -100, 60);
        self::assertFalse($breaker->recordMisconfiguration(60));
        self::assertTrue($breaker->recordMisconfiguration(60));
        $breaker->reset();

        $store->setRaw($breaker->getMisconfigKey(), PHP_INT_MAX, 60);
        self::assertTrue($breaker->recordMisconfiguration(60));
        self::assertTrue($breaker->isOpen());
        $breaker->reset();

        // Store returning null from increment() fails open without opening the breaker.
        $store->failIncrement = true;
        self::assertFalse($breaker->recordFailure());
        self::assertFalse($breaker->recordMisconfiguration(60));
        self::assertFalse($breaker->isOpen());
    }

    public function testClientEnforcesSingleHalfOpenProbeWithAtomicStore(): void
    {
        $store = new FakeAtomicStateStore();
        $transport = new FakeTransport();
        $client = new Client(
            new Config('arg_test_0123456789abcdef', 'argus-php-golden-test-secret', ['breakerFailureThreshold' => 2]),
            $transport,
            $store
        );

        // Seed evaluate breaker into half-open state (open window ended 1 second ago).
        $evalBreaker = $client->getCircuitBreaker(CircuitBreaker::ROUTE_EVALUATE);
        $store->set($evalBreaker->getOpenUntilKey(), time() - 1, 60);
        $store->set($evalBreaker->getFailuresKey(), 1, 60);

        $concurrentDecision = null;
        $transport->queue(
            static function () use ($client, &$concurrentDecision): Response {
                // While probe #1 is in flight, concurrent worker #2 must fail open without hitting transport.
                $concurrentDecision = $client->evaluateOtpSend(['ip' => '203.0.113.7']);

                return FakeTransport::decision();
            },
            FakeTransport::decision()
        );

        $probeDecision = $client->evaluateOtpSend(['ip' => '203.0.113.7']);
        self::assertFalse($probeDecision->isFailOpen());
        self::assertInstanceOf(Decision::class, $concurrentDecision);
        self::assertTrue($concurrentDecision->isFailOpen());
        self::assertSame(Decision::REASON_BREAKER_OPEN, $concurrentDecision->getFailOpenReason());

        // After the probe succeeded, the breaker is closed and subsequent traffic proceeds normally.
        $afterClose = $client->evaluateOtpSend(['ip' => '203.0.113.7']);
        self::assertFalse($afterClose->isFailOpen());
        self::assertSame(2, $transport->count());
    }

    public function testPsr16StoreSwallowsCacheFailures(): void
    {
        $cache = new ArrayCache();
        $store = new Psr16StateStore($cache);
        $cache->broken = true;

        $store->set('k', 1, 10);
        $store->delete('k');
        self::assertNull($store->get('k'));

        $breaker = $this->breaker($store, 1);
        self::assertFalse($breaker->recordFailure());
        self::assertFalse($breaker->isOpen());
    }

    public function testPsr16StoreRejectsAnObjectThatIsNotACache(): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('set()');

        new Psr16StateStore(new class {
            /**
             * @return null
             */
            public function get(string $key)
            {
                return null;
            }
        });
    }

    public function testBreakerSharedThroughAPsr16Cache(): void
    {
        $cache = new ArrayCache();
        $first = $this->breaker(new Psr16StateStore($cache), 2);
        $second = $this->breaker(new Psr16StateStore($cache), 2);

        $first->recordFailure();
        $second->recordFailure();

        self::assertTrue($first->isOpen());
        self::assertTrue($second->isOpen());
        self::assertSame([$first->getFailuresKey(), $first->getOpenUntilKey()], array_keys($cache->items));
    }

    public function testApcuStore(): void
    {
        if (!ApcuStateStore::isAvailable()) {
            self::markTestSkipped('APCu is not enabled for the command line (apc.enable_cli=1).');
        }

        $store = new ApcuStateStore();
        self::assertInstanceOf(AtomicStateStoreInterface::class, $store);

        $prefix = 'argus.cb.test.' . bin2hex(random_bytes(6));
        $key = $prefix . '.basic';
        $incKey = $prefix . '.inc';
        $maxKey = $prefix . '.max';
        $probeKey = $prefix . '.probe';
        $breaker = $this->breaker(
            $store,
            2,
            15,
            null,
            'https://apcu-test.example.com/' . $prefix,
            'ak_test',
            CircuitBreaker::ROUTE_EVALUATE,
            2
        );

        try {
            // Basic get/set/delete and negative clamping.
            self::assertNull($store->get($key));
            $store->set($key, 3, 30);
            self::assertSame(3, $store->get($key));
            apcu_store($key, -100, 30);
            self::assertSame(0, $store->get($key), 'negative int is clamped to zero');
            apcu_store($key, '-5', 30);
            self::assertNull($store->get($key), 'negative numeric string is rejected');
            apcu_store($key, '42', 30);
            self::assertSame(42, $store->get($key));
            $store->delete($key);
            self::assertNull($store->get($key));

            // Atomic increment, corrupt value recovery, and PHP_INT_MAX ceiling clamp.
            self::assertSame(1, $store->increment($incKey, 30, CircuitBreaker::MAX_FAILURE_COUNT));
            self::assertSame(2, $store->increment($incKey, 30, CircuitBreaker::MAX_FAILURE_COUNT));
            apcu_store($incKey, -100, 30);
            self::assertSame(1, $store->increment($incKey, 30, CircuitBreaker::MAX_FAILURE_COUNT));
            apcu_store($incKey, '-5', 30);
            self::assertSame(1, $store->increment($incKey, 30, CircuitBreaker::MAX_FAILURE_COUNT));
            apcu_store($incKey, PHP_INT_MAX, 30);
            self::assertSame(
                CircuitBreaker::MAX_FAILURE_COUNT,
                $store->increment($incKey, 30, CircuitBreaker::MAX_FAILURE_COUNT)
            );
            self::assertSame(CircuitBreaker::MAX_FAILURE_COUNT, $store->get($incKey));

            // Atomic monotonic setIntMax never shortens an existing larger value.
            $store->setIntMax($maxKey, 1800000060, 60);
            self::assertSame(1800000060, $store->get($maxKey));
            $store->setIntMax($maxKey, 1800000015, 15);
            self::assertSame(1800000060, $store->get($maxKey));
            $store->setIntMax($maxKey, 1800000120, 120);
            self::assertSame(1800000120, $store->get($maxKey));

            // Atomic single-winner probe lease.
            self::assertTrue($store->acquireProbeLease($probeKey, 30));
            self::assertFalse($store->acquireProbeLease($probeKey, 30));
            $store->delete($probeKey);
            self::assertTrue($store->acquireProbeLease($probeKey, 30));

            // Full CircuitBreaker lifecycle on ApcuStateStore.
            $breaker->open(60);
            self::assertTrue($breaker->isOpen());
            self::assertSame(60, $breaker->getRemainingOpenSeconds());
            $breaker->open(15);
            self::assertSame(60, $breaker->getRemainingOpenSeconds(), 'open(15) must never shorten open(60)');

            $this->now += 10;
            $breaker->recordSuccess();
            self::assertTrue($breaker->isOpen(), 'in-flight recordSuccess() while open must not clear open window');
            self::assertSame(50, $breaker->getRemainingOpenSeconds());

            // Enter half-open: single probe lease winner.
            $this->now += 50;
            self::assertFalse($breaker->isOpen());
            self::assertTrue($breaker->allowRequest());
            self::assertFalse($breaker->allowRequest());
            $breaker->recordSuccess();
            self::assertTrue($breaker->allowRequest());
            self::assertTrue($breaker->allowRequest());

            // Corrupt PHP_INT_MAX and negative counters on APCu for .fails and .misconfig.
            apcu_store($breaker->getFailuresKey(), PHP_INT_MAX, 30);
            self::assertTrue($breaker->recordFailure());
            self::assertTrue($breaker->isOpen());
            $breaker->reset();

            apcu_store($breaker->getMisconfigKey(), -100, 30);
            self::assertFalse($breaker->recordMisconfiguration(60));
            self::assertTrue($breaker->recordMisconfiguration(60));
            self::assertTrue($breaker->isOpen());
            $breaker->reset();
            self::assertFalse($breaker->isOpen());
        } finally {
            $breaker->reset();
            $store->delete($key);
            $store->delete($incKey);
            $store->delete($maxKey);
            $store->delete($probeKey);
        }
    }
}

/**
 * Deterministic in-memory AtomicStateStoreInterface test double with injectable clock.
 */
final class FakeAtomicStateStore implements AtomicStateStoreInterface
{
    public int $incrementCalls = 0;

    public int $setIntMaxCalls = 0;

    public int $probeLeaseCalls = 0;

    public ?string $lastProbeKey = null;

    public bool $failIncrement = false;

    /**
     * @var array<string, array{0: mixed, 1: int}> key => [rawValue, expiresAt]
     */
    private array $items = [];

    /**
     * @var callable|null
     */
    private $clock;

    /**
     * @param callable|null $clock
     */
    public function __construct(?callable $clock = null)
    {
        $this->clock = $clock;
    }

    /**
     * Injects a raw (possibly negative or non-int) value for corruption tests.
     *
     * @param mixed $value
     */
    public function setRaw(string $key, $value, int $ttlSeconds): void
    {
        $this->items[$key] = [$value, $this->now() + max(1, $ttlSeconds)];
    }

    public function expiresAt(string $key): ?int
    {
        return isset($this->items[$key]) ? $this->items[$key][1] : null;
    }

    public function get(string $key): ?int
    {
        $raw = $this->readLive($key);
        if ($raw === null) {
            return null;
        }
        if (is_int($raw)) {
            return max(0, $raw);
        }

        return is_string($raw) && preg_match('/\A[0-9]{1,18}\z/', $raw) === 1 ? (int) $raw : null;
    }

    public function set(string $key, int $value, int $ttlSeconds): void
    {
        $this->items[$key] = [$value, $this->now() + max(1, $ttlSeconds)];
    }

    public function delete(string $key): void
    {
        unset($this->items[$key]);
    }

    public function increment(string $key, int $ttlSeconds, int $maxValue): ?int
    {
        $this->incrementCalls++;
        if ($this->failIncrement) {
            return null;
        }
        $ceiling = max(1, $maxValue);
        $raw = $this->readLive($key);
        if ($raw === null) {
            $this->items[$key] = [1, $this->now() + max(1, $ttlSeconds)];

            return 1;
        }
        if (is_int($raw)) {
            $current = max(0, $raw);
        } elseif (is_string($raw) && preg_match('/\A[0-9]{1,18}\z/', $raw) === 1) {
            $current = (int) $raw;
        } else {
            $current = 0;
        }
        $next = $current >= $ceiling ? $ceiling : $current + 1;
        $this->items[$key] = [$next, $this->items[$key][1]];

        return $next;
    }

    public function setIntMax(string $key, int $value, int $ttlSeconds): void
    {
        $this->setIntMaxCalls++;
        $target = max(0, $value);
        $raw = $this->readLive($key);
        if ($raw === null) {
            $this->items[$key] = [$target, $this->now() + max(1, $ttlSeconds)];

            return;
        }
        $current = is_int($raw)
            ? $raw
            : (is_string($raw) && preg_match('/\A[0-9]{1,18}\z/', $raw) === 1 ? (int) $raw : 0);
        if ($current < $target) {
            $this->items[$key] = [$target, $this->items[$key][1]];
        }
    }

    public function acquireProbeLease(string $key, int $ttlSeconds): bool
    {
        $this->probeLeaseCalls++;
        $this->lastProbeKey = $key;
        if ($this->readLive($key) !== null) {
            return false;
        }
        $this->items[$key] = [1, $this->now() + max(1, $ttlSeconds)];

        return true;
    }

    /**
     * @return mixed
     */
    private function readLive(string $key)
    {
        if (!isset($this->items[$key])) {
            return null;
        }
        [$value, $expiresAt] = $this->items[$key];
        if ($expiresAt <= $this->now()) {
            unset($this->items[$key]);

            return null;
        }

        return $value;
    }

    private function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }
}
