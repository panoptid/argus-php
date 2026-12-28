<?php

declare(strict_types=1);

namespace Panoptid\Argus\Tests;

use Panoptid\Argus\CircuitBreaker\CircuitBreaker;
use Panoptid\Argus\Client;
use Panoptid\Argus\Config;
use Panoptid\Argus\Dto\EventOutcomeResult;
use Panoptid\Argus\Tests\Support\ClientTestCase;
use Panoptid\Argus\Tests\Support\FakeTransport;
use Panoptid\Argus\Transport\Response;

final class ClientEventsTest extends ClientTestCase
{
    private const ID = FakeTransport::DECISION_ID;

    public function testSendsExactlyTheWireFormatOfTheApiContract(): void
    {
        $this->transport->queue(FakeTransport::accepted());

        $result = $this->client()->recordOtpVerify(self::ID, 1800000000);

        self::assertTrue($result->isAccepted());
        self::assertTrue($result->isSuccess());
        self::assertFalse($result->isDeduplicated());
        self::assertFalse($result->isDeferred());
        self::assertSame(202, $result->getStatusCode());
        self::assertNull($result->getReason());

        $request = $this->transport->last();
        self::assertSame('POST', $request['method']);
        self::assertSame('https://api.panoptid.online/v1/events', $request['url']);
        self::assertSame(
            ['Authorization' => 'Bearer ' . self::KEY, 'Accept' => 'application/json', 'Content-Type' => 'application/json'],
            $request['headers']
        );
        self::assertSame(
            ['decision_id' => self::ID, 'event_type' => 'otp.verify', 'occurred_at' => '2027-01-15T08:00:00Z'],
            $this->transport->lastJson()
        );
        // Outcomes are not latency-critical and get their own, longer timeout.
        self::assertSame(300, $request['connectTimeoutMs']);
        self::assertSame(1000, $request['timeoutMs']);
    }

