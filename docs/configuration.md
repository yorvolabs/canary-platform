# Configuration

Configuration can be provided via environment variables or, in the Shopware bridge, via the admin UI at **Settings → YorvoLabs Canary**. Admin UI values take precedence over environment variables; leave an admin field empty to use the environment variable (or the built-in default if that is unset too).

After changing any environment variable, run `bin/console cache:clear`.

---

## Tokens

| Env var | Admin config key | Description |
|---|---|---|
| `CANARY_TOKEN_MONITORING` | `tokenMonitoring` | Token for `/health/*` endpoints |
| `CANARY_TOKEN_CACHE` | `tokenCache` | Token for `/cache/*` endpoints |
| `CANARY_TOKEN_DIAGNOSTICS` | `tokenDiagnostics` | Token for `/diag/*` endpoints |
| `CANARY_TOKEN_DEPLOY` | `tokenDeploy` | Token for `/deploy/*` endpoints |
| `CANARY_TOKEN_ADMIN` | `tokenAdmin` | Supertoken — satisfies all scope checks |

All tokens must be at least 64 characters (the check measures length only). Generate them as 32 random bytes, hex-encoded:

```bash
# Shopware plugin:
bin/console canary:token:generate <scope>
# any shell:
php -r "echo bin2hex(random_bytes(32)) . PHP_EOL;"
```

