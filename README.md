# PanoptID Argus PHP SDK

[![CI](https://github.com/panoptid/argus-php/actions/workflows/ci.yml/badge.svg)](https://github.com/panoptid/argus-php/actions/workflows/ci.yml)
[![Packagist version](https://img.shields.io/packagist/v/panoptid/argus-php.svg)](https://packagist.org/packages/panoptid/argus-php)
[![PHP version](https://img.shields.io/packagist/php-v/panoptid/argus-php.svg)](https://packagist.org/packages/panoptid/argus-php)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

The official PHP client for **PanoptID Argus**, a real-time antifraud API for OTP and
login flows. Before you send an SMS code or accept a login, you ask Argus; it answers
`allow`, `challenge` or `block` within milliseconds. Afterwards you tell Argus what
happened (the code was verified, the login failed), and that feedback is what makes
SMS-pumping and credential-stuffing patterns visible.

```text
your app                                  Argus
   |  1. evaluateOtpSend(phone, ip, ...)    |
   |--------------------------------------->|   hashes only, never the phone number
   |        allow | challenge | block       |
   |<---------------------------------------|
   |  2. send the OTP (or not)              |
   |  3. recordOtpVerify(decision id)       |
   |--------------------------------------->|
```

One package covers plain PHP, **Yii2** and **Yii3**.

- **No runtime dependencies.** Only `ext-curl` and `ext-json`. PHP 7.4 to 8.5.
- **Fails open, always.** A timeout, an outage, a rejected key, a broken cache or
  logger: your user still gets the OTP. No public method throws after construction.
- **Privacy by construction.** Phone numbers, account ids and device ids are hashed
  with HMAC-SHA256 on your server. Argus receives the hashes and a short phone prefix.
- **Circuit breaker.** After a few failures the SDK stops calling Argus for a while,
  so an outage costs a handful of timeouts, not one per request.
- **Drop-in Yii2 component** compatible with the single-file `ArgusClient` that was
  distributed before this package, and a **Yii3** definition for `yiisoft/config`.
- **`argus-doctor`**, a command that tells you which timeouts fit your server.

## Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Quick start (plain PHP)](#quick-start-plain-php)
- [Yii2](#yii2)
- [Yii3](#yii3)
- [Multi-country apps](#multi-country-apps)
- [Configuration](#configuration)
- [Timeouts](#timeouts)
- [Fail-open behaviour and the circuit breaker](#fail-open-behaviour-and-the-circuit-breaker)
- [API reference](#api-reference)
- [Privacy and hashing](#privacy-and-hashing)
- [Phone numbers](#phone-numbers)
- [Logging and secrets](#logging-and-secrets)
- [argus-doctor](#argus-doctor)
- [Long-running workers](#long-running-workers)
- [Testing your integration](#testing-your-integration)
- [Versioning, contributing, security, license](#versioning)

## Requirements

- PHP 7.4, 8.0, 8.1, 8.2, 8.3, 8.4 or 8.5
- `ext-curl` built with TLS, and `ext-json`
- An Argus API key and an HMAC secret that **you** generate and keep
  (`openssl rand -hex 32`). Argus never sees the secret.

Optional: `ext-apcu` (shares circuit breaker state between PHP-FPM requests without
any framework), a PSR-16 cache, a PSR-3 logger.

## Installation

```bash
composer require panoptid/argus-php
```

Then check the host that will run it:

```bash
ARGUS_API_KEY=... ARGUS_HMAC_SECRET=... vendor/bin/argus-doctor
```

## Quick start (plain PHP)

```php
use Panoptid\Argus\Client;
use Panoptid\Argus\Config;

// Reads ARGUS_API_KEY and ARGUS_HMAC_SECRET from the environment.
$argus = new Client(Config::fromEnv(['defaultCountryIso' => 'ID']));

// 1. Ask before you send the code.
$decision = $argus->evaluateOtpSend([
    'phone'      => $_POST['phone'],          // hashed locally, never sent
    'ip'         => $_SERVER['REMOTE_ADDR'],  // the end user's address, see the note below
    'channel'    => 'sms',
    'account_id' => $userId,                  // optional, hashed locally
    'device_id'  => $deviceId,                // optional, hashed locally
]);

if ($decision->isBlock()) {
    http_response_code(429);
    exit;
}
if ($decision->isChallenge()) {
    // Ask for a CAPTCHA (or another proof of a human) before you continue.
}

// 2. Send the OTP and keep the decision id next to it. It is null when Argus
//    could not be reached; record*() accepts null and does nothing.
$_SESSION['argus_decision_id'] = $decision->getDecisionId();

// 3. Later, when the user enters the right code:
$argus->recordOtpVerify($_SESSION['argus_decision_id'] ?? null);
```

The same for logins: `evaluateLoginAttempt()`, then `recordLoginSucceeded()` or
`recordLoginFailed()`.

> **The `ip` must be the end user's address.** Behind a load balancer or CDN,
> `REMOTE_ADDR` is the proxy. Resolve the real client address the way your platform
> recommends (trusted-proxy configuration) and pass that. A call without a valid
> address is skipped and fails open.

You can also build the configuration explicitly:

```php
$config = new Config($apiKey, $hmacSecret, [
    'defaultCountryIso' => 'PH',
    'timeoutMs'         => 800,
]);
$argus = new Client($config, null, null, $psr3Logger);
```

## Yii2

Register the component (`yiisoft/yii2` 2.0.14 or later):

```php
// config/main.php, or common/config/main.php in the advanced template
'components' => [
    'argus' => [
        'class' => \Panoptid\Argus\Yii2\ArgusClient::class,
        'apiKey' => getenv('ARGUS_API_KEY'),
        'hmacSecret' => getenv('ARGUS_HMAC_SECRET'),
        // Optional: only needed to parse national numbers typed without '+' (default: null).
        // 'defaultCountryIso' => 'ID',
        // 'enabled' => YII_ENV_PROD,
    ],
],
```

```php
$argus = Yii::$app->argus;

$result = $argus->evaluateOtpSend([
    'phone' => $phone,
    'channel' => 'sms',
    'account_id' => Yii::$app->user->id,
    // 'ip' defaults to Yii::$app->request->userIP
]);

if ($result['decision'] === 'block') {
    throw new \yii\web\TooManyRequestsHttpException();
}
// ... send the OTP, store $result['decision_id'] with it ...

$argus->recordOtpVerify($decisionId);   // true when accepted
```

What the component does for you:

- `evaluateOtpSend()` and `evaluateLoginAttempt()` return a plain array with the keys
  `decision`, `decision_id`, `shadow_decision`, `reasons`, `degraded`, `fail_open`,
  `raw` and `ruleset_version`.
- Every `record*()` method returns `bool`.
- The client address comes from `Yii::$app->request->userIP` unless you pass `ip`.
  Configure `request.trustedHosts` if you are behind a proxy.
- Circuit breaker state lives in the `cache` application component. Point the `cache`
  property at another component id, pass a cache instance, or set it to `null`.
- Public properties are read on every call, so
  `Yii::$app->argus->enabled = false` takes effect immediately.
- Nothing can escape as an exception, including the warnings and deprecations that
  Yii's error handler converts into exceptions.
- It logs through `Yii::warning()` and `Yii::error()` with the categories
  `<component class>::evaluate`, `::recordOutcome`, `::netIntel`, `::lookup`,
  `::circuitBreaker` and `::config`.
- An invalid configuration of an enabled component (an empty `apiKey` because the
  environment variable is missing, a plain `http://` endpoint) never turns the first
  OTP request into an HTTP 500. It is logged once, at `error` level with the category
  `<component class>::config`, and the component fails open until the configuration
  is fixed. Set `'strictConfig' => true` to have `init()` throw
  `yii\base\InvalidConfigException` instead, for example in CI or in a deploy check.

It also exposes `netIntel(string $ip): ?array`, `lookup(string $ip, array $options = []): ?array`,
`normalizeE164()`, `safePhonePrefix()`, `resolveCountryIso()`, `hmacEntity()` and
`getCoreClient()` (the framework-agnostic `Panoptid\Argus\Client`).

### Migrating from the single-file `common\components\ArgusClient`

The component is a drop-in replacement: same public properties, same methods, same
array results. To migrate without touching configuration or call sites:

1. `composer require panoptid/argus-php`
2. Replace the body of your `common/components/ArgusClient.php` with an empty subclass:

   ```php
   namespace common\components;

   class ArgusClient extends \Panoptid\Argus\Yii2\ArgusClient
   {
   }
   ```

   Your log categories stay `common\components\ArgusClient::evaluate` and
   `common\components\ArgusClient::recordOutcome`, so existing log target filters
   keep matching.

3. Review these six differences:

   | Topic | Single-file component | This package |
   |---|---|---|
   | Default timeouts | 50 / 80 / 150 ms | 300 / 500 / 1000 ms (see [Timeouts](#timeouts)) |
   | `baseUrl` default | the endpoint you were given | `https://api.panoptid.online`; set `baseUrl` explicitly if yours differs |
   | `phone_prefix` | omitted when the country was unknown | sent whenever the number is valid, never with fewer than four digits hidden |
   | Digits without `+` | taken as an international number when no trunk rule matched | `defaultCountryIso` defaults to `null`, so digits without `+` are read as international (e.g. `6281200000123` becomes `+6281200000123`). If your legacy app passed national numbers without `+` (such as `89001234567`), set `'defaultCountryIso' => 'RU'` (or your market country) explicitly. |
   | `phone_country_iso` | the explicit value won | derived from the number first; the explicit value is the fallback |
   | Result array | seven keys | the same seven plus `ruleset_version` |

> **Remove hard-coded 50 / 80 / 150 ms timeouts from your configuration.** A cold
> HTTPS request needs three to four network round trips. With an 80 ms budget most
> of them time out from anywhere but the same data centre, and every timeout is a
> silent fail-open: Argus sees no traffic and protects nothing. Delete the three
> properties to get the new defaults, or set what `argus-doctor` recommends.

### Keep secrets out of Yii2 logs

Yii2 log targets append `$_SERVER` to the records they write (`logVars`). If your
secrets reach PHP as environment variables, they are in `$_SERVER`, and an e-mail or
file target will happily store them. Mask them on **every** target:

```php
'log' => [
    'targets' => [
        [
            'class' => \yii\log\FileTarget::class,
            'levels' => ['error', 'warning'],
            'maskVars' => [
                // Yii's own defaults, which this list replaces:
                '_SERVER.HTTP_AUTHORIZATION',
                '_SERVER.PHP_AUTH_USER',
                '_SERVER.PHP_AUTH_PW',
                // Argus:
                '_SERVER.ARGUS_API_KEY',
                '_SERVER.ARGUS_HMAC_SECRET',
            ],
        ],
    ],
],
```

The SDK itself never logs the API key, the HMAC secret, a phone number or a
response body, and it redacts them from `var_dump()` and Yii's `VarDumper`.

## Yii3

The package declares a `config-plugin` for
[`yiisoft/config`](https://github.com/yiisoft/config), so there is nothing to wire:
after `composer require panoptid/argus-php` the `params` and `di` groups contain the
defaults from [`config/params.php`](config/params.php) and the definition from
[`config/di.php`](config/di.php).

Set the two secrets in the environment (`ARGUS_API_KEY`, `ARGUS_HMAC_SECRET`) and
override what you need in your application params:

```php
// config/common/params.php
return [
    'panoptid/argus-php' => [
        'defaultCountryIso' => 'ID',
        'timeoutMs' => 800,
        // 'cache' => \Psr\SimpleCache\CacheInterface::class,   // default
        // 'logger' => \Psr\Log\LoggerInterface::class,          // default
    ],
];
```

Every option is `null` by default, which means "use the `ARGUS_*` environment
variable, or else the SDK default". A key you leave out behaves the same way, so the
result does not depend on whether your application merges `params` recursively. Then
inject the client:

```php
use Panoptid\Argus\Client;
use Panoptid\Argus\Yii3\ArgusFactory;
use Psr\Http\Message\ServerRequestInterface;

final class OtpAction
{
    public function __construct(private Client $argus)
    {
    }

    public function send(ServerRequestInterface $request, string $phone): void
    {
        $decision = $this->argus->evaluateOtpSend([
            'phone' => $phone,
            'ip' => ArgusFactory::clientIp($request),   // REMOTE_ADDR from the PSR-7 request
            'channel' => 'sms',
        ]);
        // ...
    }
}
```

The definition takes the PSR-16 cache (circuit breaker state) and the PSR-3 logger
from the container when they exist, and works without them. No `yiisoft/*` package is
required by the SDK; in any other PSR-11 container call the factory yourself:

```php
$client = \Panoptid\Argus\Yii3\ArgusFactory::fromContainer($container, $params['panoptid/argus-php']);
```

The client is built on first use, typically during the first request that needs it.
An invalid configuration (a missing `ARGUS_API_KEY`, an unknown option) is therefore
logged at `error` level through the container logger, or `error_log()` without one,
and the client is built disabled: every call fails open until the configuration is
fixed. Set the param `'strictConfig' => true` to have `InvalidConfigException` thrown
instead.

## Multi-country apps

If one application serves several countries or channels under a single API key, pass
`market_country_iso` (ISO 3166-1 alpha-2) to tell Argus which business market the
flow belongs to, separately from the destination phone country:

```php
// Plain PHP / Yii3:
$decision = $argus->evaluateOtpSend([
    'phone'              => $phone,        // E.164, e.g. '+4915123456789'
    'ip'                 => $clientIp,
    'channel'            => 'sms',         // 'sms', 'whatsapp', 'telegram', 'voice', or any custom slug
    'market_country_iso' => $marketIso,    // e.g. 'ID' (the market/flow the user is registering in)
]);

// Yii2:
$result = Yii::$app->argus->evaluateOtpSend([
    'phone'              => $phone,
    'channel'            => 'whatsapp',
    'market_country_iso' => $marketIso,    // e.g. 'KZ'
]);
```

`market_country_iso` is strictly opt-in: it is **never** inferred from
`defaultCountryIso` (which only controls national phone-number parsing) or from the
phone prefix. Sending it lets Argus compare the business market against the
destination phone country and break down conversion and savings by `(market, channel)`.

> **Requires Argus engine `>= v3.1.0`.** Older engines reject unknown fields with
> HTTP 422 and the SDK fails open (`http_422`), disabling protection until the engine
> is upgraded.

### Additional context (`context`)

For universal lowercase client dimensions (for example `brand`, `locale`, `flow`, or
`platform`), pass `'context'` (max 16 pairs; requires Argus engine `>= v3.2.0`):

```php
$decision = $argus->evaluateOtpSend([
    'phone'   => $phone,
    'ip'      => $clientIp,
    'channel' => 'sms',
    'context' => ['brand' => 'acme', 'locale' => 'en-us', 'flow' => 'signup'],
]);
```

Keys and values are ASCII-trimmed and ASCII-lowercased locally (numeric array keys are
cast safely); invalid or sensitive/PII entries are omitted fail-open without logging
key names.

## Configuration

Options are passed as the third argument of `Config`, as properties of the Yii2
component, or under `panoptid/argus-php` in Yii3 params. `Config::fromEnv()` and the
Yii3 definition also read the environment variables.

| Option | Environment variable | Default | Meaning |
|---|---|---|---|
| `enabled` | `ARGUS_ENABLED` | `true` | `false` turns every call into an immediate fail-open without network access. |
| `baseUrl` | `ARGUS_BASE_URL` | `https://api.panoptid.online` | HTTPS only. Plain `http://` is accepted for `localhost`, `127.0.0.1` and `[::1]`. |
| `apiKey` | `ARGUS_API_KEY` | none | Bearer API key. Required when enabled. |
| `hmacSecret` | `ARGUS_HMAC_SECRET` | none | Secret for hashing identifiers. Required when enabled. |
| `hmacKeyVersion` | `ARGUS_HMAC_KEY_VERSION` | `v1` | Label of the secret: `v1`, `v2`, ... |
| `defaultCountryIso` | `ARGUS_DEFAULT_COUNTRY_ISO` | none | Optional country used to parse national phone numbers typed without `+`. |
| `phonePrefixDigits` | `ARGUS_PHONE_PREFIX_DIGITS` | `5` | Digits of the phone prefix sent to Argus, 2 to 7. |
| `connectTimeoutMs` | `ARGUS_CONNECT_TIMEOUT_MS` | `300` | DNS + TCP + TLS budget. |
| `timeoutMs` | `ARGUS_TIMEOUT_MS` | `500` | Total budget of an evaluation. |
| `eventsTimeoutMs` | `ARGUS_EVENTS_TIMEOUT_MS` | `1000` | Total budget of an outcome report. |
| `netIntelTimeoutMs` | `ARGUS_NETINTEL_TIMEOUT_MS` | `1000` | Total budget of `netIntel()` and `lookup()`. |
| `breakerFailureThreshold` | `ARGUS_BREAKER_FAILURE_THRESHOLD` | `5` | Consecutive failures that open a route's breaker. |
| `breakerOpenSeconds` | `ARGUS_BREAKER_OPEN_SECONDS` | `15` | How long a route's breaker stays open. |
| `breakerMisconfigOpenSeconds` | `ARGUS_BREAKER_MISCONFIG_OPEN_SECONDS` | `60` | How long a route's breaker stays open after consecutive 401, 403 or 404 responses. |
| `breakerMisconfigurationThreshold` | `ARGUS_BREAKER_MISCONFIGURATION_THRESHOLD` | `2` | Consecutive 401, 403 or 404 responses that open a route's breaker. |
| `breakerMaxRetryAfter` | `ARGUS_BREAKER_MAX_RETRY_AFTER` | `30` | Maximum seconds a 429 `Retry-After` header keeps a route's breaker open (1 to 300). |
| `deferEvents` | `ARGUS_DEFER_EVENTS` | `false` | Send outcome reports after the response has reached the user. |
| `idempotencyKeyPrefix` | `ARGUS_IDEMPOTENCY_KEY_PREFIX` | empty | Prefix for every `Idempotency-Key`, up to 64 characters of `A-Z a-z 0-9 . _ : -`. |
| `persistentConnections` | `ARGUS_PERSISTENT_CONNECTIONS` | `true` | Reuse connections; on PHP 8.5+ also between PHP-FPM requests. |

Timeouts are clamped to 20..10000 ms and `connectTimeoutMs` never exceeds the total
timeout of the call. Zero is never passed to cURL, where it would mean "wait for ever".

`new Config()`, `Config::fromArray()` and `Config::fromEnv()` throw
`Panoptid\Argus\Exception\InvalidConfigException` for an invalid configuration, so
plain PHP code finds out where it builds the client. The framework integrations build
the client lazily, inside the first request that needs it; there an invalid
configuration is logged at `error` level and the client fails open, unless you set
`strictConfig` (see [Yii2](#yii2) and [Yii3](#yii3)). A disabled client accepts
anything, so one configuration file works in environments that have no credentials.

## Timeouts

Under PHP-FPM every request opens a **new** TCP and TLS connection, and a cold HTTPS
request costs three to four network round trips before the first byte of the answer
arrives. The right timeouts therefore depend on the distance between your PHP host
and the Argus endpoint:

| Round trip, PHP host to Argus | Typical situation | `connectTimeoutMs` | `timeoutMs` | `eventsTimeoutMs` |
|---|---|---|---|---|
| up to 70 ms | same region or same continent | 300 | 500 | 1000 |
| 70 to 150 ms | neighbouring continent | 500 | 800 | 1600 |
| 150 to 210 ms | South-East Asia or Latin America to another continent | 700 | 1000 | 2000 |
| 210 to 300 ms | opposite side of the globe | 1000 | 1500 | 3000 |

The first row is the default. Do not guess: `vendor/bin/argus-doctor` measures cold
requests from your host and prints the three values.

Three ways to spend less time on the network:

- **`deferEvents`.** Outcome reports (`record*()`) are queued and sent in a shutdown
  function, after `fastcgi_finish_request()` has delivered the response and the
  session lock is released. The user never waits for them. Under PHP-FPM and
  LiteSpeed this is free latency; with other SAPIs the reports are simply sent at
  the end of the request.
- **PHP 8.5.** With `persistentConnections` (the default) the SDK uses a persistent
  cURL share handle, so DNS results, TLS sessions and connections survive between
  PHP-FPM requests and most calls skip the handshake entirely.
- **A keep-alive proxy on the same host.** On older PHP versions, a local reverse
  proxy (nginx, HAProxy) that keeps connections to Argus open gives the same effect.
  Point `baseUrl` at `http://127.0.0.1:<port>`; plain HTTP is accepted for loopback
  addresses for exactly this purpose. The proxy must verify the upstream certificate.

Keep `eventsTimeoutMs` at least twice `timeoutMs`. An outcome that times out after
its evaluation succeeded looks to Argus like an OTP that was never verified, and
conversion-based rules start to distrust legitimate traffic. Deferred outcomes that
fail with a transport error are retried once; what is still lost is counted in one
`warning` record per flush.

**DNS.** `connectTimeoutMs` bounds name resolution only when libcurl resolves
asynchronously (the threaded resolver or c-ares; `argus-doctor` shows which one you
have). Either way, a lost DNS packet costs the resolver timeout of
`/etc/resolv.conf` (5 seconds by default) before the next attempt, so a single lost
packet fails the call open. On hosts that call Argus, keep the resolver fast:

```text
# /etc/resolv.conf
options timeout:1 attempts:2
```

Better still, run a caching resolver on the host (systemd-resolved, dnsmasq,
unbound) or use a local keep-alive proxy, which resolves once.

## Fail-open behaviour and the circuit breaker

`evaluate*()`, `record*()`, `netIntel()` and `lookup()` never throw and never block
longer than their timeout. When Argus gives no usable answer the decision is `allow`
with `isFailOpen() === true`, a `null` decision id, and a reason:

| Situation | `getFailOpenReason()` | Log level | Circuit breaker |
|---|---|---|---|
| `enabled` is false | `disabled` | none | untouched |
| No valid client IP | `invalid_ip` | warning | untouched |
| Timeout, DNS, TLS or connection error | `transport_error` | warning | counts as a failure |
| HTTP 5xx, or an unexpected redirect | `http_503`, ... | warning | counts as a failure |
| HTTP 200 that is not a decision | `invalid_response` | warning | counts as a failure (an HTTP 200 with a string verdict outside `allow`/`challenge`/`block` records a breaker success because Argus itself answered cleanly) |
| HTTP 401, 403 or 404 | `http_401`, ... | **error** | opens that route's breaker for `breakerMisconfigOpenSeconds` after `breakerMisconfigurationThreshold` consecutive responses (default 2) |
| HTTP 429 | `rate_limited` | warning | opens that route's breaker for the `Retry-After` time, capped at `breakerMaxRetryAfter` (default 30 s) |
| Other 4xx (422 validation, 409 conflict) | `http_422`, ... | **error** | resets failure streak / closes half-open probe (Argus is healthy; the request is wrong; ignored while breaker is open) |
| Breaker is open | `breaker_open` | none | no network call is made on that route (`lookup()` excepted, see below) |
| Anything unexpected inside the SDK | `internal_error` | error | untouched |

A rejected API key or a wrong `baseUrl` is the dangerous case: everything keeps
working and nothing is protected. The SDK reports every 401, 403 or 404 at `error`
level (to PHP's `error_log` when you configured no logger) and, after
`breakerMisconfigurationThreshold` consecutive errors on a route (2 by default), stops
calling that route for `breakerMisconfigOpenSeconds` (a minute by default) instead of
adding a failed request to every login.

Circuit breakers are isolated per route (`/v1/evaluate`, `/v1/events`, and
`/v1/netintel`), so rate limits or errors on `/v1/netintel` or `/v1/events` never open
or reset the `/v1/evaluate` breaker, and `202` responses on `/v1/events` never reset
`/v1/evaluate` failure streaks. Where state lives decides whether a breaker can
protect the *next* request:

| Environment | Default store | State shared between requests |
|---|---|---|
| Plain PHP with APCu enabled | `ApcuStateStore` | yes |
| Plain PHP without APCu | `InMemoryStateStore` | only inside one process (fine for workers) |
| Yii2 | `YiiCacheStateStore` (the `cache` component) | yes |
| Yii3 / PSR-11 container with a PSR-16 cache | `Psr16StateStore` | yes |

Pass any `Panoptid\Argus\CircuitBreaker\StateStoreInterface` as the third constructor
argument of `Client` to choose, for example `new Psr16StateStore($yourPsr16Cache)`.
Cache keys use dot-separated PSR-16-safe names (`argus.cb.<namespace>.<route>.fails`,
`.open`, and `.misconfig`), where `<route>` is `evaluate`, `events`, or `netintel` and
`<namespace>` is the first 24 hexadecimal characters of SHA-256 of the base URL, a line
feed and the API key (the digest the Go and .NET SDKs use). Keys contain only
`A-Z a-z 0-9 _ .` (no colons or other PSR-16 reserved characters). Staging and
production, two applications with different keys, or different routes on one shared
cache never trip each other's breaker, and the key itself never appears in the cache.
A store that fails is treated as "breaker closed", and an open period read from a
shared cache is trusted for one hour at most.

`lookup()` uses the public route, which needs no API key: it never consults or opens
the breaker, so a rejected key does not hide it, and a failing lookup does not stop
evaluations.

## API reference

### Evaluations

`evaluateOtpSend(array $params): Decision` and
`evaluateLoginAttempt(array $params): Decision`. All parameters are optional except
the address:

| Key | Type | Notes |
|---|---|---|
| `ip` | string | End user's IPv4 or IPv6 address. Required unless an IP resolver is set. |
| `phone` | string | As typed. Normalized and hashed locally. |
| `phone_country_iso` | string | ISO 3166-1 alpha-2, when you know it. Also used to read a national format. |
| `market_country_iso` | string | Optional ISO 3166-1 alpha-2 country of the business market/flow (strictly opt-in; never derived from `defaultCountryIso` or the phone prefix). Setting `market_country_iso` requires Argus engine `>= v3.1.0`; older engines reject unknown fields with HTTP 422 and the client fails open (`http_422`), disabling protection until the engine is upgraded. |
| `channel` | string | OTP delivery channel. Well-known presets (`Client::CHANNELS`): `sms`, `whatsapp`, `telegram`, `viber`, `voice`, `flashcall`, `push`, `rcs`, `email`, `line`, `zalo`, `wechat`, `kakaotalk`. Any custom lowercase slug matching `^[a-z][a-z0-9_-]{1,31}$` (for example local messengers such as `vk`, `max`, `signal`) is also accepted (trimmed and ASCII-lowercased). Non-legacy channels require Argus engine `>= v3.1.1`; older engines reject them with HTTP 422 and the client fails open (`http_422`). |
| `context` | array | Optional universal lowercase client dimensions (up to 16 key/value pairs, e.g. `['brand' => 'acme', 'flow' => 'signup']`). Trimmed and ASCII-lowercased locally; invalid or sensitive/PII entries are omitted fail-open. Requires Argus engine `>= v3.2.0`. |
| `account_id` | string or int | Your user id or login. Hashed locally. |
| `device_id` | string | App installation or device id. Hashed locally. |
| `event_id` | string | Your correlation id. Generated when omitted. |
| `idempotency_key` | string | Reusing a key within 60 s returns the same decision when the payload matches. Reuse a key **only** for network retries of the exact same attempt — generate a fresh key for every new user click, resend, or cascade step (reusing a key with different attributes returns HTTP `409 Conflict` and fails open). |
| `ja4` | string | TLS JA4 fingerprint from your edge proxy. |
| `attestation` | array | `['status' => 'pass'\|'fail'\|'none', 'provider' => 'app_attest'\|'play_integrity'\|'firebase_app_check'\|'custom', 'verified_at' => ...]` |
| `occurred_at` | int | Unix time of the event. Defaults to now. |

An optional value that is malformed (an invalid channel slug, a broken JA4 string, an
unknown attestation status) is left out of the request rather than allowed to fail
it. An `event_id` or `idempotency_key` that is too long or contains control
characters is replaced by its SHA-256, so the same input still maps to the same key.

`Decision`:

| Method | Returns |
|---|---|
| `getDecision()` | `allow`, `challenge` or `block`. **The only value to enforce.** |
| `isAllow()`, `isChallenge()`, `isBlock()` | bool |
| `getDecisionId()` | string, or `null` when failing open |
| `getRulesetVersion()` | version of the rules that decided, or `null` |
| `getReasons()` | list of reason codes |
| `getShadowDecision()`, `getMatchedRules()` | what rules in shadow mode would have done. Informational only. |
| `isDegraded()`, `getDegradedComponents()`, `getDegradedSignals()` | reduced accuracy indicators |
| `getEnrichment()` | `ip_country_iso`, `asn`, `net_type`, `is_tor` |
| `isFailOpen()`, `getFailOpenReason()` | see the table above |
| `getRaw()`, `toArray()` | the decoded response; the array shape used by the Yii2 component |

### Outcomes

Each takes the decision id (or `null`) and an optional Unix time, and returns an
`EventOutcomeResult` (`isSuccess()`, `isAccepted()`, `isDeduplicated()`,
`isDeferred()`, `getStatusCode()`, `getReason()`). A malformed or non-JSON HTTP 202
response fails with `EventOutcomeResult::REASON_INVALID_RESPONSE` (`invalid_response`)
and counts as a circuit breaker failure.

| Method | Event type | Call it when |
|---|---|---|
| `recordOtpVerify()` | `otp.verify` | the user entered the right code |
| `recordOtpSendFailed()` | `otp.send_failed` | your gateway could not deliver the code |
| `recordLoginSucceeded()` | `auth.login_succeeded` | the login was accepted |
| `recordLoginFailed()` | `auth.login_failed` | the password or code was wrong |
| `recordFraudConfirmed()` | `feedback.fraud_confirmed` | an analyst confirmed fraud |
| `recordFalsePositive()` | `feedback.false_positive` | a blocked or challenged user was legitimate |

Report `otp.verify` reliably. The share of sent codes that get verified is the
strongest signal Argus has against SMS pumping.

### IP intelligence

```php
$intel = $argus->netIntel('2001:db8::1');   // ?Panoptid\Argus\Dto\NetIntel, uses the API key
if ($intel !== null && ($intel->isTor() || $intel->getNetTypeKind() === 'hosting')) {
    // ...
}

$geo = $argus->lookup('203.0.113.7');       // ?array, public route, no API key is sent
$geoRu = $argus->lookup('203.0.113.7', ['locale' => 'ru', 'extended' => true]);
```

`NetIntel` exposes `getCountryIso()`, `getCity()`, `getLatitude()`, `getLongitude()`,
`getAsn()`, `getOrganization()`, `getRegisteredCountry()`, `getNetTypeKind()`,
`isTor()`, `isCloud()`, `getCloudProvider()`, `getPeeringType()`,
`getDegradedSignals()`, `isPrivateIp()` and `toArray()`. Both methods return `null`
for anything that is not an IP address. IPv6 addresses are sent as they are.
`lookup()` accepts optional `'locale'` (string) and `'extended'` (`bool`) options.
Supported `locale` values are case-sensitive: `en`, `de`, `es`, `fr`, `ja`, `pt-BR`,
`ru`, and `zh-CN` (an unsupported locale causes HTTP 400, logs a warning, and returns
`null`).

## Privacy and hashing

What leaves your server in an evaluation:

| Field | Content |
|---|---|
| `entities.phone_hash` | HMAC-SHA256 of the E.164 number |
| `entities.account_hash` | HMAC-SHA256 of the account id |
| `entities.device_hash` | HMAC-SHA256 of the device id |
| `attributes.phone_prefix` | `+` and the first 5 digits (configurable, 2 to 7), and never more than all but the last four digits of the number: `+6831234` sends `+683`. Omitted when fewer than two digits would remain. Argus rejects 8 or more as personal data. |
| `attributes.phone_country_iso` | two-letter country, derived from the number; the `phone_country_iso` you pass is used only when the number does not resolve to a country |
| `attributes.market_country_iso` | optional two-letter country of the business market/flow when explicitly passed (never derived automatically; requires Argus engine `>= v3.1.0`) |
| `attributes.context` | optional universal lowercase client dimensions (up to 16 pairs, sanitized locally; requires Argus engine `>= v3.2.0`) |
| `attributes.channel`, `ip`, `signals.*` | as passed |

The phone number, the account id and the device id themselves are never sent and
never logged. The hashes are keyed with a secret only you hold, so they cannot be
reversed or matched against another customer's data, not even by PanoptID.

### Hashing specification

```text
hash = keyVersion + ":" + hex( HMAC-SHA256( key = hmacSecret, message = kind + ":" + canonical ) )
```

| `kind` | Canonical form |
|---|---|
| `phone` | strict E.164: `+`, a non-zero digit, 6 to 14 more digits |
| `account` | trimmed; ASCII letters `A`-`Z` lower-cased, every other byte untouched |
| `device` | trimmed; case preserved |

Lower-casing is ASCII-only on purpose: it gives the same result under every locale
and on every PHP version. The `kind` prefix keeps a phone hash from ever colliding
with an account hash of the same digits.

Trimming removes space, tab, line feed, carriage return, NUL and vertical tab.

The vectors shared by the PHP, Go, .NET and TypeScript SDKs, for the secret
`argus-example-hmac-secret-change-me` and the key version `v1`:

| `kind` | Input | Hash |
|---|---|---|
| `phone` | `+12025550100` | `v1:06bf8ce17689765d9dde5877a7900c0b3206b4eec711bcad1ed93447e68e0ac5` |
| `account` | `user_42@example.com` | `v1:cd271772dee1fafb508a3abb967eae72dd6d4171d15cb573327a8a9849e5280a` |
| `device` | `dev-9f8e7d6c` | `v1:7dec0f52d9b95fb4ad69a735d617dea3776e6d5cb8b82d688014668d2cc80649` |

More golden vectors, for the secret `argus-php-golden-test-secret`. Any other
implementation (a mobile backend, a data pipeline) must reproduce them exactly:

| `kind` | Input | Canonical | Hash |
|---|---|---|---|
| `phone` | `0812-0000-0123` (ID) | `+6281200000123` | `v1:923fb98cfaf77595120b6d2b1fe09e6f1c58c322e5036ff330a9b3cb00fdd895` |
| `account` | `"  User@Example.COM "` | `user@example.com` | `v1:24363bf60b9ba37e0bcb2951948937c5c5baf68e9f2a58ab066033c1b377c7b5` |
| `device` | `3F2504E0-4F89-11D3-9A0C-0305E82C3301` | unchanged | `v1:abbdffc03dc5b79c796e787ce1c5732ccb59ac0d40ea60e1ab9b0b03fc695a08` |
| `phone`, key version `v2` | `+1 202-555-0123` | `+12025550123` | `v2:6e21befaae1d54878c9f0d410ec6de31bbadc646f17710148b5a2d4bc51147c8` |

Check one without PHP:

```bash
printf '%s' 'phone:+6281200000123' | openssl dgst -sha256 -hmac 'argus-php-golden-test-secret'
```

In PHP use `Panoptid\Argus\Crypto\EntityHasher` (`hashPhone()`, `hashAccount()`,
`hashDevice()`).

**Rotating the secret.** Set a new `hmacSecret` together with the next
`hmacKeyVersion` (`v2`). Hashes of different versions are different entities to
Argus, so velocity history starts again for every user; plan a rotation for a quiet
period. Never reuse a version label for a different secret.

## Phone numbers

The built-in normalizer needs no metadata library and turns what users type into
strict E.164:

- `+62 812-0000-0123`, `0062 812 0000 0123` and `+44 (0) 7700 900123` are understood
  as international numbers, with or without a configured country.
- Digits typed on a Persian, Arabic, Devanagari, Bengali, Thai, Lao, Myanmar, Khmer
  or full-width keyboard are transliterated first.
- Digits without `+` or `00` are read in the country of `phone_country_iso` (or,
  when that is absent, `defaultCountryIso`), in this order:
  1. the national trunk rule of the country: `0812...` with `ID` becomes `+62812...`,
     `0912...` with `VN` becomes `+84912...`;
  2. digits that already start with the calling code of that country (matching its fixed
     national length where known) get a `+`: `6281200000123` with `ID`, `12025550123`
     with `US`;
  3. otherwise, for a country whose national numbers all have one fixed length (the
     NANP, Russia, Kazakhstan, India, Spain and ~25 others), the calling code of that
     country is put in front: `2025550123` with `US` becomes `+12025550123`.

  Another country's calling code is **never** guessed: `2025550123` with `US` is not
  read as Egypt (`+20`), `8123456789` with `ID` is not read as Japan (`+81`), and
  digits that fit none of the three readings give no phone signals.
- "8 followed by ten digits means +7" applies **only** when the country is `RU` or
  `KZ`. Without that restriction Vietnamese (`84...`), Cambodian (`855...`) and
  Chinese (`86...`) numbers written without `+` would be rewritten into Russian ones.
- Without a country, digits without `+` are taken to be international already.

**Pass the exact E.164 number your SMS gateway sends to** whenever you have it. Argus
recognises a phone by the hash of its E.164 form, so the number that receives the OTP
and the number that is evaluated must be the same string.

When the number is valid, the prefix is always sent, and the country is derived from
it with the same table the Argus server uses (including the split of `+1` between the
United States, Canada and the Caribbean, and of `+44` between the United Kingdom and
the Crown Dependencies). The derived country wins over the `phone_country_iso` you
pass, which is sent only when the number resolves to no country. When the number is
not valid, the phone signals are omitted and the evaluation still happens.

For full numbering-plan validation plug in a phone library:

```php
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use Panoptid\Argus\Phone\PhoneNormalizerInterface;

final class LibPhoneNormalizer implements PhoneNormalizerInterface
{
    public function normalize(string $raw, ?string $defaultCountryIso = null): ?string
    {
        try {
            $util = PhoneNumberUtil::getInstance();
            $number = $util->parse($raw, $defaultCountryIso);

            return $util->isValidNumber($number) ? $util->format($number, PhoneNumberFormat::E164) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}

$argus = new Client($config, null, null, $logger, new LibPhoneNormalizer());
// Yii2: 'phoneNormalizer' => new LibPhoneNormalizer()
```

Changing the normalizer can change the E.164 form of some inputs and therefore their
hashes. Do it once, deliberately.

## Logging and secrets

Pass any PSR-3 logger (any `psr/log` version) or a callable as the fourth constructor
argument of `Client`:

```php
$argus = new Client($config, null, null, $logger);
$argus = new Client($config, null, null, static function (string $level, string $message, array $context): void {
    error_log("[$level] $message");
});
```

Without a logger, only `error` records are written, through PHP's `error_log()`.

Whatever the sink, the SDK masks the configured API key and HMAC secret, anything that
looks like a bearer token or an Argus key, formatted or plain phone numbers (9 to 15
digits), and 8+ digit integer context values before a record leaves it. Response bodies
are never logged; of a validation error only the `field:code` pairs are. `Config`,
`EntityHasher`, `LoggerAdapter`, `Client` and the Yii2 component redact their secrets
in `var_dump()` and refuse PHP `serialize()` (`\LogicException`), and secret parameters
are marked `#[\SensitiveParameter]`, so they do not appear in stack traces on PHP 8.2
and later.

In Yii2, also apply the [`maskVars` setting above](#keep-secrets-out-of-yii2-logs).

## argus-doctor

```text
$ ARGUS_API_KEY=... ARGUS_HMAC_SECRET=... vendor/bin/argus-doctor
PanoptID Argus doctor (panoptid/argus-php 1.0.0)
Endpoint: https://api.panoptid.online

[ OK ] php         PHP 8.3.14 (cli)
[ OK ] extensions  ext-curl (libcurl 8.5.0, OpenSSL/3.0.13), ext-json
[ OK ] dns         Asynchronous DNS (threaded resolver): connectTimeoutMs bounds name resolution. A lost DNS packet still fails that call open, because the resolver waits for the timeout of /etc/resolv.conf (5 s by default) before it retries: keep "options timeout:1 attempts:2" there.
[ OK ] tls         TLS 1.2 minimum enforced; TLS 1.3 supported; HTTP/2 supported.
[INFO] keep-alive  PHP older than 8.5: every PHP-FPM request opens a new TCP and TLS connection. The timeouts below account for that.
[ OK ] breaker     APCu is enabled: circuit breaker state is shared between requests.
[ OK ] hmac        HMAC-SHA256 test vector matches the specification.
[ OK ] hmac-secret ARGUS_HMAC_SECRET is set (64 bytes), key version v1.
[ OK ] config      Endpoint https://api.panoptid.online is acceptable.
[ OK ] reachability 20 of 20 cold request(s) answered.
[INFO] latency     Cold request: connect+TLS p50 412 ms, p95 455 ms; total p50 610 ms, p95 668 ms; network round trip ~190 ms.
[ OK ] api-key     API key accepted (/v1/netintel/8.8.8.8 answered 200).
[ OK ] clock       This host is 1 s ahead of the Argus server clock. The limit is 5 minutes.

Recommended timeouts for this host:
  connectTimeoutMs = 700
  timeoutMs        = 1100
  eventsTimeoutMs  = 2200

Result: OK (0 failure(s), 0 warning(s))
```

What it checks:

- PHP version, `ext-curl` with TLS, TLS 1.3 and HTTP/2 support, persistent share
  handles (PHP 8.5), APCu.
- How libcurl resolves host names (threaded, c-ares or synchronous), with the
  `/etc/resolv.conf` advice of [Timeouts](#timeouts).
- The HMAC-SHA256 golden vector, and that your secret is long enough.
- That the endpoint is acceptable (HTTPS) and reachable.
- **Cold request latency**: 20 requests, each on a fresh connection, the way PHP-FPM
  makes them. The recommendation is 1.5 times the 95th percentile, rounded up to
  100 ms and never below the defaults.
- **The API key**, against the read-only route `GET /v1/netintel/8.8.8.8`. Nothing is
  written on the server.
- **Clock skew** against the server's `Date` header. Argus rejects evaluations
  stamped more than 5 minutes off, which would otherwise show up only as silent
  fail-open.

Options: `--base-url=URL`, `--samples=N` (3 to 100), `--no-network`, `--json`,
`--version`, `--help`. Secrets are read from the environment only (`ARGUS_API_KEY`,
`ARGUS_HMAC_SECRET`, `ARGUS_HMAC_KEY_VERSION`, `ARGUS_BASE_URL`) and are never printed.
A refused `--base-url` is printed with its credentials, query and fragment redacted.
`--json` emits the canonical cross-SDK schema v2 (`schema_version: 2`, `sdk`,
`version`, `base_url`, `ok`, `checks`, and optional `latency_ms` and
`recommended_timeouts_ms` objects omitted when network checks are skipped or fail).
In `latency_ms`, `argus-php` emits `cold_connect_p95` and `cold_total_p95` and omits
`keep_alive_p95`, because `argus-doctor` in PHP measures cold connections only.
Exit status: 0 when no check failed, 1 otherwise, 2 on a usage error or when the
report cannot be printed. Run it on the production host, as the user PHP runs as.

## Long-running workers

In queue consumers, RoadRunner, Swoole or FrankenPHP worker mode:

- Create one `Client` and reuse it: the connection stays open and the in-memory
  circuit breaker works.
- With `deferEvents`, call `$argus->flushDeferredEvents()` at the end of each job;
  "end of the PHP request" never comes in a worker. The queue also flushes itself at
  100 entries.
- A process created with `pcntl_fork()` never reuses the connection, the cURL handle
  or the PHP 8.5 persistent share handle of its parent: it notices the new process id
  and opens its own. Creating the `Client` after the fork still costs less.
- A loopback `baseUrl` (`localhost`, `127.0.0.0/8`, `[::1]`) is never sent through a
  proxy from `http_proxy` or `all_proxy`, which would otherwise see the API key over
  plain HTTP.

## Testing your integration

Do not call Argus from your test suite. Either disable the client
(`Config::disabled()`, or `'enabled' => false`), which makes every evaluation an
immediate `allow`, or inject a transport:

```php
use Panoptid\Argus\Transport\Response;
use Panoptid\Argus\Transport\TransportInterface;

final class StubTransport implements TransportInterface
{
    public function request(string $method, string $url, array $headers, ?string $body, int $connectTimeoutMs, int $timeoutMs): Response
    {
        return new Response(200, [], '{"decision":"block","decision_id":"019b1234-5678-7abc-8def-0123456789ab"}');
    }
}

$argus = new Client($config, new StubTransport());
```

## Versioning

This package follows [Semantic Versioning](https://semver.org/). The public API is
everything documented here; classes marked `@internal` (the doctor) may change in a
minor release. See [CHANGELOG.md](CHANGELOG.md).

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md). `composer check` runs the linter, the test
suite and PHPStan.

## Security

Please report vulnerabilities privately, as described in [SECURITY.md](SECURITY.md).

## License

[MIT](LICENSE)
