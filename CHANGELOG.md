# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and
this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [3.0.1] - 2026-12-30

### Changed

- Updated `SECURITY.md` to list `3.x` as the active supported major version (with
  `2.x` and `1.x` marked unsupported) and added a test asserting `SECURITY.md` stays
  in sync with `Client::VERSION`.
- Clarified the `README.md` circuit breaker table for other 4xx responses (`422`,
  `409`) to document that they reset the failure streak and close a half-open probe
  (ignored while the breaker is actively open).

### Security

- `Doctor::run()` and `Doctor::probe()` now redact accepted display `baseUrl` values
  (masking `arg_*` tokens, configured secrets and terminal control/Bidi sequences) in
  `baseUrl` / `base_url`, `config` and `reachability` output while keeping the raw
  normalized URL for HTTP probes.

## [3.0.0] - 2026-12-29

### Added

- Optional `$options` parameter on `Client::lookup(string $ip, array $options = [])` and
  `Yii2\ArgusClient::lookup(string $ip, array $options = [])` supporting `'locale'`
  (validated BCP-47 tag; server supports `en`, `de`, `es`, `fr`, `ja`, `pt-BR`, `ru`,
  `zh-CN`, case-sensitive; HTTP 400 responses such as unsupported locales log a warning
  and return `null`) and `'extended'` (`bool` -> `extended=1`).
  **Subclass compatibility note:** adding an optional parameter to a non-final method
  causes a signature compatibility error on PHP 8+ (warning on PHP 7.4) for custom
  subclasses overriding `lookup(string $ip)`. If you subclass `Client` or
  `Yii2\ArgusClient` and override `lookup()`, update the signature to
  `lookup(string $ip, array $options = []): ?array`.
- `--version` option on `bin/argus-doctor` printing `argus-doctor <version>`.
- `Decision::REASON_INTERNAL_ERROR` (`'internal_error'`), `Decision::isValidAction()`,
  `EventOutcomeResult::REASON_INTERNAL_ERROR` (`'internal_error'`),
  `EventOutcomeResult::REASON_INVALID_RESPONSE` (`'invalid_response'`), and
  `EventOutcomeResult::fromResponse()`.

### Changed

- **Breaking (telemetry/wire reason value):** Fail-open / error reason for unexpected
  internal exceptions changed from `'exception'` to `'internal_error'`
  (`Decision::REASON_INTERNAL_ERROR`, `EventOutcomeResult::REASON_INTERNAL_ERROR`) to
  match the Go, TypeScript and .NET SDKs. `Decision::REASON_EXCEPTION` and
  `EventOutcomeResult::REASON_EXCEPTION` are kept as deprecated aliases pointing to
  `REASON_INTERNAL_ERROR` (`'internal_error'`).
- **Breaking (`argus-doctor --json`):** `argus-doctor --json` (`Doctor::toJson()`) now
  emits the canonical cross-SDK JSON schema v2 (`schema_version: 2`, `sdk: "argus-php"`,
  `version`, `base_url`, `ok`, `checks`, and optional `latency_ms` and
  `recommended_timeouts_ms` objects omitted when null). In `latency_ms`, `argus-php`
  emits `cold_connect_p95` and `cold_total_p95` and omits `keep_alive_p95` because
  `argus-doctor` in PHP measures cold connections only.
- Aligned `SECURITY.md` with the organization security policy (GitHub Security
  Advisories and `security@panoptid.online`, no public-issue fallback, 48-hour
  acknowledgement SLA).
- Hardened CI workflow with `composer update --no-scripts`, `composer audit`, a
  `--prefer-lowest` dependency floor leg on PHP 7.4, and a non-APCu
  (`apc.enable_cli=0`) test run.

### Fixed

- `POST /v1/events` HTTP 202 now decodes and validates the JSON body: non-JSON or
  malformed 202 responses fail with `EventOutcomeResult::REASON_INVALID_RESPONSE` and
  record a breaker failure, while valid `{"accepted": false}` responses honestly return
  `isAccepted() === false`.
