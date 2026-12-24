# Getting Started

This page takes you from installation to a first successful request. It covers the Shopware plugin; for other Symfony applications see [Standalone use](#standalone-use-symfony-without-shopware).

## Requirements

- PHP 8.2+
- Shopware 6.6+
- Write access for the PHP process to `var/canary/rate-limit/` (rate limiter state) and `var/log/` (audit log)
- HTTPS in production: with `APP_ENV=prod`, Canary rejects plain HTTP requests with `403`

## 1. Install the plugin

```bash
composer require yorvolabs/canary-bridge-shopware
bin/console plugin:refresh
bin/console plugin:install --activate YorvoLabsCanary
bin/console cache:clear
```

The plugin brings the core library (`yorvolabs/canary`) with it; you do not install that separately.

## 2. Generate tokens

Each endpoint group has its own token scope. Generate a token for each scope you are going to use:

| Scope | Endpoints | Typical caller |
|---|---|---|
| `monitoring` | `/health/*` | Uptime monitor, Prometheus |
| `cache` | `/cache/*` | Deploy pipeline, operators |
| `deploy` | `/deploy/*` | Deploy pipeline |
| `diagnostics` | `/diag/*` | Operators, support |
| `mail` | `/mail/*` (sends one [test mail](configuration.md#test-mail)) | Scheduler, operators |
| `admin` | All of the above | Optional supertoken; use sparingly |

```bash
bin/console canary:token:generate monitoring
```

The command prints a ready-to-paste line such as `CANARY_TOKEN_MONITORING=3f9a...` (64 hex characters, from 32 random bytes) and the token's fingerprint, which identifies it in the audit log. The token is not stored anywhere: copy it now. The **Token Generator** on the [admin dashboard](admin-ui.md#tools)'s Tools tab does the same in the browser.

Tokens must be at least 64 characters long; a shorter token is a configuration error.

## 3. Configure the tokens

Use environment variables, the plugin settings in the Shopware administration, or both.

**Environment variables** (for example in `.env` or your secret manager):

```dotenv
CANARY_TOKEN_MONITORING=<64-char hex>
CANARY_TOKEN_CACHE=<64-char hex>
CANARY_TOKEN_DEPLOY=<64-char hex>
CANARY_TOKEN_DIAGNOSTICS=<64-char hex>
CANARY_TOKEN_MAIL=<64-char hex>
CANARY_TOKEN_ADMIN=<64-char hex>   # optional supertoken
```

Then run `bin/console cache:clear`.

**Plugin settings:** in the Shopware administration, open **Extensions → My extensions**, choose **Configure** for YorvoLabs Canary, and fill in the **Authentication Tokens** card.

A value set in the plugin settings overrides the environment variable; leave a field empty to use the environment variable. You only need to configure the scopes you use; an endpoint whose scope has no token answers `503`. A setting can hold several comma-separated tokens, which lets you rotate tokens without downtime (see [Token rotation](authentication.md#token-rotation)).

All other settings (IP allowlist, rate limits, route prefix, feature flags) have working defaults. See [Configuration](configuration.md).

## 4. Make the first request

```bash
curl -s \
  -H "Authorization: Bearer $CANARY_TOKEN_MONITORING" \
  https://your-shop.com/canary/health/live | jq .
```

Expected response:

```json
{
  "ok": true,
  "data": { "status": "alive" },
  "meta": { "request_id": "canary-3f2a9c1b7e4d8a60", "duration_ms": 1 }
}
```

### If the request fails

Errors use the same envelope with `"ok": false` and an `error.code`. The most common causes:

| Status | Code | Usual cause |
|---|---|---|
| `401` | `UNAUTHORIZED` | Missing `Authorization: Bearer` header, or the token matches no configured token |
| `403` | `FORBIDDEN` | Plain HTTP with `APP_ENV=prod`; client IP not in `CANARY_ALLOWED_CIDRS`; or a token of another scope |
| `404` | `NOT_FOUND` | Wrong path or prefix, or the endpoint group is disabled in `CANARY_FEATURES`. After changing `CANARY_ROUTE_PREFIX`, run `bin/console cache:clear` |
| `429` | `RATE_LIMITED` | Too many requests from this IP; wait for the `Retry-After` seconds |
| `503` | `SERVICE_UNAVAILABLE` | No token configured for this scope (and no `ADMIN` token) |

The response header `X-Canary-RequestId` matches `meta.request_id` and helps to find the request in the audit log (`var/log/canary_audit.log`). [Authentication](authentication.md#authentication-flow) explains the order in which the checks run.

## 5. Check the rest of the installation

```bash
# Readiness: runs every health check (database, cache, filesystem, Elasticsearch, message queue, mail delivery).
# 200 when all pass or warn, 503 when one fails.
curl -H "Authorization: Bearer $CANARY_TOKEN_MONITORING" https://your-shop.com/canary/health/ready

# Metrics as JSON; business figures cover the last 24 hours (change with ?hours=N, 1 to 744)
curl -H "Authorization: Bearer $CANARY_TOKEN_MONITORING" https://your-shop.com/canary/health/metrics

# The same metrics in Prometheus text format
curl -H "Authorization: Bearer $CANARY_TOKEN_MONITORING" \
     -H "Accept: text/plain" \
     https://your-shop.com/canary/health/metrics
```

Then open **Settings → YorvoLabs Canary** in the Shopware administration: the [admin dashboard](admin-ui.md) shows the same health status, queue state and logs, and which token scopes are configured.

## Probes for Kubernetes and load balancers

Probes usually cannot send a bearer token. Two options, both described in [Configuration: Probes](configuration.md#probes):

- `CANARY_PUBLIC_LIVENESS=true` lets `GET /canary/health/live` answer without a token.
- `bin/console canary:health:ready` runs the readiness checks in-process for an `exec` probe or Docker `HEALTHCHECK`, and exits with `1` when one fails.

## Standalone use (Symfony without Shopware)

```bash
composer require yorvolabs/canary
```

The core package contains the request guard, the runners and the response factory, but no controllers or routes. You register `RequestGuardSubscriber` as a kernel event subscriber, write thin controllers that call the core runners, and route them under the prefix. [Extending: New Bridge](extending/new-bridge.md) is the wiring guide.

## Next steps

- [Authentication](authentication.md): token scopes, IP allowlist, HTTPS, audit log
- [API Reference](api-reference.md): every endpoint with its full request and response
- [Configuration](configuration.md): all settings and defaults
- [Deployment Checklist](deployment/checklist.md): before going to production
- [CI/CD Integration](deployment/ci-cd.md): pre- and post-deploy calls from a pipeline
