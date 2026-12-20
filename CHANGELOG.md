# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and
this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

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

[1.0.0]: https://github.com/panoptid/argus-php/releases/tag/v1.0.0