    /**
     * @dataProvider outcomeMethods
     */
    public function testEveryOutcomeMethodMapsToItsEventType(string $method, string $eventType): void
    {
        $this->transport->queue(FakeTransport::accepted());
        $before = time();

        /** @var EventOutcomeResult $result */
        $result = $this->client()->{$method}(self::ID);

        self::assertTrue($result->isAccepted());
        $body = $this->transport->lastJson();
        self::assertSame(['decision_id', 'event_type', 'occurred_at'], array_keys($body));
        self::assertSame($eventType, $body['event_type']);
        self::assertEqualsWithDelta($before, strtotime($body['occurred_at']), 5);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function outcomeMethods(): array
    {
        return [
            'recordOtpVerify' => ['recordOtpVerify', 'otp.verify'],
            'recordOtpSendFailed' => ['recordOtpSendFailed', 'otp.send_failed'],
            'recordLoginSucceeded' => ['recordLoginSucceeded', 'auth.login_succeeded'],
            'recordLoginFailed' => ['recordLoginFailed', 'auth.login_failed'],
            'recordFraudConfirmed' => ['recordFraudConfirmed', 'feedback.fraud_confirmed'],
            'recordFalsePositive' => ['recordFalsePositive', 'feedback.false_positive'],
        ];
    }

    public function testDeduplicatedOutcome(): void
    {
        $this->transport->queue(FakeTransport::accepted(true));

        $result = $this->client()->recordOtpVerify(self::ID);

        self::assertTrue($result->isAccepted());
        self::assertTrue($result->isDeduplicated());
        self::assertSame(
            ['accepted' => true, 'deduplicated' => true, 'deferred' => false, 'status_code' => 202, 'reason' => null],
            $result->toArray()
        );
    }

    public function testHttp202AcceptedFalseIsReturnedHonestly(): void
    {
        $this->transport->queue(
            new Response(202, ['Content-Type' => 'application/json'], '{"accepted":false,"deduplicated":false}'),
            new Response(202, ['Content-Type' => 'application/json'], '{"accepted":false,"deduplicated":true}')
        );
        $client = $this->client(['breakerFailureThreshold' => 1]);

        $first = $client->recordOtpVerify(self::ID);
        self::assertFalse($first->isAccepted());
        self::assertFalse($first->isSuccess());
        self::assertFalse($first->isDeduplicated());
        self::assertFalse($first->isDeferred());
        self::assertSame(202, $first->getStatusCode());
        self::assertNull($first->getReason());
        self::assertFalse($client->getCircuitBreaker(CircuitBreaker::ROUTE_EVENTS)->isOpen());

        $second = $client->recordOtpVerify(self::ID);
        self::assertFalse($second->isAccepted());
        self::assertTrue($second->isDeduplicated());
        self::assertSame(202, $second->getStatusCode());
        self::assertNull($second->getReason());
        self::assertSame([], $this->logger->records);
    }

    /**
     * @dataProvider invalidHttp202Bodies
     */
    public function testHttp202WithInvalidJsonOrMissingAcceptedFlagFailsCleanly(string $body): void
    {
        $this->transport->queue(new Response(202, ['Content-Type' => 'text/html'], $body));
        $client = $this->client(['breakerFailureThreshold' => 1]);

        $result = $client->recordOtpVerify(self::ID);

        self::assertFalse($result->isAccepted());
        self::assertFalse($result->isSuccess());
        self::assertSame(202, $result->getStatusCode());
        self::assertSame(EventOutcomeResult::REASON_INVALID_RESPONSE, $result->getReason());
        self::assertTrue($client->getCircuitBreaker(CircuitBreaker::ROUTE_EVENTS)->isOpen());
        self::assertFalse($client->getCircuitBreaker(CircuitBreaker::ROUTE_EVALUATE)->isOpen());
        self::assertNotSame([], $this->logger->messages('warning'));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidHttp202Bodies(): array
    {
        return [
            'HTML proxy 202' => ['<html><body>202 Accepted</body></html>'],
            'plain text' => ['OK'],
            'empty body' => [''],
            'JSON scalar' => ['true'],
            'missing accepted field' => ['{"deduplicated":false}'],
            'non-boolean accepted field' => ['{"accepted":"yes"}'],
        ];
    }

    public function testInternalErrorReasonConstantAndDeprecatedAlias(): void
    {
        self::assertSame('internal_error', EventOutcomeResult::REASON_INTERNAL_ERROR);
        self::assertSame(EventOutcomeResult::REASON_INTERNAL_ERROR, EventOutcomeResult::REASON_EXCEPTION);
    }

    /**
     * @dataProvider unusableDecisionIds
     */
    public function testAFailOpenDecisionIsNeverReported(?string $decisionId, string $expectedReason): void
    {
        $result = $this->client()->recordOtpVerify($decisionId);

        self::assertFalse($result->isAccepted());
        self::assertFalse($result->isSuccess());
        self::assertSame($expectedReason, $result->getReason());
        self::assertSame(0, $result->getStatusCode());
        self::assertSame(0, $this->transport->count());
        self::assertSame([], $this->logger->messages('error'));
        self::assertSame([], $this->logger->messages('warning'));
    }

    /**
     * @return array<string, array{0: string|null, 1: string}>
     */
    public static function unusableDecisionIds(): array
    {
        return [
            'null (fail-open decision)' => [null, 'missing_decision_id'],
            'empty' => ['', 'missing_decision_id'],
            'whitespace' => ['   ', 'missing_decision_id'],
            'UUID version 4' => ['0b5f3c6e-9a1d-4c2b-8e7f-0123456789ab', 'invalid_decision_id'],
            'not a UUID' => ['decision-42', 'invalid_decision_id'],
            'UUID with a trailing line' => [self::ID . "\nx", 'invalid_decision_id'],
            'wrong variant' => ['019b1234-5678-7abc-cdef-0123456789ab', 'invalid_decision_id'],
        ];
    }

    public function testDecisionIdIsTrimmedAndLowerCased(): void
    {
        $this->transport->queue(FakeTransport::accepted());

        $result = $this->client()->recordOtpVerify(' ' . strtoupper(self::ID) . ' ');

        self::assertTrue($result->isAccepted());
        self::assertSame(self::ID, $this->transport->lastJson()['decision_id']);
    }

    public function testRejectsAnUnsupportedOutcomeTypeLocally(): void
    {
        $result = $this->client()->recordOutcome(self::ID, 'otp.send');

        self::assertSame(EventOutcomeResult::REASON_INVALID_EVENT_TYPE, $result->getReason());
        self::assertSame(0, $this->transport->count());
    }

    public function testDisabledClientSkipsOutcomes(): void
    {
        $client = new Client(Config::disabled(), $this->transport, $this->store, $this->logger);

        $result = $client->recordOtpVerify(self::ID);

        self::assertFalse($result->isSuccess());
        self::assertSame(EventOutcomeResult::REASON_DISABLED, $result->getReason());
        self::assertSame(0, $this->transport->count());
    }

    /**
     * @dataProvider failures
     *
     * @param Response|\Throwable $response
     */
    public function testFailuresAreReportedAndNeverThrown($response, int $expectedStatus, string $expectedReason, string $expectedLevel, string $expectedLog): void
    {
        $this->transport->queue($response);

        $result = $this->client()->recordLoginFailed(self::ID);

        self::assertFalse($result->isAccepted());
        self::assertFalse($result->isSuccess());
        self::assertSame($expectedStatus, $result->getStatusCode());
        self::assertSame($expectedReason, $result->getReason());
        $messages = $this->logger->messages($expectedLevel);
        self::assertNotSame([], $messages);
        self::assertStringContainsString($expectedLog, $messages[0]);
        $this->assertLogsAreClean();
    }

    /**
     * @return array<string, array{0: Response|\Throwable, 1: int, 2: string, 3: string, 4: string}>
     */
    public static function failures(): array
    {
        return [
            'timeout' => [
                Response::transportError('curl error 28: Operation timed out'),
                0,
                'transport_error',
                'warning',
                'Argus /v1/events failed: type=auth.login_failed http=0 err=curl error 28',
            ],
            'transport throws' => [
                new \Error('boom'),
                0,
                'transport_error',
                'warning',
                'Argus /v1/events failed: type=auth.login_failed http=0 err=transport exception: Error',
            ],
            'HTTP 503' => [
                FakeTransport::problem(503, 'Service Unavailable'),
                503,
                'http_503',
                'warning',
                'Argus /v1/events failed: type=auth.login_failed http=503 err=Service Unavailable',
            ],
            'unknown decision' => [
                FakeTransport::problem(422, 'Validation failed', [['field' => 'decision_id', 'code' => 'not_found', 'message' => 'x']]),
                422,
                'http_422',
                'error',
                'http=422 err=Validation failed [decision_id:not_found]',
            ],
            '200 instead of 202' => [new Response(200, [], '{"accepted":true}'), 200, 'http_200', 'warning', 'http=200'],
            'rejected key' => [FakeTransport::problem(401, 'Unauthorized'), 401, 'http_401', 'error', 'check baseUrl and apiKey'],
            'rate limited' => [FakeTransport::problem(429, 'Too Many Requests'), 429, 'rate_limited', 'warning', 'http=429'],
        ];
    }

    public function testEventsBreakerIsIsolatedFromEvaluateAndNetIntel(): void
    {
        $this->transport->queue(
            Response::transportError('curl error 7: connection refused'),
            Response::transportError('curl error 7: connection refused'),
            Response::transportError('curl error 7: connection refused'),
            FakeTransport::decision(),
            new Response(200, ['Content-Type' => 'application/json'], '{"ip":"198.51.100.23"}')
        );
        $client = $this->client(['breakerFailureThreshold' => 3]);

        $client->recordOtpVerify(self::ID);
        $client->recordOtpVerify(self::ID);
        $client->recordOtpVerify(self::ID);
        self::assertSame(3, $this->transport->count());
        self::assertTrue($client->getCircuitBreaker(CircuitBreaker::ROUTE_EVENTS)->isOpen());
        self::assertFalse($client->getCircuitBreaker(CircuitBreaker::ROUTE_EVALUATE)->isOpen());
        self::assertFalse($client->getCircuitBreaker(CircuitBreaker::ROUTE_NETINTEL)->isOpen());

        $skipped = $client->recordOtpVerify(self::ID);
        self::assertSame(EventOutcomeResult::REASON_BREAKER_OPEN, $skipped->getReason());
        self::assertFalse($skipped->isSuccess());
        self::assertSame(3, $this->transport->count(), 'events skips while its own breaker is open');

        // Evaluate and NetIntel keep working independently.
        self::assertFalse($client->evaluateOtpSend(['ip' => self::IP])->isFailOpen());
        self::assertNotNull($client->netIntel('198.51.100.23'));
        self::assertSame(5, $this->transport->count());
    }

    /**
     * @dataProvider isolatedEventFailureResponses
     *
     * @param list<Response> $responses
     */
    public function testEventsFailuresNeverOpenEvaluateBreaker(array $responses): void
    {
        foreach ($responses as $response) {
            $this->transport->queue($response);
        }
        $this->transport->queue(FakeTransport::decision());
        $client = $this->client(['breakerFailureThreshold' => 2]);

        foreach ($responses as $ignored) {
            $client->recordOtpVerify(self::ID);
        }

        self::assertTrue($client->getCircuitBreaker(CircuitBreaker::ROUTE_EVENTS)->isOpen());
        self::assertFalse($client->getCircuitBreaker(CircuitBreaker::ROUTE_EVALUATE)->isOpen());
        self::assertFalse($client->evaluateOtpSend(['ip' => self::IP])->isFailOpen());
    }

    /**
     * @return array<string, array{0: list<Response>}>
     */
    public static function isolatedEventFailureResponses(): array
    {
        return [
            'HTTP 429 on events' => [[FakeTransport::problem(429, 'Too Many Requests', [], ['Retry-After' => '20'])]],
            'HTTP 503 on events' => [[FakeTransport::problem(503, 'Service Unavailable'), FakeTransport::problem(503, 'Service Unavailable')]],
            'HTTP 404 on events' => [[FakeTransport::problem(404, 'Not Found'), FakeTransport::problem(404, 'Not Found')]],
        ];
    }

    public function testEvents202NeverResetsEvaluateFailureStreak(): void
    {
        $this->transport->queue(
            FakeTransport::problem(503, 'Service Unavailable'),
            FakeTransport::problem(503, 'Service Unavailable'),
            FakeTransport::accepted(),
            FakeTransport::problem(503, 'Service Unavailable')
        );
        $client = $this->client(['breakerFailureThreshold' => 3]);

        $client->evaluateOtpSend(['ip' => self::IP]);
        $client->evaluateOtpSend(['ip' => self::IP]);
        self::assertFalse($client->getCircuitBreaker(CircuitBreaker::ROUTE_EVALUATE)->isOpen());

        // A 202 on /v1/events must not clear /v1/evaluate's failure streak.
        self::assertTrue($client->recordOtpVerify(self::ID)->isAccepted());

        $client->evaluateOtpSend(['ip' => self::IP]);
        self::assertTrue($client->getCircuitBreaker(CircuitBreaker::ROUTE_EVALUATE)->isOpen());
        self::assertFalse($client->getCircuitBreaker(CircuitBreaker::ROUTE_EVENTS)->isOpen());

        // Same isolation for misconfiguration streaks (401/403/404).
        $misconfigClient = $this->client(['baseUrl' => 'https://events-iso.example.com']);
        $this->transport->queue(
            FakeTransport::problem(404, 'Not Found'),
            FakeTransport::accepted(),
            FakeTransport::problem(404, 'Not Found')
        );
        $misconfigClient->evaluateOtpSend(['ip' => self::IP]);
        self::assertTrue($misconfigClient->recordOtpVerify(self::ID)->isAccepted());
        $misconfigClient->evaluateOtpSend(['ip' => self::IP]);
        self::assertTrue($misconfigClient->getCircuitBreaker(CircuitBreaker::ROUTE_EVALUATE)->isOpen());
        self::assertFalse($misconfigClient->getCircuitBreaker(CircuitBreaker::ROUTE_EVENTS)->isOpen());
    }

    public function testDeferredOutcomesAreQueuedAndFlushedLater(): void
    {
        $this->transport->always(FakeTransport::accepted());
        $client = $this->client(['deferEvents' => true]);

        $first = $client->recordOtpVerify(self::ID, 1800000000);
        $second = $client->recordLoginSucceeded(self::ID, 1800000001);

        self::assertTrue($first->isDeferred());
        self::assertTrue($first->isSuccess(), 'a queued outcome counts as success for the caller');
        self::assertFalse($first->isAccepted());
        self::assertSame(0, $first->getStatusCode());
        self::assertTrue($second->isDeferred());
        self::assertSame(0, $this->transport->count(), 'nothing is sent while the user is waiting');
        self::assertSame(2, $client->countDeferredEvents());

        self::assertSame(2, $client->flushDeferredEvents());

        self::assertSame(0, $client->countDeferredEvents());
        self::assertSame(2, $this->transport->count());
        self::assertSame(
            ['decision_id' => self::ID, 'event_type' => 'otp.verify', 'occurred_at' => '2027-01-15T08:00:00Z'],
            json_decode((string) $this->transport->requests[0]['body'], true)
        );
        self::assertSame('auth.login_succeeded', $this->transport->lastJson()['event_type']);
        self::assertSame(1000, $this->transport->last()['timeoutMs']);
        self::assertSame(0, $client->flushDeferredEvents(), 'flushing twice sends nothing twice');
    }

    public function testDeferredOutcomesAreValidatedBeforeQueueing(): void
    {
        $client = $this->client(['deferEvents' => true]);

        self::assertFalse($client->recordOtpVerify(null)->isSuccess());
        self::assertFalse($client->recordOtpVerify('not-a-uuid')->isSuccess());
        self::assertSame(0, $client->countDeferredEvents());
    }

    public function testShutdownHookFlushesTheQueue(): void
    {
        $this->transport->always(FakeTransport::accepted());
        $client = $this->client(['deferEvents' => true]);
        $client->recordOtpVerify(self::ID);

        $client->handleShutdown();

        self::assertSame(1, $this->transport->count());
        self::assertSame(0, $client->countDeferredEvents());

        $client->handleShutdown();
        self::assertSame(1, $this->transport->count());
    }

    public function testFlushReportsOnlyAcceptedOutcomesAndNeverThrows(): void
    {
        $this->transport->queue(
            FakeTransport::accepted(),
            // A transport error is retried once...
            new \RuntimeException('down'),
            FakeTransport::accepted(),
            // ...an HTTP error is not...
            FakeTransport::problem(503, 'Service Unavailable'),
            // ...and a second transport error drops the outcome.
            Response::transportError('timeout'),
            Response::transportError('timeout')
        );
        $client = $this->client(['deferEvents' => true, 'breakerFailureThreshold' => 10]);
        for ($i = 0; $i < 4; $i++) {
            $client->recordOtpVerify(self::ID);
        }

        self::assertSame(2, $client->flushDeferredEvents());
        self::assertSame(0, $client->countDeferredEvents());
        self::assertSame(6, $this->transport->count());

        $dropped = array_values(array_filter(
            $this->logger->messages('warning'),
            static function (string $message): bool {
                return strpos($message, 'deferred outcome(s) dropped') !== false;
            }
        ));
        self::assertSame(['Argus /v1/events: 2 of 4 deferred outcome(s) dropped'], $dropped);
    }

    public function testFlushDoesNotRetryOnceTheBreakerIsOpen(): void
    {
        $this->transport->always(Response::transportError('connection refused'));
        $client = $this->client(['deferEvents' => true, 'breakerFailureThreshold' => 1]);
        $client->recordOtpVerify(self::ID);
        $client->recordOtpVerify(self::ID);

        self::assertSame(0, $client->flushDeferredEvents());
        self::assertSame(1, $this->transport->count(), 'the first failure opened the breaker');
        self::assertContains('Argus /v1/events: 2 of 2 deferred outcome(s) dropped', $this->logger->messages('warning'));
    }

    public function testASuccessfulFlushLogsNothing(): void
    {
        $this->transport->always(FakeTransport::accepted());
        $client = $this->client(['deferEvents' => true]);
        $client->recordOtpVerify(self::ID);
        $client->recordOtpVerify(self::ID);

        self::assertSame(2, $client->flushDeferredEvents());
        self::assertSame([], $this->logger->messages('warning'));
        self::assertSame(0, $client->flushDeferredEvents(), 'an empty queue is a no-op');
        self::assertSame([], $this->logger->messages('warning'));
    }

    public function testDeferredQueueIsBounded(): void
    {
        $this->transport->always(FakeTransport::accepted());
        $client = $this->client(['deferEvents' => true]);

        for ($i = 0; $i < 100; $i++) {
            $client->recordOtpVerify(self::ID);
        }
        self::assertSame(100, $client->countDeferredEvents());
        self::assertSame(0, $this->transport->count());

        // A worker that never reaches "end of request" must not grow without limit.
        $client->recordOtpVerify(self::ID);

        self::assertSame(100, $this->transport->count());
        self::assertSame(1, $client->countDeferredEvents());
        $client->flushDeferredEvents();
    }

    public function testDeferredOutcomesRespectTheBreaker(): void
    {
        $this->transport->always(FakeTransport::accepted());
        $client = $this->client(['deferEvents' => true]);
        $client->recordOtpVerify(self::ID);
        $client->getCircuitBreaker(CircuitBreaker::ROUTE_EVENTS)->open(30);

        self::assertSame(0, $client->flushDeferredEvents());
        self::assertSame(0, $this->transport->count());
        self::assertSame(0, $client->countDeferredEvents());
        self::assertContains('Argus /v1/events: 1 of 1 deferred outcome(s) dropped', $this->logger->messages('warning'));
    }

    public function testCustomEventsTimeout(): void
    {
        $this->transport->always(FakeTransport::accepted());

        $this->client(['connectTimeoutMs' => 700, 'timeoutMs' => 1000, 'eventsTimeoutMs' => 2000])->recordOtpVerify(self::ID);
        self::assertSame([700, 2000], [$this->transport->last()['connectTimeoutMs'], $this->transport->last()['timeoutMs']]);

        $this->client(['connectTimeoutMs' => 300, 'timeoutMs' => 500, 'eventsTimeoutMs' => 100])->recordOtpVerify(self::ID);
        self::assertSame([100, 100], [$this->transport->last()['connectTimeoutMs'], $this->transport->last()['timeoutMs']]);
    }

    public function testNonPositiveOccurredAtFallsBackToNow(): void
    {
        $this->transport->always(FakeTransport::accepted());
        $before = time();

        $this->client()->recordOtpVerify(self::ID, 0);

        self::assertEqualsWithDelta($before, strtotime($this->transport->lastJson()['occurred_at']), 5);
    }
}
