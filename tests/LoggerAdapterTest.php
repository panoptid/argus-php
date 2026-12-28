<?php

declare(strict_types=1);

namespace Panoptid\Argus\Tests;

use Panoptid\Argus\Log\LoggerAdapter;
use Panoptid\Argus\Tests\Support\RecordingLogger;
use Panoptid\Argus\Tests\Support\TestCase;
use Psr\Log\AbstractLogger;

final class LoggerAdapterTest extends TestCase
{
    public function testForwardsToAPsr3LikeObject(): void
    {
        $logger = new RecordingLogger();
        $adapter = new LoggerAdapter($logger);

        $adapter->error('boom', ['operation' => 'evaluate']);
        $adapter->warning('careful');
        $adapter->info('fyi');
        $adapter->debug('details');

        self::assertSame(['error', 'warning', 'info', 'debug'], array_column($logger->records, 'level'));
        self::assertSame(['operation' => 'evaluate'], $logger->records[0]['context']);
    }

    public function testForwardsToARealPsr3Logger(): void
    {
        $logger = new class extends AbstractLogger {
            /**
             * @var list<string>
             */
            public array $lines = [];

            /**
             * @param mixed $level
             * @param string|\Stringable $message
             * @param array<mixed> $context
             */
            public function log($level, $message, array $context = []): void
            {
                $this->lines[] = $level . ': ' . $message;
            }
        };

        (new LoggerAdapter($logger))->warning('Argus /v1/evaluate fail-open: type=otp.send http=503 err=');

        self::assertSame(['warning: Argus /v1/evaluate fail-open: type=otp.send http=503 err='], $logger->lines);
    }

    public function testForwardsToACallable(): void
    {
        $seen = [];
        $adapter = new LoggerAdapter(static function (string $level, string $message, array $context) use (&$seen): void {
            $seen[] = [$level, $message, $context];
        });

        $adapter->info('hello', ['a' => 1]);

        self::assertSame([['info', 'hello', ['a' => 1]]], $seen);
    }

    public function testWrappingAnAdapterKeepsItsSinkAndSecrets(): void
    {
        $logger = new RecordingLogger();
        $inner = new LoggerAdapter($logger, ['first-secret-value']);
        $outer = (new LoggerAdapter($inner))->withSecrets(['second-secret-value']);

        $outer->error('first-secret-value and second-secret-value');
        $inner->error('second-secret-value stays visible to the inner adapter only');

        self::assertSame('[REDACTED] and [REDACTED]', $logger->records[0]['message']);
        self::assertStringContainsString('second-secret-value', $logger->records[1]['message']);
    }

    public function testNeverThrowsWhateverTheSinkDoes(): void
    {
        $throwing = new LoggerAdapter(static function (): void {
            throw new \RuntimeException('log storage is full');
        });
        $throwing->error('still fine');

        $wrongType = new LoggerAdapter(new \stdClass());
        $wrongType->error('still fine');

        $error = new LoggerAdapter(new class {
            /**
             * @param mixed ...$arguments
             */
            public function log(...$arguments): void
            {
                throw new \TypeError('bad logger');
            }
        });
        $error->warning('still fine');

        $this->addToAssertionCount(3);
    }

    public function testWithoutALoggerOnlyErrorsReachTheErrorLog(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'argus-log-');
        $previous = ini_set('error_log', $file);
        try {
            $adapter = new LoggerAdapter(null, ['super-secret-value']);
            $adapter->debug('debug is dropped');
            $adapter->info('info is dropped');
            $adapter->warning('warning is dropped');
            $adapter->error('api key rejected super-secret-value');

            $written = (string) file_get_contents($file);
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
            @unlink($file);
        }