Each setting can hold several tokens, separated by commas; all of them are accepted. Use this to rotate a token without downtime (see [Token rotation](authentication.md#token-rotation)). Tokens must not contain commas, which generated tokens never do.

Only the scopes you need have to be configured. Calling an endpoint whose token is not set returns `503 Service Unavailable`.

---

## Access control

| Env var | Admin config key | Default | Description |
|---|---|---|---|
| `CANARY_ALLOWED_CIDRS` | `allowedCidrs` | _(empty — allow all)_ | Comma-separated CIDR ranges allowed to call the API |

Examples:

```dotenv
# Single IP
CANARY_ALLOWED_CIDRS=203.0.113.42/32

# Private network + monitoring SaaS
CANARY_ALLOWED_CIDRS=10.0.0.0/8,172.16.0.0/12,198.51.100.0/24,::1/128
```

An empty value disables IP filtering. In production, setting this is strongly recommended.

---

## Rate limiting

| Env var | Admin config key | Default | Description |
|---|---|---|---|
| `CANARY_RATE_LIMIT_HEALTH` | `rateLimitHealth` | `60` | Max requests per minute for `/health/*` per IP (IPv6: per /64) |
| `CANARY_RATE_LIMIT_MUTATION` | `rateLimitMutation` | `10` | Max requests per minute for `/cache/*`, `/diag/*`, `/deploy/*` per IP (IPv6: per /64) |

Each limit must be a whole number of at least 1; an empty value means the default. Any other value (`0`, `abc`) is a configuration error, like a token that is too short.

When a limit is exceeded, the response is `429 Too Many Requests` with a `Retry-After: <seconds>` header.

The limit is checked before the token, so every request that passes the IP allowlist counts, including requests with a missing or wrong token. See [Authentication flow](authentication.md#authentication-flow).

The default rate limiter uses JSON files in `var/canary/rate-limit/` (requires write access), one per endpoint group and client IP. Files without a request in the last two minutes are deleted automatically, so a client that calls once a minute keeps its file. Each group (`/health/*`, the other endpoints, and [public liveness](#probes)) has at most 10,000 files at a time (`FileBasedRateLimiter::DEFAULT_MAX_BUCKETS`, the second constructor argument); beyond that, requests from new IPs share one bucket for that group, limited like any other, while callers that already have a bucket keep it. One group reaching its limit does not affect the others. The admin's rate-limit stats show which groups are sharing that bucket. If the directory cannot be written, `/health/*` is still served and the other groups answer `503 Service Unavailable`. For high-traffic deployments, implement a custom `RateLimiterInterface` backed by Redis. See [Extending: New Bridge](extending/new-bridge.md#custom-rate-limiter).

---

## Deploy thresholds

These control when the `GET /deploy/pre` check fails.

| Env var | Admin config key | Default | Description |
|---|---|---|---|
| `CANARY_DEPLOY_QUEUE_THRESHOLD` | `queueThreshold` | `100` | Max queue depth allowed before deployment |
| `CANARY_DEPLOY_FAILED_THRESHOLD` | `failedThreshold` | `0` | Max failed messages allowed before deployment |

---

## Routing

| Env var | Admin config key | Default | Description |
|---|---|---|---|
| `CANARY_ROUTE_PREFIX` | — (env only) | `canary` | URL prefix for all Canary endpoints |

Examples:

| Value | Liveness URL |
|---|---|
| `canary` (default) | `/canary/health/live` |
| `ops` | `/ops/health/live` |
| _(empty string)_ | `/canary/health/live` (falls back to the default) |

Changing the prefix requires `bin/console cache:clear` to regenerate the route table. The Shopware bridge also bakes the prefix into the compiled container (so the storefront's sales-channel lookup skips Canary paths); until the cache is cleared, requests on the new prefix are answered by the storefront instead of Canary.

---

## Feature flags

| Env var | Default | Description |
|---|---|---|
| `CANARY_FEATURES` | _(empty — all enabled)_ | Comma-separated list of enabled endpoint groups |

Valid group names: `health`, `cache`, `deploy`, `diagnostics`.

Disabled groups return `404 Not Found` before any other check, not audited, with the same response as a path under the prefix that matches no group, so a caller cannot tell a disabled group from a route that does not exist. Enabled groups still answer `401` to a caller without a token, so this does not hide which groups are enabled.

Examples:

```dotenv
# Enable only health and diagnostics; disable cache and deploy
CANARY_FEATURES=health,diagnostics

# Enable all (default when empty)
CANARY_FEATURES=
```

---

## Probes

| Env var | Admin config key | Default | Description |
|---|---|---|---|
| `CANARY_PUBLIC_LIVENESS` | — (env only) | `false` | `true`: `GET /canary/health/live` answers without token, HTTPS or IP allowlist check |

Kubernetes `httpGet` probes and most load balancer health checks cannot send a bearer token, and call the pod over plain HTTP. With `CANARY_PUBLIC_LIVENESS=true` they can call the liveness endpoint. It is still rate limited with the `/health/*` limit, in buckets of its own, so anonymous callers cannot affect the rate limits of allowlisted callers. It returns only `{"status": "alive"}`; anyone who can reach it learns that Canary is installed under this prefix. Successful anonymous calls are not written to the audit log. All other endpoints, `/health/ready` included, keep requiring a token.

In Shopware, `/health/live` also needs the database: Shopware loads its plugins from it, so while the database is unreachable every request gets `500`. See the note on database outages in [CI/CD Integration](deployment/ci-cd.md#kubernetes-rolling-deploy-with-health-probes).

For readiness, run `bin/console canary:health:ready` (an `exec` probe or Docker `HEALTHCHECK`): it runs the readiness checks in-process and exits with `1` when one fails. `--json` prints the result as JSON. See [CI/CD Integration](deployment/ci-cd.md#kubernetes-rolling-deploy-with-health-probes).

---

## Maintenance mode

| Admin config key | Description |
|---|---|
| `maintenanceReason` | **Default Maintenance Reason**: the reason recorded when `PUT /deploy/maintenance` has none in its body |

Maintenance mode is the `maintenance` flag of each Shopware sales channel (see [API Reference](api-reference.md#maintenance-mode)), so it persists across deploys. Which sales channels Canary switched on, their previous IP allowlists and the reason are kept in `system_config` under `YorvoLabsCanary.state.maintenance`.

---

## Filesystem requirements

| Path | Purpose | Required by |
|---|---|---|
| `var/canary/rate-limit/` | Rate limit sliding-window files | `FileBasedRateLimiter` |
| `var/log/canary_audit.log` | Audit log | `MonologAuditLogger` |

Both paths are relative to the Shopware project root. The PHP process must have read/write access to both.

The plugin registers a plain `stream` handler for the audit channel: one file, `var/log/canary_audit.log`, with **no rotation and no retention limit**. Rotation is configuration you add yourself, either OS-level (`logrotate`) or by overriding the `canary_audit` handler in `config/packages/monolog.yaml`:

```yaml
monolog:
    handlers:
        canary_audit:
            type: rotating_file
            path: "%kernel.logs_dir%/canary_audit.log"
            level: info
            max_files: 30   # keep 30 daily files
            channels: [canary_audit]
```

With `rotating_file`, Monolog writes `canary_audit-YYYY-MM-DD.log`; the admin audit view then shows the newest of these files.
