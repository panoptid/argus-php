<?php

declare(strict_types=1);

/**
 * Default params of panoptid/argus-php for yiisoft/config.
 *
 * Override any of them in your application params, under the same
 * "panoptid/argus-php" key. A null value means "read the ARGUS_* environment variable,
 * or use the SDK default", so the two secrets can stay out of your configuration
 * files: set ARGUS_API_KEY and ARGUS_HMAC_SECRET in the environment instead.
 */
return [
    'panoptid/argus-php' => [
        // Master switch. false makes every call fail open without touching the network.
        'enabled' => null,                      // ARGUS_ENABLED, default true
        'baseUrl' => null,                      // ARGUS_BASE_URL, default https://api.panoptid.online
        'apiKey' => null,                       // ARGUS_API_KEY
        'hmacSecret' => null,                   // ARGUS_HMAC_SECRET
        'hmacKeyVersion' => null,               // ARGUS_HMAC_KEY_VERSION, default v1

        // Country used to read phone numbers written in national format ("ID", "PH", ...).
        'defaultCountryIso' => null,            // ARGUS_DEFAULT_COUNTRY_ISO, default none
        'phonePrefixDigits' => null,            // ARGUS_PHONE_PREFIX_DIGITS, default 5 (2..7)

        // Milliseconds. Raise them when the PHP host is far from the Argus endpoint.
        'connectTimeoutMs' => null,             // ARGUS_CONNECT_TIMEOUT_MS, default 300
        'timeoutMs' => null,                    // ARGUS_TIMEOUT_MS, default 500
        'eventsTimeoutMs' => null,              // ARGUS_EVENTS_TIMEOUT_MS, default 1000
        'netIntelTimeoutMs' => null,            // ARGUS_NETINTEL_TIMEOUT_MS, default 1000

        'breakerFailureThreshold' => null,      // ARGUS_BREAKER_FAILURE_THRESHOLD, default 5
        'breakerOpenSeconds' => null,           // ARGUS_BREAKER_OPEN_SECONDS, default 15
        'breakerMisconfigOpenSeconds' => null,  // ARGUS_BREAKER_MISCONFIG_OPEN_SECONDS, default 60
        'breakerMisconfigurationThreshold' => null, // ARGUS_BREAKER_MISCONFIGURATION_THRESHOLD, default 2
        'breakerMaxRetryAfter' => null,         // ARGUS_BREAKER_MAX_RETRY_AFTER, default 30 (1..300)

        'deferEvents' => null,                  // ARGUS_DEFER_EVENTS, default false
        'idempotencyKeyPrefix' => null,         // ARGUS_IDEMPOTENCY_KEY_PREFIX, default ''
        'persistentConnections' => null,        // ARGUS_PERSISTENT_CONNECTIONS, default true

        // Container entries used as circuit breaker cache (PSR-16) and logger (PSR-3).
        // Set one to false to ignore the container for it.
        'cache' => 'Psr\SimpleCache\CacheInterface',
        'logger' => 'Psr\Log\LoggerInterface',

        // false: an invalid configuration (a missing ARGUS_API_KEY, say) is logged at
        // error level and the client fails open, instead of failing the first request
        // that needs it. true: InvalidConfigException is thrown when the client is built.
        'strictConfig' => false,
    ],
];
