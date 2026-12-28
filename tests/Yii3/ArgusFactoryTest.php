<?php

declare(strict_types=1);

namespace Panoptid\Argus\Tests\Yii3;

use Panoptid\Argus\CircuitBreaker\InMemoryStateStore;
use Panoptid\Argus\Client;
use Panoptid\Argus\Exception\InvalidConfigException;
use Panoptid\Argus\Phone\PhoneNormalizerInterface;
use Panoptid\Argus\Tests\Support\ArrayCache;
use Panoptid\Argus\Tests\Support\FakeTransport;
use Panoptid\Argus\Tests\Support\RecordingLogger;
use Panoptid\Argus\Tests\Support\TestCase;
use Panoptid\Argus\Transport\Response;
use Panoptid\Argus\Yii3\ArgusFactory;
use Psr\Container\ContainerInterface;

/**
 * The Yii3 integration is a PSR-11 factory plus two yiisoft/config files. These tests
 * drive it exactly the way yiisoft/config and yiisoft/di do, without requiring either.
 */
final class ArgusFactoryTest extends TestCase
{
    private const KEY = 'arg_test_0123456789abcdef';
    private const SECRET = 'argus-php-golden-test-secret';

    /**
     * @var list<string>
     */
    private array $environment = [];

    protected function tearDown(): void
    {
        foreach ($this->environment as $name) {
            putenv($name);
        }
        $this->environment = [];

        parent::tearDown();
    }

    private function env(string $name, string $value): void
    {
        putenv($name . '=' . $value);
        $this->environment[] = $name;
    }

