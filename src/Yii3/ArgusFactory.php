<?php

declare(strict_types=1);

namespace Panoptid\Argus\Yii3;

use Panoptid\Argus\CircuitBreaker\Psr16StateStore;
use Panoptid\Argus\CircuitBreaker\StateStoreInterface;
use Panoptid\Argus\Client;
use Panoptid\Argus\Config;
use Panoptid\Argus\Exception\InvalidConfigException;
use Panoptid\Argus\Log\LoggerAdapter;
use Panoptid\Argus\Phone\PhoneNormalizerInterface;
use Panoptid\Argus\Transport\TransportInterface;

/**
 * Wires the Argus client for Yii3 and for any other PSR-11 container.
 *
 * With yiisoft/config installed nothing has to be registered by hand: the package
 * ships `config/params.php` and `config/di.php`, which define the client from the
 * "panoptid/argus-php" params group. Inject `Panoptid\Argus\Client` where you need it.
 *
 * The factory depends on PSR interfaces only by name. Nothing from the Yii3 packages
 * is required, and the PSR-16 cache and PSR-3 logger are optional: when the container
 * has no cache the breaker falls back to APCu or process memory, and when it has no
 * logger only errors are reported, through error_log().
 *
 * A container builds the client on first use, which is usually the first OTP request.
 * An invalid configuration (a missing ARGUS_API_KEY, an unknown option) therefore does
 * not throw by default: it is logged at error level and the factory returns a disabled
 * client, which fails open. Set the param "strictConfig" to true to get
 * InvalidConfigException instead, for example in tests or in an eager bootstrap check.
 */
final class ArgusFactory
{
    /**
     * Key of the params group read by the bundled DI definition.
     */
    public const PARAMS_KEY = 'panoptid/argus-php';

    public const CACHE_SERVICE = 'Psr\SimpleCache\CacheInterface';
    public const LOGGER_SERVICE = 'Psr\Log\LoggerInterface';

    /**
     * Params that select collaborators or steer the factory instead of configuring the client.
     */
    private const SERVICE_PARAMS = ['cache', 'logger', 'transport', 'stateStore', 'phoneNormalizer', 'strictConfig'];

    /**
     * Builds a client from a params array.
     *
     * Precedence for every option: a non-null value in $params, then the matching
     * ARGUS_* environment variable, then the SDK default. Secrets can therefore stay
     * out of configuration files: leave "apiKey" and "hmacSecret" null and set
     * ARGUS_API_KEY and ARGUS_HMAC_SECRET.
     *
     * An invalid configuration is logged at error level and gives a disabled client that
     * fails open, unless $params["strictConfig"] is true: then it throws. A $cache that is
     * not a PSR-16 cache is likewise logged and ignored, or thrown with strictConfig.
     *
     * @param array<string, mixed> $params Client options (see the README "Configuration" table),
     *                                     plus "strictConfig" (bool, default false).
     * @param object|null $cache A PSR-16 cache (Psr\SimpleCache\CacheInterface) that shares
     *                           circuit breaker state between requests.
     * @param object|callable|null $logger A PSR-3 logger (Psr\Log\LoggerInterface), or a callable
     *                                     `function (string $level, string $message, array $context): void`.
     *
     * @throws InvalidConfigException Only with strictConfig.
     */
    public static function create(
        #[\SensitiveParameter]
        array $params = [],
        ?object $cache = null,
        $logger = null,
        ?TransportInterface $transport = null,
        ?StateStoreInterface $stateStore = null,
        ?PhoneNormalizerInterface $phoneNormalizer = null
    ): Client {
        $options = [];
        foreach ($params as $name => $value) {
            if ($value !== null && !in_array($name, self::SERVICE_PARAMS, true)) {
                $options[$name] = $value;
            }
        }
        $options += Config::envOptions();
        $strict = self::flag($params['strictConfig'] ?? false);

        if ($stateStore === null && $cache !== null) {
            try {
                $stateStore = new Psr16StateStore($cache);
            } catch (InvalidConfigException $e) {
                if ($strict) {
                    throw $e;
                }
                self::reportConfigError(
                    $logger,
                    $options,
                    $e->getMessage() . ' The cache is ignored: circuit breaker state falls back to APCu or process memory.'
                );
            }
        }

        try {
            $config = Config::fromArray($options);
        } catch (InvalidConfigException $e) {
            if ($strict) {
                throw $e;
            }
            self::reportConfigError(
                $logger,
                $options,
                $e->getMessage() . ' Argus is disabled: every call fails open until the configuration is fixed.'
                . ' Set the param strictConfig to true to throw instead.'
            );
            $config = Config::disabled();
        }

        return new Client($config, $transport, $stateStore, $logger, $phoneNormalizer);
    }

