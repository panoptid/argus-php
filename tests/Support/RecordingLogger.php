<?php

declare(strict_types=1);

namespace Panoptid\Argus\Tests\Support;

/**
 * Logger with the shape of a PSR-3 logger that does not implement the PSR interface:
 * it proves that the SDK consumes loggers by duck typing.
 */
final class RecordingLogger
{
    /**
     * @var list<array{level: string, message: string, context: array<mixed>}>
     */
    public array $records = [];

    /**
     * @param mixed $level
     * @param mixed $message
     * @param array<mixed> $context
     */
    public function log($level, $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }

    /**
     * @return list<string>
     */
    public function messages(?string $level = null): array
    {
        $messages = [];
        foreach ($this->records as $record) {
            if ($level === null || $record['level'] === $level) {
                $messages[] = $record['message'];
            }
        }

        return $messages;
    }

    public function all(): string
    {
        return implode("\n", $this->messages());
    }
}