    /**
     * @param array<string, object> $services
     */
    private static function container(array $services): ContainerInterface
    {
        return new class($services) implements ContainerInterface {
            /**
             * @var array<string, object>
             */
            private array $services;

            /**
             * @var list<string>
             */
            public array $requested = [];

            /**
             * @param array<string, object> $services
             */
            public function __construct(array $services)
            {
                $this->services = $services;
            }

            /**
             * @param string $id
             *
             * @return object
             */
            public function get($id)
            {
                $this->requested[] = (string) $id;
                if (!isset($this->services[$id])) {
                    throw new \RuntimeException('No definition for ' . $id);
                }

                return $this->services[$id];
            }

            /**
             * @param string $id
             */
            public function has($id): bool
            {
                return isset($this->services[$id]);
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function loadParams(): array
    {
        return require dirname(__DIR__, 2) . '/config/params.php';
    }

    /**
     * Loads config/di.php the way yiisoft/config does: with $params in scope.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private static function loadDefinitions(array $params): array
    {
        return require dirname(__DIR__, 2) . '/config/di.php';
    }

    public function testParamsFileDeclaresEveryOptionUnderThePackageKey(): void
    {
        $params = self::loadParams();

        self::assertSame([ArgusFactory::PARAMS_KEY], array_keys($params));
        self::assertSame('panoptid/argus-php', ArgusFactory::PARAMS_KEY);

        $group = $params[ArgusFactory::PARAMS_KEY];
        $client = ArgusFactory::create(['apiKey' => self::KEY, 'hmacSecret' => self::SECRET]);
        $options = array_keys($client->getConfig()->toArray());
        $declared = array_keys($group);
        sort($options);
        sort($declared);
        $expected = array_merge($options, ['cache', 'logger', 'strictConfig']);
        sort($expected);
        self::assertSame($expected, $declared);

        self::assertSame('Psr\SimpleCache\CacheInterface', $group['cache']);
        self::assertSame('Psr\Log\LoggerInterface', $group['logger']);
        self::assertFalse($group['strictConfig']);
        foreach ($options as $option) {
            self::assertNull($group[$option], $option . ' defaults to "environment, then SDK default"');
        }
    }

    public function testComposerDeclaresTheConfigPlugin(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true);

        self::assertSame(['params' => 'params.php', 'di' => 'di.php'], $composer['extra']['config-plugin']);
        self::assertSame('config', $composer['extra']['config-plugin-options']['source-directory']);
        foreach ($composer['extra']['config-plugin'] as $file) {
            self::assertFileExists(dirname(__DIR__, 2) . '/config/' . $file);
        }
        foreach (array_keys($composer['require']) as $package) {
            self::assertTrue($package === 'php' || strncmp($package, 'ext-', 4) === 0, 'no runtime dependency: ' . $package);
        }
    }

    public function testDiDefinitionBuildsTheClientFromParamsAndContainer(): void
    {
        $cache = new ArrayCache();
        $logger = new RecordingLogger();
        $transport = new FakeTransport();
        $transport->always(Response::transportError('curl error 7'));

        $params = self::loadParams();
        $params[ArgusFactory::PARAMS_KEY] = array_merge($params[ArgusFactory::PARAMS_KEY], [
            'apiKey' => self::KEY,
            'hmacSecret' => self::SECRET,
            'defaultCountryIso' => 'ID',
            'timeoutMs' => 1000,
            'breakerFailureThreshold' => 1,
            'transport' => 'argus.transport',
        ]);
        $definitions = self::loadDefinitions($params);
        $container = self::container([
            ArgusFactory::CACHE_SERVICE => $cache,
            ArgusFactory::LOGGER_SERVICE => $logger,
            'argus.transport' => $transport,
        ]);

        self::assertSame([Client::class], array_keys($definitions));
        self::assertInstanceOf(\Closure::class, $definitions[Client::class]);
        $client = $definitions[Client::class]($container);

        self::assertInstanceOf(Client::class, $client);
        self::assertSame('ID', $client->getConfig()->getDefaultCountryIso());
        self::assertSame(1000, $client->getConfig()->getTimeoutMs());
        self::assertSame(300, $client->getConfig()->getConnectTimeoutMs());

        $decision = $client->evaluateOtpSend(['phone' => '0812-0000-0123', 'ip' => '203.0.113.7']);

        self::assertTrue($decision->isFailOpen());
        self::assertSame(1, $transport->count(), 'the transport came from the container');
        self::assertNotSame([], $logger->messages('warning'), 'the PSR-3 logger came from the container');
        self::assertArrayHasKey($client->getCircuitBreaker()->getOpenUntilKey(), $cache->items, 'breaker state is in the PSR-16 cache');
        self::assertTrue($client->getCircuitBreaker()->isOpen());
    }

    public function testNullParamsFallBackToTheEnvironmentAndThenToDefaults(): void
    {
        $this->env('ARGUS_API_KEY', self::KEY);
        $this->env('ARGUS_HMAC_SECRET', self::SECRET);
        $this->env('ARGUS_TIMEOUT_MS', '1000');
        $this->env('ARGUS_EVENTS_TIMEOUT_MS', '2000');
        $this->env('ARGUS_DEFAULT_COUNTRY_ISO', 'ph');

        $params = self::loadParams()[ArgusFactory::PARAMS_KEY];
        $params['eventsTimeoutMs'] = 3000;
        $client = ArgusFactory::fromContainer(self::container([]), $params);
        $config = $client->getConfig();

        self::assertSame(self::KEY, $config->getApiKey());
        self::assertSame(self::SECRET, $config->getHmacSecret());
        self::assertSame(1000, $config->getTimeoutMs(), 'environment beats the SDK default');
        self::assertSame(3000, $config->getEventsTimeoutMs(), 'an explicit param beats the environment');
        self::assertSame('PH', $config->getDefaultCountryIso());
        self::assertSame(300, $config->getConnectTimeoutMs(), 'SDK default');
        self::assertSame('https://api.panoptid.online', $config->getBaseUrl());
    }

    public function testMissingCredentialsFailAtContainerBuildTimeInStrictMode(): void
    {
        $params = self::loadParams()[ArgusFactory::PARAMS_KEY];
        $params['strictConfig'] = true;

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('Argus requires apiKey and hmacSecret when enabled.');

        ArgusFactory::fromContainer(self::container([]), $params);
    }

    public function testMissingCredentialsGiveAFailOpenClientAndAnErrorByDefault(): void
    {
        $logger = new RecordingLogger();
        $transport = new FakeTransport();
        $params = self::loadParams()[ArgusFactory::PARAMS_KEY];
        $params['transport'] = 'argus.transport';

        $client = ArgusFactory::fromContainer(
            self::container(['Psr\Log\LoggerInterface' => $logger, 'argus.transport' => $transport]),
            $params
        );

        self::assertFalse($client->getConfig()->isEnabled());
        self::assertTrue($client->evaluateOtpSend(['ip' => '203.0.113.7'])->isFailOpen());
        self::assertSame(0, $transport->count());

        $errors = $logger->messages('error');
        self::assertCount(1, $errors);
        self::assertStringStartsWith('Argus configuration error: Argus requires apiKey and hmacSecret when enabled.', $errors[0]);
        self::assertStringContainsString('strictConfig', $errors[0]);
    }

    public function testTheErrorOfAnInvalidConfigurationNeverShowsTheSecrets(): void
    {
        $logger = new RecordingLogger();

        ArgusFactory::create(
            ['apiKey' => self::KEY, 'hmacSecret' => self::SECRET, 'baseUrl' => 'ftp://' . self::KEY . '@argus.example.com'],
            null,
            $logger
        );

        $errors = $logger->messages('error');
        self::assertCount(1, $errors);
        self::assertStringNotContainsString(self::KEY, $logger->all());
        self::assertStringNotContainsString(self::SECRET, $logger->all());
    }

    public function testDisabledClientNeedsNoCredentials(): void
    {
        $params = self::loadParams()[ArgusFactory::PARAMS_KEY];
        $params['enabled'] = false;

        $client = ArgusFactory::fromContainer(self::container([]), $params);

        self::assertFalse($client->getConfig()->isEnabled());
        self::assertTrue($client->evaluateOtpSend(['ip' => '203.0.113.7'])->isFailOpen());
    }

    public function testCacheAndLoggerAreOptional(): void
    {
        $client = ArgusFactory::fromContainer(self::container([]), ['apiKey' => self::KEY, 'hmacSecret' => self::SECRET]);

        self::assertInstanceOf(Client::class, $client);
    }

    public function testContainerEntriesCanBeRenamedOrIgnored(): void
    {
        $cache = new ArrayCache();
        $ignored = new ArrayCache();
        $transport = (new FakeTransport())->always(Response::transportError('down'));
        $container = self::container([
            ArgusFactory::CACHE_SERVICE => $ignored,
            ArgusFactory::LOGGER_SERVICE => new RecordingLogger(),
            'cache.argus' => $cache,
        ]);

        $client = ArgusFactory::fromContainer($container, [
            'apiKey' => self::KEY,
            'hmacSecret' => self::SECRET,
            'cache' => 'cache.argus',
            'logger' => false,
            'transport' => $transport,
            'breakerFailureThreshold' => 1,
        ]);
        $client->evaluateOtpSend(['ip' => '203.0.113.7']);

        self::assertNotSame([], $cache->items);
        self::assertSame([], $ignored->items);
        self::assertSame(['cache.argus'], $container->requested);
    }

    public function testAFailingContainerEntryDoesNotPreventTheClient(): void
    {
        $container = new class implements ContainerInterface {
            /**
             * @param string $id
             *
             * @return object
             */
            public function get($id)
            {
                throw new \RuntimeException('circular reference');
            }

            /**
             * @param string $id
             */
            public function has($id): bool
            {
                return true;
            }
        };

        $client = ArgusFactory::fromContainer($container, ['apiKey' => self::KEY, 'hmacSecret' => self::SECRET]);

        self::assertInstanceOf(Client::class, $client);
    }

    public function testCreateWithExplicitCollaborators(): void
    {
        $cache = new ArrayCache();
        $store = new InMemoryStateStore();
        $logger = new RecordingLogger();
        $transport = (new FakeTransport())->always(Response::transportError('down'));
        $normalizer = new class implements PhoneNormalizerInterface {
            public function normalize(string $raw, ?string $defaultCountryIso = null): ?string
            {
                return '+6281200000123';
            }
        };

        $client = ArgusFactory::create(
            ['apiKey' => self::KEY, 'hmacSecret' => self::SECRET, 'breakerFailureThreshold' => 1],
            $cache,
            $logger,
            $transport,
            $store,
            $normalizer
        );
        $client->evaluateOtpSend(['phone' => 'anything', 'ip' => '203.0.113.7']);

        self::assertSame('+6281200000123', $client->normalizePhone('anything'));
        self::assertSame([], $cache->items, 'an explicit state store wins over the cache');
        self::assertTrue($client->getCircuitBreaker()->isOpen());
        self::assertNotSame([], $logger->records);
    }

    public function testAnObjectThatIsNotACacheIsRejectedInStrictMode(): void
    {
        $this->expectException(InvalidConfigException::class);

        ArgusFactory::create(['apiKey' => self::KEY, 'hmacSecret' => self::SECRET, 'strictConfig' => true], new \stdClass());
    }

    public function testAnObjectThatIsNotACacheIsIgnoredWithAnErrorByDefault(): void
    {
        $logger = new RecordingLogger();

        $client = ArgusFactory::create(['apiKey' => self::KEY, 'hmacSecret' => self::SECRET], new \stdClass(), $logger);

        self::assertTrue($client->getConfig()->isEnabled(), 'only the cache is ignored');
        $errors = $logger->messages('error');
        self::assertCount(1, $errors);
        self::assertStringContainsString('The cache is ignored', $errors[0]);
    }

    public function testUnknownParamIsRejectedInStrictMode(): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('timeout');

        ArgusFactory::create(['apiKey' => self::KEY, 'hmacSecret' => self::SECRET, 'timeout' => 500, 'strictConfig' => '1']);
    }

