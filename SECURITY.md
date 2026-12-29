# Security policy

## Supported versions

| Version | Supported |
|---|---|
| 3.x | yes |
| 2.x | no |
| 1.x | no |

Security fixes are released as patch versions of the latest minor release.

## Reporting a vulnerability

**Please do not report security vulnerabilities through public GitHub issues.**

Instead, please report them privately using one of the following channels:

1. **GitHub Security Advisories (preferred):** Open a private vulnerability report
   directly in this repository under the
   [Security tab](https://github.com/panoptid/argus-php/security)
   (**Security → Advisories → Report a vulnerability**).
2. **Email:** Send the report to
   [security@panoptid.online](mailto:security@panoptid.online). This address is
   reserved for vulnerability reports.

See also the organization-wide security policy in
[`panoptid/.github/SECURITY.md`](https://github.com/panoptid/.github/blob/main/SECURITY.md).

Please do not submit security reports through the pilot request form on
panoptid.online.

Include, as far as you can:

- the SDK version, the PHP version and the framework in use;
- what an attacker can do and what is needed to do it;
- a minimal reproduction.

Never include a real API key, HMAC secret, phone number or customer data. If a
credential was exposed, rotate it first.

### Response expectations

- Acknowledgement within **48 hours**
- Coordinated disclosure once a fix and release are available (and credit in the
  release notes unless you prefer otherwise)

## Scope

In scope: this package, meaning the client, the Yii2 and Yii3 adapters and the
`argus-doctor` command. Examples of what we want to hear about:

- a way to make the SDK send or log a phone number, an account id, a device id, the
  API key or the HMAC secret;
- request smuggling, header injection or server-side request forgery through any
  value a caller may pass;
- a way to make the SDK follow a redirect, skip TLS verification or send the API key
  to a host other than the configured endpoint;
- a way to make a public method throw or block beyond its timeout, turning an Argus
  outage into an outage of the application.

Out of scope here: the Argus service itself and the PanoptID websites. Report those
privately to [security@panoptid.online](mailto:security@panoptid.online) or follow the
organization security policy in
[`panoptid/.github/SECURITY.md`](https://github.com/panoptid/.github/blob/main/SECURITY.md).

## What the SDK does to protect you

- Identifiers are hashed on your server with HMAC-SHA256 and a secret only you hold.
- HTTPS is mandatory (plain HTTP only for loopback addresses), certificates and host
  names are always verified, TLS 1.2 is the minimum, redirects are never followed.
- IP addresses are validated before they are placed in a URL; header values with
  control characters are dropped; over-long or unsafe idempotency keys and event ids
  are replaced by their SHA-256.
- Secrets are masked in log records, in `var_dump()` output and, on PHP 8.2 and later,
  in stack traces; secret-bearing objects refuse PHP serialization (`serialize()`).

## Your part

- Keep `ARGUS_API_KEY` and `ARGUS_HMAC_SECRET` out of version control and out of logs.
  In Yii2, add them to `maskVars` of every log target (see the README).
- Generate the HMAC secret yourself, with at least 32 random bytes
  (`openssl rand -hex 32`), and never share it, not even with PanoptID.
- Pass the end user's real IP address, resolved through a trusted-proxy configuration,
  never a client-supplied header taken at face value.