- `POST /v1/evaluate` HTTP 200 now rejects empty or unknown `decision` verdicts (`""`,
  `"foo"`, anything outside `allow`/`challenge`/`block`) by returning a fail-open
  `Decision` (`isFailOpen() === true`, reason `invalid_response`) while recording a
  circuit breaker success so a half-open breaker recovers cleanly without tripping.
- `CurlTransport` now clears response headers on each `HTTP/` status line (preventing
  `100 Continue` / `1xx` interim header leakage) and aborts transfers whose cumulative
  response headers exceed 64 KiB (`65536` bytes) or `256` lines.
- `LoggerAdapter` now sorts configured secrets longest-first (preventing overlapping
  prefix secrets from leaving suffixes unredacted), redacts formatted phone numbers and
  hyphen-preceded digit runs, and redacts 8+ digit integer/float context values while
  keeping small numeric fields (status codes, timeouts, counts) intact.
- `Doctor::probe()` now parses HTTP `Date` headers via `DateTimeImmutable::createFromFormat`
  without PHP warnings and sanitizes transport error strings.

### Security

- Implemented `__serialize()` and `__unserialize()` throwing `\LogicException` on
  `Config`, `EntityHasher`, `LoggerAdapter`, `Client` and `Yii2\ArgusClient` to prevent
  cleartext credential leakage via PHP `serialize()`.
- Added `#[\SensitiveParameter]` to `Client::resolveIp()`, `Client::scalarString()` and
  `ContextSanitizer::sanitize()`.
- Hardened `bin/argus-doctor` to strip option values after `=` and strip terminal
  escape/control/Bidi sequences before echoing unknown options to STDERR, and hardened
  `Doctor::redactUrl()` against C1 controls, Bidi overrides and `arg_*` tokens.

## [2.3.0] - 2026-12-27

### Added

- `breakerMisconfigurationThreshold` (`ARGUS_BREAKER_MISCONFIGURATION_THRESHOLD`, default
  `2`, clamped `1..1000`) and `breakerMaxRetryAfter` (`ARGUS_BREAKER_MAX_RETRY_AFTER`,
  default `30` s, clamped `1..300` s) configuration options on `Config`, `Yii2\ArgusClient`,
  and Yii3 `config/params.php`.
- Optional `$route` parameter on `Client::getCircuitBreaker(string $route = CircuitBreaker::ROUTE_EVALUATE)`
  to inspect per-route circuit breakers (`evaluate`, `events`, `netintel`).
- Optional `AtomicStateStoreInterface` (extending `StateStoreInterface`) implemented by
  `ApcuStateStore` via `apcu_add()`, `apcu_inc()` and `apcu_cas()`, plus
  `CircuitBreaker::allowRequest()`, `CircuitBreaker::getProbeKey()`,
  `CircuitBreaker::MAX_FAILURE_COUNT` and `CircuitBreaker::PROBE_LEASE_SECONDS`, to provide
  atomic failure/misconfiguration counting, monotonic open-window updates and a single-winner
  half-open probe lease (`argus.cb.<namespace>.<route>.probe`) across PHP-FPM workers while
  preserving full backwards compatibility with plain `StateStoreInterface` implementations.

### Changed

- Circuit breakers are now isolated per route (`evaluate`, `events`, `netintel`) with
  PSR-16-safe dot-separated cache keys (`argus.cb.<namespace>.<route>.fails`, `.open`,
  `.misconfig`, `.probe`), so rate limits or failures on `/v1/netintel` or `/v1/events`
  never open or reset the `/v1/evaluate` breaker, and `202` responses on `/v1/events`
  never reset `/v1/evaluate` failure streaks.
- HTTP 429 `Retry-After` backoff now defaults to a 30-second cap (configurable via
  `breakerMaxRetryAfter`, previously hard-coded at 300 s).
- HTTP 401/403/404 responses now require 2 consecutive failures by default (configurable
  via `breakerMisconfigurationThreshold`) before opening a route's circuit breaker.