    public function testUnknownParamDisablesTheClientWithAnErrorByDefault(): void
    {
        $logger = new RecordingLogger();
        $transport = new FakeTransport();

        $client = ArgusFactory::create(['apiKey' => self::KEY, 'hmacSecret' => self::SECRET, 'timeout' => 500], null, $logger, $transport);

        self::assertFalse($client->getConfig()->isEnabled());
        self::assertTrue($client->evaluateLoginAttempt([])->isFailOpen());
        self::assertSame(0, $transport->count());
        self::assertCount(1, $logger->messages('error'));
        self::assertStringContainsString('timeout', $logger->messages('error')[0]);
    }

    public function testClientIpFromAPsr7Request(): void
    {
        $request = static function (array $server): object {
            return new class($server) {
                /**
                 * @var array<string, mixed>
                 */
                private array $server;

                /**
                 * @param array<string, mixed> $server
                 */
                public function __construct(array $server)
                {
                    $this->server = $server;
                }

                /**
                 * @return array<string, mixed>
                 */
                public function getServerParams(): array
                {
                    return $this->server;
                }
            };
        };

        self::assertSame('203.0.113.7', ArgusFactory::clientIp($request(['REMOTE_ADDR' => '203.0.113.7'])));
        self::assertSame('2001:db8::1', ArgusFactory::clientIp($request(['REMOTE_ADDR' => ' 2001:db8::1 '])));
        self::assertNull(ArgusFactory::clientIp($request(['REMOTE_ADDR' => 'unix:'])));
        self::assertNull(ArgusFactory::clientIp($request([])));
        self::assertNull(ArgusFactory::clientIp(new \stdClass()));
    }
}
