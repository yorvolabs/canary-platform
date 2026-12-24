# Authentication

Every Canary endpoint requires a bearer token. Each token has a scope that grants access to one endpoint group; the `ADMIN` token grants access to all of them. Before the token is checked, each request also has to pass the HTTPS requirement (in production), the IP allowlist and the rate limit.

The one opt-in exception is [public liveness](#public-liveness): with `CANARY_PUBLIC_LIVENESS=true`, `GET`/`HEAD /{prefix}/health/live` answers without a token.

All settings mentioned here are listed in [Configuration](configuration.md).

## Token scopes

| Scope | Env var | Endpoints | Changes state? |
|---|---|---|---|
| `MONITORING` | `CANARY_TOKEN_MONITORING` | `/health/*` | No |
| `CACHE` | `CANARY_TOKEN_CACHE` | `/cache/*` | Yes |
| `DIAGNOSTICS` | `CANARY_TOKEN_DIAGNOSTICS` | `/diag/*` | No |
| `DEPLOY` | `CANARY_TOKEN_DEPLOY` | `/deploy/*` | Yes |
| `MAIL` | `CANARY_TOKEN_MAIL` | `/mail/*` | Sends one mail to the configured address |
| `ADMIN` | `CANARY_TOKEN_ADMIN` | All of the above | Yes |

Scopes are not hierarchical: a `CACHE` token cannot call `/diag/*`, and the other way round. Only `ADMIN` crosses scope boundaries. One endpoint requires `ADMIN` itself: `POST /cache/adapters` answers `403` to a `CACHE` token (see [API Reference](api-reference.md#cache-endpoints)).

## Bearer scheme

Send the token in the `Authorization` header of every request:

```
Authorization: Bearer <token>
```

The header must start with exactly `Bearer ` (capital B, one space). There is no fallback to query parameters or cookies, so tokens do not end up in access logs or browser history.

## Token requirements

- At least **64 characters**, and random: generate them (commands below), 32 random bytes, hex-encoded. Length is enforced; a token that looks hand-made (fewer than 8 distinct characters, or a repeated 8-character sequence) is reported by the `token_strength` configuration check in `/diag/config` and on the admin dashboard, but still accepted.
- A setting can hold several tokens, comma-separated (for [rotation](#token-rotation)); each of them is accepted for its scope.
- Tokens are stored as plain strings, in environment variables or in Shopware's `system_config` table.
- Canary compares the presented token with every configured token, using `hash_equals()` over SHA-256 digests and without stopping at the first match. This is designed to avoid timing differences; it has not been measured.

Generate a token with:

```bash
# Shopware plugin (also prints the token's fingerprint):
bin/console canary:token:generate <scope>
# any shell:
php -r "echo bin2hex(random_bytes(32)) . PHP_EOL;"
```

## Authentication flow

Every main request whose path starts with `/{prefix}/` passes through `RequestGuardSubscriber`, a Symfony `kernel.request` subscriber at priority 256. It runs these checks in order; the first one that fails decides the response.

| # | Check | Fails when | Response |
|---|---|---|---|
| 1 | **Route group** | The path matches no endpoint group (`/health/`, `/cache/`, `/diag/`, `/deploy/`), or its group is disabled in `CANARY_FEATURES` | `404 Not Found` (same response for both; not audited) |
| 2 | **HTTPS** | `APP_ENV` is `prod` and the request is not secure | `403 Forbidden` |
| 3 | **IP allowlist** | `CANARY_ALLOWED_CIDRS` is set and the client IP is not in it | `403 Forbidden` |
| 4 | **Rate limit** | The client IP (IPv6: its /64) has used up the limit of the endpoint group | `429 Too Many Requests` with `Retry-After` |
|   |  | The rate limiter cannot use its storage | `/health/*`: allowed; other groups: `503 Service Unavailable` |
| 5 | **Token** | No `Authorization: Bearer` header, or an empty token | `401 Unauthorized` |
|   |  | Neither a token for the scope nor an `ADMIN` token is configured | `503 Service Unavailable` |
|   |  | The token matches no configured token | `401 Unauthorized` |
|   |  | The token matches a configured token whose scope does not cover the endpoint | `403 Forbidden` |

Every `401` carries `WWW-Authenticate: Bearer` (RFC 9110 §15.5.2, RFC 6750 §3).

A request that passes all checks goes to the controller, which decides the status. Passing the guard does not mean `200`: for example, `/health/ready` answers `503` when a health check fails.

Points worth knowing:

- **Failed attempts count toward the rate limit.** The rate limit runs before the token check, so every request that passes the allowlist uses one request of the limit for its group and IP, whether its token is right or wrong. Once an IP gets `429`, all its requests in that group are refused until the window frees up, whatever the token.
- **The allowlist runs before the rate limit.** Requests from IPs outside the allowlist are refused without touching the rate limiter: they create or update no rate-limit state. Public liveness skips the allowlist but keeps no rate-limit state either (see below).
- **What the `404` does and does not hide.** A disabled group and a path that matches no group get the same `404`, so a caller cannot tell them apart, and code in a disabled group is never reached. It does not hide which groups are enabled (an enabled group answers `401` without a token), nor that Canary is installed: the `404` is Canary's own JSON error with `X-Canary-RequestId`, not the host application's error page.
- **`ADMIN` satisfies every scope.** All other scopes are matched exactly.

### Public liveness

With `CANARY_PUBLIC_LIVENESS=true` (off by default), `GET` or `HEAD` on exactly `/{prefix}/health/live` skips checks 2 to 5: it needs no token, works over plain HTTP, ignores the IP allowlist and is not rate limited.

Check 1 still applies. It keeps no rate-limit state, since it does no work and always gives the same answer. Passed public liveness requests are not audited. See [Configuration: Probes](configuration.md#probes).

### Audit coverage

Every main request that passes check 1 produces exactly one audit record:

- A refused request is recorded when the guard refuses it, with the guard's status code. Its `scope` is `null`, because no token has been accepted.
- A request that passes every check is recorded on `kernel.response`, with the status of the response actually sent: the controller's status, or the error response's status if the controller threw.

Not audited:

- `404`s from check 1 (paths that match no group and paths in a disabled group).
- Passed [public liveness](#public-liveness) requests.
- Sub-requests: the guard only inspects main requests, so a sub-request is neither checked nor recorded.
- A passed request for which the kernel never dispatches `kernel.response`, for example after a fatal PHP error.

## IP allowlist

Set `CANARY_ALLOWED_CIDRS` (admin key `allowedCidrs`) to a comma-separated list of CIDR ranges:

```dotenv
CANARY_ALLOWED_CIDRS=10.0.0.0/8,172.16.0.0/12,::1/128
```

- IPv4 and IPv6 ranges are supported. Each entry needs a prefix length; a malformed entry is a configuration error.
- An empty value (the default) allows every IP.
- In production, set it to the egress ranges of your monitoring and CI systems. Token authentication alone is acceptable where IP addresses are unreliable (for example some shared hosting), but the allowlist adds a second layer.

## Trusted proxies

Canary takes the client IP and the HTTPS state from Symfony's `Request::getClientIp()` and `Request::isSecure()`. Behind a reverse proxy, load balancer or CDN, Symfony uses the `X-Forwarded-*` headers only if the proxy is configured as trusted (`framework.trusted_proxies` and `framework.trusted_headers`; see the Symfony documentation on running behind a load balancer or reverse proxy).

If the proxy is not trusted:

- The client IP is the proxy's IP. The IP allowlist and the rate limit then apply to the proxy, so all clients share its allowlist entry and its rate-limit bucket.
- A request that reached the proxy over HTTPS but is forwarded over plain HTTP counts as not secure, and is refused with `403` when `APP_ENV` is `prod`.

Trust only the proxies you run: a trusted proxy's `X-Forwarded-For` header decides the client IP that Canary checks.

## HTTPS enforcement

When `APP_ENV` is `prod` (or unset), any request that is not HTTPS is refused with `403 Forbidden` before the token is checked, so bearer tokens are not sent in plain text. Public liveness is the only exception.

With any other `APP_ENV` value (`dev`, `test`, ...), HTTP is allowed, which is useful for local development. **Do not run a production server with an `APP_ENV` other than `prod`.**

## Rate limiting

Rate limits apply per client IP (IPv6: per /64 network) and endpoint group, over a sliding 60-second window:

| Group | Endpoints | Setting | Default |
|---|---|---|---|
| health | `/health/*` | `CANARY_RATE_LIMIT_HEALTH` | 60 per minute |
| mutation | `/cache/*`, `/diag/*`, `/deploy/*`, `/mail/*` | `CANARY_RATE_LIMIT_MUTATION` | 10 per minute |

Public liveness is not rate limited. A refused request gets `429` with `Retry-After: <seconds>`. Storage, cleanup and the per-group bucket cap of the default rate limiter are described in [Configuration: Rate limiting](configuration.md#rate-limiting).

## Security headers

Every response Canary builds (guard refusals and endpoint responses) includes:

```
X-Canary-RequestId: canary-<16 hex characters>
X-Content-Type-Options: nosniff
Cache-Control: no-store, private
```

JSON responses also carry the request ID in the body (`meta.request_id`).

## Audit logging

Requests are written to the `canary_audit` Monolog channel; [Audit coverage](#audit-coverage) lists which ones. The Shopware plugin writes this channel to `var/log/canary_audit.log` (no rotation by default; see [Audit log rotation](configuration.md#audit-log-rotation)).

If a record cannot be written (for example the log file is not writable), the request is answered as usual and the failure is written to PHP's error log as `[canary] Audit record could not be written (…)`. Watch for that message, since such requests are missing from the audit log.

Each entry has a message such as `[canary] GET /canary/health/ready → HTTP 200` and these fields:

| Field | Content |
|---|---|
| `timestamp` | Time of the request (ISO 8601) |
| `ip` | Client IP |
| `scope` | Scope of the token that authenticated the request; `null` for refused requests |
| `endpoint` | Request path |
| `method` | HTTP method |
| `status_code` | Response status; for passed requests, the status actually sent |
| `duration_ms` | Duration in milliseconds |
| `failure_reason` | Why the guard refused the request (see below); `null` for passed requests |
| `token_fingerprint` | First 12 hex characters of the SHA-256 hash of the token that authenticated the request; `null` for refused requests |

The fingerprint identifies a token without revealing it; `bin/console canary:token:generate` prints it for a new token. Tokens themselves are never written to the audit log.

Failure reasons:

| `failure_reason` | Status | Meaning |
|---|---|---|
| `https_required` | `403` | Plain HTTP with `APP_ENV=prod` |
| `ip_not_allowed` | `403` | Client IP not in `CANARY_ALLOWED_CIDRS` |
| `rate_limited` | `429` | Rate limit reached |
| `rate_limit_unavailable` | `503` | Rate limiter storage unusable (not for `/health/*`) |
| `token_missing` | `401` | No `Authorization: Bearer` header, or an empty token |
| `token_not_configured` | `503` | No token configured for the scope, and no `ADMIN` token |
| `token_invalid` | `401` | Token matches no configured token |
| `scope_insufficient` | `403` | Token is valid but its scope does not cover the endpoint |

## Token rotation

Because a token setting accepts several comma-separated tokens, you can rotate without downtime:

1. Generate a new token: `bin/console canary:token:generate <scope>`. Note the fingerprint it prints.
2. Add it in front of the old one, for example `CANARY_TOKEN_DEPLOY=<new>,<old>` (or the same in the admin field), and deploy. Both tokens work now.
3. Switch every client (CI secrets, monitoring) to the new token.
4. Watch the audit log. Once no request shows the old token's `token_fingerprint` any more, remove the old token from the setting and deploy again.

To get the fingerprint of a token already in use:

```bash
php -r 'echo substr(hash("sha256", $argv[1]), 0, 12), PHP_EOL;' <token>
```

If a token has leaked, skip the overlap: replace it, so the old token stops working with the next deploy.