    /**
     * Builds a client with the cache and the logger found in a PSR-11 container.
     *
     * The params "cache" and "logger" name the container entries to use. They default
     * to the PSR-16 and PSR-3 interface names; set one to false to ignore the
     * container for it. "transport", "stateStore" and "phoneNormalizer" may name
     * container entries too.
     *
     * @param object $container A PSR-11 container (Psr\Container\ContainerInterface).
     * @param array<string, mixed> $params
     *
     * @throws InvalidConfigException Only with the param strictConfig.
     */
    public static function fromContainer(
        object $container,
        #[\SensitiveParameter]
        array $params = []
    ): Client {
        $cache = self::resolve($container, $params['cache'] ?? self::CACHE_SERVICE);
        $logger = self::resolve($container, $params['logger'] ?? self::LOGGER_SERVICE);
        $transport = self::resolve($container, $params['transport'] ?? null);
        $stateStore = self::resolve($container, $params['stateStore'] ?? null);
        $phoneNormalizer = self::resolve($container, $params['phoneNormalizer'] ?? null);

        return self::create(
            $params,
            $cache,
            $logger,
            $transport instanceof TransportInterface ? $transport : null,
            $stateStore instanceof StateStoreInterface ? $stateStore : null,
            $phoneNormalizer instanceof PhoneNormalizerInterface ? $phoneNormalizer : null
        );
    }

    /**
     * Reads the client address from a PSR-7 server request.
     *
     * It returns REMOTE_ADDR, which is the address of your reverse proxy unless a
     * trusted-proxy middleware has already rewritten it. Pass the result as "ip" to
     * evaluateOtpSend() and evaluateLoginAttempt().
     *
     * @param object $request A PSR-7 server request (Psr\Http\Message\ServerRequestInterface).
     */
    public static function clientIp(object $request): ?string
    {
        try {
            $getServerParams = [$request, 'getServerParams'];
            if (!is_callable($getServerParams)) {
                return null;
            }
            $server = $getServerParams();
            $ip = is_array($server) ? ($server['REMOTE_ADDR'] ?? null) : null;
            if (!is_string($ip) || filter_var(trim($ip), FILTER_VALIDATE_IP) === false) {
                return null;
            }

            return trim($ip);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Logs a configuration problem at error level (through error_log() when there is no
     * logger), with the secrets of $options masked.
     *
     * @param object|callable|null $logger
     * @param array<string, mixed> $options
     */
    private static function reportConfigError(
        $logger,
        #[\SensitiveParameter]
        array $options,
        string $message
    ): void {
        $secrets = [];
        foreach (['apiKey', 'hmacSecret'] as $name) {
            if (is_string($options[$name] ?? null)) {
                $secrets[] = $options[$name];
            }
        }
        (new LoggerAdapter($logger, $secrets))->error('Argus configuration error: ' . $message, ['operation' => 'config']);
    }

    /**
     * @param mixed $value
     */
    private static function flag($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            return in_array(strtr(trim($value), 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz'), ['1', 'true', 'yes', 'on'], true);
        }

        return is_int($value) && $value !== 0;
    }

    /**
     * Fetches an optional container entry. A missing or failing entry yields null:
     * an optional collaborator must never prevent the client from being built.
     *
     * @param object $container A PSR-11 container.
     * @param mixed $id
     */
    private static function resolve(object $container, $id): ?object
    {
        if (is_object($id)) {
            return $id;
        }
        if (!is_string($id) || $id === '') {
            return null;
        }
        try {
            $has = [$container, 'has'];
            $get = [$container, 'get'];
            if (!is_callable($has) || !is_callable($get)) {
                return null;
            }
            if ($has($id) !== true) {
                return null;
            }
            $service = $get($id);

            return is_object($service) ? $service : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
