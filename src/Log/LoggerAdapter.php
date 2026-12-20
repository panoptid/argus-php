<?php

declare(strict_types=1);

namespace Panoptid\Argus\Log;

/**
 * The single place the SDK writes diagnostics through.
 *
 * It accepts a PSR-3 logger (any version, consumed by duck typing), a callable
 * `function (string $level, string $message, array $context): void`, or nothing.
 * Without a logger only "error" records are emitted, through error_log(), so a
 * rejected API key is never silent.
 *
 * Two guarantees hold for every sink:
 *
 *  - logging never throws, whatever the sink does;
 *  - secrets and phone-like digit runs are masked before anything leaves this class.
 */
final class LoggerAdapter
{
    public const ERROR = 'error';
    public const WARNING = 'warning';
    public const INFO = 'info';
    public const DEBUG = 'debug';

    private const MAX_MESSAGE_BYTES = 1000;

    /**
     * @var object|callable|null
     */
    private $sink;

    /**
     * @var list<string>
     */
    private array $secrets = [];

    /**
     * @param object|callable|null $logger A PSR-3 logger (Psr\Log\LoggerInterface, any version), any
     *                                     object with a compatible log($level, $message, $context)
     *                                     method, a callable, or another LoggerAdapter.
     * @param list<string> $secrets Exact values that must never appear in a log record.
     */
    public function __construct(
        $logger = null,
        #[\SensitiveParameter]
        array $secrets = []
    ) {
        if ($logger instanceof self) {
            $this->sink = $logger->sink;
            $this->secrets = $logger->secrets;
        } elseif (is_object($logger) || is_callable($logger)) {
            $this->sink = $logger;
        } else {
            $this->sink = null;
        }

        $this->addSecrets($secrets);
    }

    /**
     * Returns a copy that also masks the given exact values.
     *
     * @param list<string> $secrets
     */
    public function withSecrets(
        #[\SensitiveParameter]
        array $secrets
    ): self {
        $clone = clone $this;
        $clone->addSecrets($secrets);

        return $clone;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function error(string $message, array $context = []): void
    {
        $this->log(self::ERROR, $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function warning(string $message, array $context = []): void
    {
        $this->log(self::WARNING, $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function info(string $message, array $context = []): void
    {
        $this->log(self::INFO, $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function debug(string $message, array $context = []): void
    {
        $this->log(self::DEBUG, $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function log(string $level, string $message, array $context = []): void
    {
        try {
            $message = $this->redact($message);
            $context = $this->redactContext($context, 0);
            $sink = $this->sink;

            if ($sink === null) {
                if ($level === self::ERROR) {
                    error_log('[argus] ' . $message);
                }

                return;
            }

            if (is_object($sink) && !($sink instanceof \Closure)) {
                $log = [$sink, 'log'];
                if (is_callable($log)) {
                    $log($level, $message, $context);

                    return;
                }
            }

            if (is_callable($sink)) {
                $sink($level, $message, $context);
            }
        } catch (\Throwable $e) {
            // A broken logger must never break an OTP or login flow.
        }
    }

    /**
     * Masks configured secrets, bearer tokens, Argus API keys and phone-like digit runs.
     */
    public function redact(string $text): string
    {
        if ($this->secrets !== []) {
            $text = str_replace($this->secrets, '[REDACTED]', $text);
        }

        $patterns = [
            '/\bBearer\s+[^\s"\',;]+/i' => 'Bearer [REDACTED]',
            '/\barg_[A-Za-z0-9_\-]{8,}/' => '[REDACTED_KEY]',
            '/(?<![0-9A-Za-z\-])\+?[0-9]{9,15}(?![0-9A-Za-z])/' => '[REDACTED_NUMBER]',
        ];
        foreach ($patterns as $pattern => $replacement) {
            $replaced = preg_replace($pattern, $replacement, $text);
            if (is_string($replaced)) {
                $text = $replaced;
            }
        }

        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '?', $text);
        $text = str_replace(["\r", "\n"], ' ', $text);
        if (strlen($text) > self::MAX_MESSAGE_BYTES) {
            $text = substr($text, 0, self::MAX_MESSAGE_BYTES) . '...';
        }

        return $text;
    }

    /**
     * Keeps the masked values themselves out of var_dump() and debuggers.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $sink = $this->sink;

        return [
            'sink' => is_object($sink) ? get_class($sink) : ($sink === null ? null : 'callable'),
            'secrets' => count($this->secrets) . ' masked value(s)',
        ];
    }

    /**
     * @param list<string> $secrets
     */
    private function addSecrets(
        #[\SensitiveParameter]
        array $secrets
    ): void {
        foreach ($secrets as $secret) {
            // Very short values would mask ordinary words; real secrets are never that short.
            if (is_string($secret) && strlen($secret) >= 6 && !in_array($secret, $this->secrets, true)) {
                $this->secrets[] = $secret;
            }
        }
    }

    /**
     * @param array<int|string, mixed> $context
     *
     * @return array<int|string, mixed>
     */
    private function redactContext(array $context, int $depth): array
    {
        $clean = [];
        foreach ($context as $key => $value) {
            if (is_string($value)) {
                $clean[$key] = $this->redact($value);
            } elseif (is_array($value)) {
                $clean[$key] = $depth < 3 ? $this->redactContext($value, $depth + 1) : '[...]';
            } elseif (is_scalar($value) || $value === null) {
                $clean[$key] = $value;
            } else {
                $clean[$key] = '[' . gettype($value) . ']';
            }
        }

        return $clean;
    }
}
