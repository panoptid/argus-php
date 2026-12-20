<?php

declare(strict_types=1);

namespace Panoptid\Argus\Tests\Support;

use Panoptid\Argus\CircuitBreaker\InMemoryStateStore;
use Panoptid\Argus\Client;
use Panoptid\Argus\Config;

/**
 * Base class of the tests that drive the core client through a fake transport.
 */
abstract class ClientTestCase extends TestCase
{
    protected const KEY = 'arg_test_0123456789abcdef';

    /**
     * The secret of the published golden vectors (see the README).
     */
    protected const SECRET = 'argus-php-golden-test-secret';

    protected const IP = '203.0.113.7';

    protected FakeTransport $transport;

    protected RecordingLogger $logger;

    protected InMemoryStateStore $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transport = new FakeTransport();
        $this->logger = new RecordingLogger();
        $this->store = new InMemoryStateStore();
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function client(array $options = []): Client
    {
        return new Client(
            new Config(self::KEY, self::SECRET, $options),
            $this->transport,
            $this->store,
            $this->logger
        );
    }

    /**
     * Asserts that nothing that was logged contains a secret or a phone number.
     *
     * @param list<string> $forbidden Extra values that must not appear.
     */
    protected function assertLogsAreClean(array $forbidden = []): void
    {
        $forbidden[] = self::KEY;
        $forbidden[] = self::SECRET;
        foreach ($this->logger->records as $record) {
            $text = $record['message'] . ' ' . json_encode($record['context']);
            foreach ($forbidden as $value) {
                self::assertStringNotContainsString($value, $text);
            }
        }
    }
}