- Updated `tools/sync-dial-code-map.php` and `CONTRIBUTING.md` to sync dial-code tables
  from the canonical language-neutral `dial_codes.json` contract fixture.

### Fixed

- `Yii2\ArgusClient::hmacEntity()` now delegates credential validation to `EntityHasher`
  and never silently hashes with an empty secret or invalid `hmacKeyVersion`. When
  the component is enabled and `strictConfig` is `true`, invalid credentials throw
  `yii\base\InvalidConfigException`; when enabled with `strictConfig` `false`, the
  configuration error is logged and an empty string is returned; when `enabled` is
  `false`, an empty string is returned without throwing or logging even if `strictConfig`
  is `true`.
- Clamped corrupt negative and overflowing (`PHP_INT_MAX`) failure and misconfiguration
  counts in `CircuitBreaker`, `ApcuStateStore`, `Psr16StateStore` and `YiiCacheStateStore`
  so negative cache values cannot suppress opening and increments never overflow to float.
- Prevented concurrent shorter `CircuitBreaker::open()` calls from shortening an active
  longer open window or its half-open TTL, and prevented in-flight `recordSuccess()` calls
  arriving while a breaker is actively open from clearing the active open window.

## [2.2.0] - 2026-12-22

### Added

- Optional `context` (`array<string|int, mixed>`) parameter on `evaluateOtpSend()`,
  `evaluateLoginAttempt()`, `evaluate()`, and `Yii2\ArgusClient` for universal lowercase
  client dimensions (`attributes.context`, max 16 pairs). Locally casts integer keys,
  ASCII-trims/lowercases, strips invalid or sensitive/PII entries with `\A...\z` anchoring
  without logging key names, and omits empty `context`/`attributes` so JSON arrays never
  leak as `[]`. Requires Argus engine `>= v3.2.0`.

## [2.1.0] - 2026-12-22

### Changed

- Updated `Client::CHANNELS` to the well-known OTP delivery channels (`sms`, `whatsapp`,
  `telegram`, `viber`, `voice`, `flashcall`, `push`, `rcs`, `email`, `line`, `zalo`,
  `wechat`, `kakaotalk`), removing the non-delivery `web` and `mobile` presets.
- `evaluateOtpSend()`, `evaluateLoginAttempt()`, and `evaluate()` now accept any
  channel slug matching `^[a-z][a-z0-9_-]{1,31}$` (after trimming and ASCII
  lowercasing), including custom local messengers (e.g. `vk`, `max`, `signal`) and
  legacy wire values such as `web`. Malformed slugs remain fail-open and are omitted
  from `attributes`. Non-legacy channels require Argus engine `>= v3.1.1`.

## [2.0.0] - 2026-12-21

### Changed

- **Breaking (Yii2 only):** `Panoptid\Argus\Yii2\ArgusClient::$defaultCountryIso` now
  defaults to `null` instead of `'RU'`, matching `Config`, Yii3, and the Go and .NET
  SDKs. E.164 numbers and international digits without `+` now work out of the box in
  multi-country apps. If your Yii2 application passes national Russian numbers without
  `+` (such as `89001234567`), set `'defaultCountryIso' => 'RU'` explicitly in the
  component configuration.

### Added

- Multi-country (`market_country_iso`) code examples for Plain PHP, Yii2, and Yii3 in
  the README.

## [1.2.0] - 2026-12-21

### Added

- Optional `market_country_iso` parameter on `evaluateOtpSend()`, `evaluateLoginAttempt()`
  and `evaluate()` (normalized uppercase ISO 3166-1 alpha-2, strictly opt-in and never
  derived from `defaultCountryIso` or `DialCodeMap`). Setting `market_country_iso`
  requires Argus engine `>= v3.1.0`.

## [1.1.0] - 2026-12-21

### Added

- `strictConfig` option of the Yii2 component and param of the Yii3 factory (default
  `false`). Set it to `true` to throw `InvalidConfigException` for an invalid
  configuration, as before.
