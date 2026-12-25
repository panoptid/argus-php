# Contributing

Thank you for helping to improve the PanoptID Argus PHP SDK.

## Getting started

```bash
git clone https://github.com/panoptid/argus-php.git
cd argus-php
composer update
composer check        # lint, tests and static analysis
```

`composer check` runs three things, which you can also run one by one:

| Command | What it does |
|---|---|
| `composer lint` | `php -l` on every PHP file |
| `composer test` | PHPUnit 9.6 (`vendor/bin/phpunit`) |
| `composer analyse` | PHPStan, level 8, analysed as PHP 7.4 |

The test suite needs no network access and no credentials. The transport tests start
PHP's built-in web server on a loopback port; they are skipped where that is not
possible. Enable APCu for the command line (`apc.enable_cli=1`) to run the APCu store
test as well.

Continuous integration runs the suite on PHP 7.4, 8.0, 8.1, 8.2, 8.3, 8.4 and 8.5.

## Rules of this code base

These are enforced by `tests/ArchitectureTest.php` and `tests/RepositoryHygieneTest.php`,
so a violation fails the build.

**Compatibility**

- The code must run on PHP 7.4 and stay free of deprecations on the newest PHP.
  No union types, `mixed`, `match`, `readonly`, enums, constructor promotion,
  nullsafe operator, named arguments or `str_contains()`-style functions.
- No trailing comma in a parameter list or in a closure `use` list.
- A nullable parameter is always written `?Type $name = null`.
- `#[\SensitiveParameter]` goes on a line of its own. On PHP 7.4 it is a comment that
  runs to the end of the line.
- `curl_close()` only inside `if (PHP_VERSION_ID < 80000)`. Never `is_resource()` on a
  cURL handle.

**Dependencies**

- No runtime dependency besides `ext-curl` and `ext-json`. PSR interfaces are consumed
  by duck typing and named in PHPDoc only.
- Nothing outside `src/Yii2/` may reference Yii2, and nothing outside `src/Yii3/` may
  reference a `yiisoft/*` package.

**Behaviour**

- Fail open. A public method that talks to Argus must catch `\Throwable` and return
  the safe value. Configuration errors are the only exceptions, and they are thrown
  when the client is built.
- Never log or send a phone number, an account id, a device id, a secret or a response
  body.
- Only fields defined by the API contract may be sent; the server rejects unknown ones.

**Public repository hygiene**

- Use `https://api.panoptid.online` or `*.example.com` for endpoints, RFC 5737
  addresses (`192.0.2.0/24`, `198.51.100.0/24`, `203.0.113.0/24`) for IP examples,
  and obviously synthetic phone numbers.
- Never commit a real credential, a private host name, a server address, a home
  directory path or data of a real person, not even in a test or a commit message.

## Updating the phone prefix tables

`src/Phone/DialCodeMap.php` and `tests/fixtures/dial_code_tables.json` are generated
from the canonical E.164 dial-code fixture (`dial_codes.json`) published with the
Argus API contract, so that both sides resolve a country from a prefix identically.
Do not edit them by hand. With a copy of `dial_codes.json`:

```bash
php tools/sync-dial-code-map.php path/to/dial_codes.json
composer test
```

`tests/fixtures/phone_country_cases.json` mirrors the shared contract test cases;
update it together with the tables.

## Changing the hashing or normalization rules

Hashes are identifiers that Argus accumulates history for. A change that alters the
hash of an existing input (canonicalization, normalization, the HMAC message format)
silently resets that history for every integration. Such a change needs a major
version, a changelog entry and new golden vectors in `tests/EntityHasherTest.php` and
the README.

## Pull requests

- Branch from `master`; never commit to it directly.
- Add or update tests with every behaviour change, and a `CHANGELOG.md` entry under an
  `Unreleased` heading.
- Keep one topic per pull request. Conventional commit prefixes (`feat:`, `fix:`,
  `docs:`, `chore:`) are appreciated.
- All CI checks must pass.

## Reporting bugs

Open an issue with the SDK version, the PHP version, the framework and its version,
and the output of `vendor/bin/argus-doctor --no-network`. Remove secrets, phone
numbers and customer data first. For security problems follow
[SECURITY.md](SECURITY.md) instead.