        self::assertStringContainsString('[argus] api key rejected [REDACTED]', $written);
        self::assertStringNotContainsString('dropped', $written);
        self::assertStringNotContainsString('super-secret-value', $written);
    }

    /**
     * @dataProvider redactions
     */
    public function testRedact(string $input, string $expected): void
    {
        $adapter = new LoggerAdapter(null, ['hmac-secret-0123456789', 'arg_live_abcdefgh12345678']);

        self::assertSame($expected, $adapter->redact($input));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function redactions(): array
    {
        return [
            'configured secret' => ['secret=hmac-secret-0123456789;', 'secret=[REDACTED];'],
            'configured api key' => ['key arg_live_abcdefgh12345678 rejected', 'key [REDACTED] rejected'],
            'bearer token' => ['Authorization: Bearer abc.def-123', 'Authorization: Bearer [REDACTED]'],
            'unknown api key by shape' => ['key=arg_test_zzzzzzzz99', 'key=[REDACTED_KEY]'],
            'E.164 number' => ['phone +6281200000123 rejected', 'phone [REDACTED_NUMBER] rejected'],
            'national number' => ['phone 08120000123', 'phone [REDACTED_NUMBER]'],
            'formatted US phone' => ['phone +1 (415) 555-2671 rejected', 'phone [REDACTED_NUMBER] rejected'],
            'formatted hyphenated phone' => ['call 8-999-123-45-67 now', 'call [REDACTED_NUMBER] now'],
            'formatted international phone' => ['tel=+7 (999) 123-45-67;', 'tel=[REDACTED_NUMBER];'],
            'hyphen-preceded digit run' => ['ref-1234567890', 'ref-[REDACTED_NUMBER]'],
            'leading hyphen digit run' => ['-1234567890', '-[REDACTED_NUMBER]'],
            'plain phones after status code' => [
                'http 422 5551234567 5559876543',
                'http 422 [REDACTED_NUMBER] [REDACTED_NUMBER]',
            ],
            'plain phone after ISO date' => [
                '2026-12-28 0812345678',
                '2026-12-28 [REDACTED_NUMBER]',
            ],
            'plain phone between short numbers' => [
                'ids 12345 0812345678 90123',
                'ids 12345 [REDACTED_NUMBER] 90123',
            ],
            'adjacent formatted phones' => [
                '415-555-2671 415-555-2672',
                '[REDACTED_NUMBER]',
            ],
            'formatted phones after status code' => [
                'http 422 555 123 4567 555 987 6543',
                'http [REDACTED_NUMBER]',
            ],
            'formatted phone after short id' => [
                '12345 1 415 555 2671',
                '[REDACTED_NUMBER]',
            ],
            'formatted phone after spaced short ids' => [
                'ids 1 2 3 4 5 415-555-2671',
                'ids [REDACTED_NUMBER]',
            ],
            'short numbers stay' => ['http=503 retry in 15 s, 12345678', 'http=503 retry in 15 s, 12345678'],
            'decision id stays' => [
                'decision 019b1234-5678-7abc-8def-0123456789ab',
                'decision 019b1234-5678-7abc-8def-0123456789ab',
            ],
            'decision id with all-digit tail stays' => [
                'decision 019b1234-5678-7abc-8def-012345678901',
                'decision 019b1234-5678-7abc-8def-012345678901',
            ],
            'prefixed decision id with all-digit tail stays' => [
                'req_019b1234-5678-7abc-8def-012345678901',
                'req_019b1234-5678-7abc-8def-012345678901',
            ],
            'ISO date followed by short number stays' => [
                '2026-12-28 10 items',
                '2026-12-28 10 items',
            ],
            'ISO timestamp stays' => [
                'occurred_at 2026-12-28 08:46:23 ok',
                'occurred_at 2026-12-28 08:46:23 ok',
            ],
            'entity hash stays' => ['v1:' . str_repeat('1', 64), 'v1:' . str_repeat('1', 64)],
            'line breaks cannot forge a record' => ["one\r\ntwo\x00three", 'one  two?three'],
        ];
    }

    public function testContextIsRedactedRecursively(): void
    {
        $logger = new RecordingLogger();
        $adapter = new LoggerAdapter($logger, ['hmac-secret-0123456789']);

        $adapter->error('x', [
            'phone' => '+6281200000123',
            'nested' => ['secret' => 'hmac-secret-0123456789', 'deep' => [[['too deep' => 'value']]]],
            'object' => new \stdClass(),
            'count' => 3,
            'flag' => true,
            'nothing' => null,
        ]);

        $context = $logger->records[0]['context'];
        self::assertSame('[REDACTED_NUMBER]', $context['phone']);
        self::assertSame('[REDACTED]', $context['nested']['secret']);
        self::assertSame('[object]', $context['object']);
        self::assertSame(3, $context['count']);
        self::assertTrue($context['flag']);
        self::assertNull($context['nothing']);
        self::assertStringNotContainsString('hmac-secret', (string) json_encode($context));
    }

    public function testLongMessagesAreTruncated(): void
    {
        $adapter = new LoggerAdapter();

        self::assertSame(1003, strlen($adapter->redact(str_repeat('a', 5000))));
    }

    public function testShortSecretsAreIgnoredSoThatOrdinaryWordsSurvive(): void
    {
        $adapter = new LoggerAdapter(null, ['', 'v1', 'abc']);

        self::assertSame('abc v1 allow', $adapter->redact('abc v1 allow'));
    }

    public function testOverlappingSecretsAreSortedLongestFirst(): void
    {
        $adapter = new LoggerAdapter(null, ['secret-prefix', 'secret-prefix-extended-suffix']);

        $redacted = $adapter->redact('a=secret-prefix-extended-suffix b=secret-prefix');
        self::assertSame('a=[REDACTED] b=[REDACTED]', $redacted);
        self::assertStringNotContainsString('extended-suffix', $redacted);

        $extended = (new LoggerAdapter(null, ['arg_short123']))->withSecrets(['arg_short123_much_longer_tail']);
        $redacted2 = $extended->redact('token=arg_short123_much_longer_tail');
        self::assertSame('token=[REDACTED]', $redacted2);
        self::assertStringNotContainsString('much_longer_tail', $redacted2);
    }

    public function testLargeIntegerAndFloatContextValuesAreRedactedWhileSmallNumbersStay(): void
    {
        $logger = new RecordingLogger();
        $adapter = new LoggerAdapter($logger);

        $adapter->warning('event', [
            'http_status' => 200,
            'retry_after' => 30,
            'timeout_ms' => 500,
            'events_timeout_ms' => 1000,
            'count' => 3,
            'max_unredacted' => 9999999,
            'latency_ms' => 12.5,
            'eight_digit_int' => 10000000,
            'phone_int' => 79991234567,
            'negative_eight_digit' => -12345678,
            'phone_float' => 6281200000123.0,
            'nested' => [
                'http_status' => 503,
                'msisdn' => 6281200000123,
            ],
        ]);

        $context = $logger->records[0]['context'];
        self::assertSame(200, $context['http_status']);
        self::assertSame(30, $context['retry_after']);
        self::assertSame(500, $context['timeout_ms']);
        self::assertSame(1000, $context['events_timeout_ms']);
        self::assertSame(3, $context['count']);
        self::assertSame(9999999, $context['max_unredacted']);
        self::assertSame(12.5, $context['latency_ms']);
        self::assertSame('[REDACTED_NUMBER]', $context['eight_digit_int']);
        self::assertSame('[REDACTED_NUMBER]', $context['phone_int']);
        self::assertSame('[REDACTED_NUMBER]', $context['negative_eight_digit']);
        self::assertSame('[REDACTED_NUMBER]', $context['phone_float']);
        self::assertSame(503, $context['nested']['http_status']);
        self::assertSame('[REDACTED_NUMBER]', $context['nested']['msisdn']);
    }

    public function testDebugOutputHidesTheSecrets(): void
    {
        $adapter = new LoggerAdapter(new RecordingLogger(), ['hmac-secret-0123456789']);

        ob_start();
        var_dump($adapter);
        $dump = (string) ob_get_clean();

        self::assertStringNotContainsString('hmac-secret-0123456789', $dump);
        self::assertStringContainsString('1 masked value(s)', $dump);
    }

    public function testRefusesSerialization(): void
    {
        $adapter = new LoggerAdapter(new RecordingLogger(), ['hmac-secret-0123456789']);

        try {
            serialize($adapter);
            self::fail('Expected LogicException');
        } catch (\LogicException $e) {
            self::assertStringNotContainsString('hmac-secret-0123456789', $e->getMessage());
        }

        $this->expectException(\LogicException::class);
        unserialize('O:' . strlen(LoggerAdapter::class) . ':"' . LoggerAdapter::class . '":0:{}');
    }
}