- `DialCodeMap::callingCodes()`: the calling codes of a country, from the server
  tables.
- `CircuitBreaker::namespaceFor()` and `CircuitBreaker::MAX_OPEN_SECONDS`.
- `argus-doctor` reports how libcurl resolves host names (threaded resolver, c-ares
  or synchronous) and gives `/etc/resolv.conf` timeout advice; the README documents
  it under Timeouts.
- The HMAC golden vectors shared with the Go and .NET SDKs are part of the test suite
  and the README.

### Changed

- Yii2 and Yii3 build the client lazily, inside the first request that needs it. An
  invalid configuration there (a missing API key or HMAC secret, a plain `http://`
  endpoint, an unknown option) no longer throws, which turned that request into an
  HTTP 500. It is logged at `error` level and the client fails open until the
  configuration is fixed. In Yii3, an object passed as `cache` that is not a PSR-16
  cache is logged and ignored.
- Phone numbers written without `+` or `00` are read only in the known country
  (`phone_country_iso`, else `defaultCountryIso`): its trunk rule first, then digits
  that already start with its calling code (with a length check where fixed), then,
  for countries with a fixed national length (NANP, Russia, Kazakhstan, India, Spain
  and ~25 others — aligned with the Go and .NET SDKs), as a national number without
  trunk prefix. Another country's calling code is never guessed: `2025550123` with
  `US` is `+12025550123` (it was `+2025550123`, Egypt), `8123456789` with `ID` is
  refused rather than read as Japan (`+81`). Digits that fit none of these readings
  give no phone signals. Without a known country, digits are still read as an
  international number. Some inputs therefore get a different E.164 form, and so a
  different hash; with the Yii2 default `RU`, a foreign number typed without `+` no
  longer produces phone signals.
- `phone_country_iso` is derived from the phone number first; the value passed by the
  caller is the fallback, as in the Go and .NET SDKs.
- The circuit breaker is namespaced by SHA-256 of the base URL and the API key (24
  hexadecimal characters, as in Go and .NET) instead of SHA-1 of the base URL, so two
  applications with different keys on one shared cache no longer share a breaker.
  Existing breaker state is forgotten once on upgrade.
- `lookup()` (the public route, which needs no API key) no longer consults or opens
  the circuit breaker, as in Go and .NET.
- Deferred outcomes that fail with a transport error are retried once, and every
  flush that drops outcomes logs one `warning` with their count.

### Fixed

- `phone_prefix` never exposes more than all but the last four digits of the number:
  `+6831234` sends `+683`, and the prefix is omitted when fewer than two digits would
  remain.
- `argus-doctor --json` reports an encoding failure on standard error with exit
  status 2 instead of printing an empty line, and replaces invalid UTF-8 in the report.

### Security

- An open period read from a shared cache is trusted for one hour at most, and
  `CircuitBreaker::open()` caps its argument at one hour, so a corrupt or hostile
  cache entry cannot disable Argus for longer.
- The cURL transport never sends a loopback endpoint (`localhost`, `127.0.0.0/8`,
  `[::1]`) through a proxy from the environment.
- A process created by `pcntl_fork()` never reuses the cURL handle, the connection or
  the persistent share handle of its parent.
- JSON responses are decoded with a nesting limit of 16.
- `argus-doctor` redacts credentials, the query and the fragment of a refused base
  URL before printing it.
- GitHub Actions are pinned to full commit SHAs, and checkout does not persist the
  token.

## [1.0.1] - 2026-12-20

### Fixed

- Cleaned up test hygiene literals in `tests/RepositoryHygieneTest.php`.

## [1.0.0] - 2026-12-20

First public release of `panoptid/argus-php`.

### Added

- Framework-agnostic `Panoptid\Argus\Client` for `POST /v1/evaluate`, `POST /v1/events`,
  `GET /v1/netintel/{ip}` and `GET /lookup/{ip}`, with typed results (`Decision`,
  `EventOutcomeResult`, `NetIntel`).
