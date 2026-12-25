<?php

declare(strict_types=1);

namespace Panoptid\Argus\Tests;

use Panoptid\Argus\CircuitBreaker\ApcuStateStore;
use Panoptid\Argus\CircuitBreaker\CircuitBreaker;
use Panoptid\Argus\CircuitBreaker\InMemoryStateStore;
use Panoptid\Argus\CircuitBreaker\NullStateStore;
use Panoptid\Argus\CircuitBreaker\Psr16StateStore;
use Panoptid\Argus\CircuitBreaker\StateStoreInterface;
use Panoptid\Argus\Exception\InvalidConfigException;
use Panoptid\Argus\Log\LoggerAdapter;
use Panoptid\Argus\Tests\Support\ArrayCache;
use Panoptid\Argus\Tests\Support\RecordingLogger;
use Panoptid\Argus\Tests\Support\TestCase;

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
            foreach ([$breaker->getFailuresKey(), $breaker->getOpenUntilKey(), $breaker->getMisconfigKey()] as $key) {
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
        $cache->items['argus.cb.x.fails'] = ['unexpected'];
        self::assertNull($store->get('argus.cb.x.fails'));
        $cache->items['argus.cb.x.fails'] = 'abc';
        self::assertNull($store->get('argus.cb.x.fails'));

        $store->delete('argus.cb.x.fails');
        self::assertSame([], $cache->items);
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
        $key = 'argus.cb.test.' . bin2hex(random_bytes(6));
        try {
            self::assertNull($store->get($key));
            $store->set($key, 3, 30);
            self::assertSame(3, $store->get($key));
            $store->delete($key);
            self::assertNull($store->get($key));

            $breaker = new CircuitBreaker($store, 'https://apcu-test.example.com/' . $key, 1, 30);
            try {
                self::assertTrue($breaker->recordFailure());
                self::assertTrue($breaker->isOpen());
            } finally {
                $breaker->reset();
            }
            self::assertFalse($breaker->isOpen());
        } finally {
            $store->delete($key);
        }
    }
}