- Immutable `Config` with validation at construction time, `Config::fromEnv()` for
  `ARGUS_*` environment variables and `Config::disabled()`.
- Fail-open contract: no evaluation, outcome or lookup method throws or waits longer
  than its timeout, whatever fails (network, Argus, cache, logger, or an error handler
  that turns warnings into exceptions).
- Circuit breaker shared by all API calls, namespaced by endpoint, with APCu,
  in-memory, PSR-16, Yii2 cache and null state stores. It opens immediately, with an
  `error` log record, on 401, 403 and 404, and honours `Retry-After` on 429.
- Local HMAC-SHA256 hashing of phone numbers, account ids and device ids
  (`EntityHasher`) with published golden vectors.
- Dependency-free phone normalizer: international and `00` prefixes, national trunk
  prefixes of more than sixty countries, and transliteration of Persian, Arabic,
  Devanagari, Bengali, Thai, Lao, Myanmar, Khmer and full-width digits.
  `PhoneNormalizerInterface` allows plugging in a phone library.
- `DialCodeMap`, generated from the Argus server tables, resolving a country from a
  phone prefix exactly like the server does.
- Yii2 application component `Panoptid\Argus\Yii2\ArgusClient`, drop-in compatible
  with the single-file `common\components\ArgusClient`.
- Yii3 integration: `Panoptid\Argus\Yii3\ArgusFactory` plus `config/params.php` and
  `config/di.php` for `yiisoft/config`, using PSR-11, PSR-16 and PSR-3 by duck typing.
- `argus-doctor` command: environment checks, cold HTTPS latency measurement with a
  timeout recommendation, API key check, HMAC test vector and clock skew guard.
- Opt-in `deferEvents`: outcome reports are sent after the response has been
  delivered to the user.
- Persistent cURL share handles on PHP 8.5 and later.

### Changed (compared with the single-file Yii2 component)

- Default timeouts are 300 ms (connect), 500 ms (evaluation) and 1000 ms (outcomes)
  instead of 50 / 80 / 150 ms. Timeouts are clamped to 20..10000 ms and zero is never
  passed to cURL.
- The default `baseUrl` is `https://api.panoptid.online`. Plain HTTP is refused except
  for loopback addresses.
- `phone_prefix` is sent whenever the phone number is valid, also when no country is
  known.
- "8 followed by ten digits means +7" applies only to `RU` and `KZ`. The core client
  has no default country; the Yii2 component keeps `RU`.
- The circuit breaker also covers `POST /v1/events`, and its cache keys are namespaced
  by endpoint.
- Evaluation results contain the additional key `ruleset_version`.

### Security

- Redirects are never followed, TLS 1.2 is the minimum, certificates are always
  verified.
- IP addresses are validated before they are placed in a URL path.
- `Idempotency-Key` and `event_id` values that contain line breaks or exceed 128
  bytes are replaced by their SHA-256.
- Secrets are redacted from logs, `var_dump()` output and, on PHP 8.2 and later,
  stack traces (`#[\SensitiveParameter]`).

[Unreleased]: https://github.com/panoptid/argus-php/compare/v3.0.1...HEAD
[3.0.1]: https://github.com/panoptid/argus-php/compare/v3.0.0...v3.0.1
[3.0.0]: https://github.com/panoptid/argus-php/compare/v2.3.0...v3.0.0
[2.3.0]: https://github.com/panoptid/argus-php/compare/v2.2.0...v2.3.0
[2.2.0]: https://github.com/panoptid/argus-php/compare/v2.1.0...v2.2.0
[2.1.0]: https://github.com/panoptid/argus-php/compare/v2.0.0...v2.1.0
[2.0.0]: https://github.com/panoptid/argus-php/compare/v1.2.0...v2.0.0
[1.2.0]: https://github.com/panoptid/argus-php/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/panoptid/argus-php/compare/v1.0.1...v1.1.0
[1.0.1]: https://github.com/panoptid/argus-php/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/panoptid/argus-php/releases/tag/v1.0.0
