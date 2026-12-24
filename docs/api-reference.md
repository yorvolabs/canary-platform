# API Reference

All endpoints live under a configurable URL prefix (default `canary`, set with `CANARY_ROUTE_PREFIX`; see [Configuration](configuration.md#routing)). The examples use the default prefix.

Every request needs a bearer token for the endpoint's scope, or the `ADMIN` token:

```bash
curl -H "Authorization: Bearer $CANARY_TOKEN_MONITORING" https://your-shop.example/canary/health/ready
```

See [Authentication](authentication.md) for scopes, tokens and the order of the access checks.

## Overview

| Method | Path | Scope | Feature group | Description |
|---|---|---|---|---|
| `GET` | [`/canary/health/live`](#get-canaryhealthlive) | `MONITORING` (none with public liveness) | `health` | Liveness probe |
| `GET` | [`/canary/health/ready`](#get-canaryhealthready) | `MONITORING` | `health` | Readiness probe, runs all health checks |
| `GET` | [`/canary/health/metrics`](#get-canaryhealthmetrics) | `MONITORING` | `health` | Metrics as JSON or Prometheus text |
| `GET` | [`/canary/cache/opcache`](#get-canarycacheopcache) | `CACHE` | `cache` | OPcache status |
| `POST` | [`/canary/cache/opcache/reset`](#post-canarycacheopcachereset) | `CACHE` | `cache` | Reset OPcache |
| `POST` | [`/canary/cache/shopware`](#post-canarycacheshopware) | `CACHE` | `cache` | Clear the object and HTTP cache pools |
| `POST` | [`/canary/cache/shopware/{pool}`](#post-canarycacheshopwarepool) | `CACHE` | `cache` | Clear one cache pool |
| `POST` | [`/canary/cache/adapters`](#post-canarycacheadapters) | `ADMIN` | `cache` | Full Shopware cache clear plus OPcache reset |
| `GET` | [`/canary/deploy/pre`](#get-canarydeploypre) | `DEPLOY` | `deploy` | Pre-deploy checks |
| `POST` | [`/canary/deploy/post`](#post-canarydeploypost) | `DEPLOY` | `deploy` | Post-deploy steps |
| `GET` | [`/canary/deploy/maintenance`](#get-canarydeploymaintenance) | `DEPLOY` | `deploy` | Maintenance state |
| `PUT` | [`/canary/deploy/maintenance`](#put-canarydeploymaintenance) | `DEPLOY` | `deploy` | Switch maintenance on |
| `DELETE` | [`/canary/deploy/maintenance`](#delete-canarydeploymaintenance) | `DEPLOY` | `deploy` | Switch maintenance off |
| `GET` | [`/canary/diag/env`](#get-canarydiagenv) | `DIAGNOSTICS` | `diagnostics` | PHP, Shopware and masked environment |
| `GET` | [`/canary/diag/config`](#get-canarydiagconfig) | `DIAGNOSTICS` | `diagnostics` | System config snapshot and validation checks |
| `GET` | [`/canary/diag/logs`](#get-canarydiaglogs) | `DIAGNOSTICS` | `diagnostics` | Tail of the newest log file |
| `GET` | [`/canary/diag/queue`](#get-canarydiagqueue) | `DIAGNOSTICS` | `diagnostics` | Message queue counts and workers |
| `GET` | [`/canary/diag/plugins`](#get-canarydiagplugins) | `DIAGNOSTICS` | `diagnostics` | Installed plugins |
| `POST` | [`/canary/mail/test`](#post-canarymailtest) | `MAIL` | `mail` | Send one test mail to the configured address |

The `ADMIN` token works for every endpoint. The feature group is the name used in `CANARY_FEATURES` ([Configuration](configuration.md#feature-flags)).

The Shopware admin uses separate routes under `/api/_action/canary/*`; see [Admin UI proxy endpoints](#admin-ui-proxy-endpoints).

---

## Response format

### Success

JSON endpoints return this envelope with status `200` ([`/mail/test`](#post-canarymailtest) also uses it with other statuses, then with `"ok": false`):

```json
{
  "ok": true,
  "data": { },
  "meta": {
    "request_id": "canary-3f2a9c1b7e4d8a60",
    "duration_ms": 12
  }
}
```

The examples below show only `data` unless the endpoint uses another format. Two endpoints do: [`/health/ready`](#get-canaryhealthready) (`application/health+json`) and [`/health/metrics`](#get-canaryhealthmetrics) with `Accept: text/plain` (Prometheus text).

### Headers

Every response from Canary carries:

| Header | Value |
|---|---|
| `X-Canary-RequestId` | The request ID, `canary-` followed by 16 hex characters; the same as `meta.request_id` |
| `Cache-Control` | `no-store, private` |
| `X-Content-Type-Options` | `nosniff` |

### Errors

Errors use this envelope:

```json
{
  "ok": false,
  "error": {
    "code": "UNAUTHORIZED",
    "message": "Authentication required"
  },
  "meta": {
    "request_id": "canary-3f2a9c1b7e4d8a60",
    "duration_ms": 1
  }
}
```

| HTTP | `code` | When |
|---|---|---|
| `400` | `BAD_REQUEST` | Invalid input, for example `confirm=true` missing. `message` says what is wrong |
| `401` | `UNAUTHORIZED` | Token missing, not a `Bearer` token, or matches no configured token. Sent with `WWW-Authenticate: Bearer` |
| `403` | `FORBIDDEN` | Token valid but its scope does not cover the endpoint, client IP not in the allowlist, or plain HTTP with `APP_ENV=prod`. `message` is always `Access denied` |
| `404` | `NOT_FOUND` | Path under the prefix matches no endpoint group, or its group is disabled in `CANARY_FEATURES` (same response for both). Also used by some endpoints, noted below |
| `429` | `RATE_LIMITED` | Rate limit exceeded. Sent with `Retry-After: <seconds>`. See [Rate limiting](#rate-limiting) |
| `503` | `SERVICE_UNAVAILABLE` | No token configured for the scope (and no `ADMIN` token), the rate limiter cannot use its storage (not for `/health/*`), or an endpoint-specific failure noted below |

The access checks run before the endpoint, in the order described in [Authentication flow](authentication.md#authentication-flow), so every endpoint can answer `401`, `403`, `404`, `429` and `503` as above. The endpoint sections list only their own status codes.

Errors that do not come from Canary use Shopware's error format instead, for example a path inside a group that matches no route (`/canary/cache/shopware/unknown`) or a wrong HTTP method.

### Rate limiting

Requests are counted per client IP (IPv6: per /64) and per group, over a one-minute window:

| Group | Endpoints | Default limit | Setting |
|---|---|---|---|
| `health` | `/health/*` | 60 per minute | `CANARY_RATE_LIMIT_HEALTH` |
| `mutation` | `/cache/*`, `/diag/*`, `/deploy/*` (one shared limit) | 10 per minute | `CANARY_RATE_LIMIT_MUTATION` |

The limit is checked before the token, so requests with a missing or wrong token count too. Over the limit, the response is `429` with `Retry-After` set to the number of seconds to wait. If the rate limiter cannot use its storage, `/health/*` requests are still served and the other groups answer `503`. See [Configuration](configuration.md#rate-limiting).

---

## Health endpoints

Scope `MONITORING`, feature group `health`, rate-limit group `health`.

### `GET /canary/health/live`

Liveness probe. Confirms that PHP answers requests; checks no dependencies.

**Public liveness:** with `CANARY_PUBLIC_LIVENESS=true`, `GET` and `HEAD` on this path need no token and skip the HTTPS, IP allowlist and rate limit checks. See [Configuration](configuration.md#probes).

**Parameters:** none.

**Responses:** `200`.

**Example `data`:**

```json
{ "status": "alive" }
```

### `GET /canary/health/ready`

Readiness probe. Runs every registered health check and returns the aggregated result.

**Parameters:** none.

**Responses:**

| Status | When |
|---|---|
| `200` | Overall status `pass` or `warn` |
| `503` | Overall status `fail` (at least one check failed) |

The body is not the standard envelope. `Content-Type` is `application/health+json`:

```json
{
  "status": "pass",
  "checks": [
    { "name": "database", "status": "pass", "duration_ms": 4 },
    { "name": "elasticsearch", "status": "pass", "duration_ms": 0, "detail": { "not_configured": true } },
    {
      "name": "message_queue",
      "status": "warn",
      "duration_ms": 3,
      "detail": { "depth": 150, "failed": 0, "queue_threshold": 100, "failed_threshold": 0, "transports": { "async": 150, "failed": 0 } },
      "error": "Queue depth (150) exceeds threshold (100)"
    }
  ],
  "meta": { "request_id": "canary-3f2a9c1b7e4d8a60", "duration_ms": 12 }
}
```

| Field | Meaning |
|---|---|
| `status` | `pass`, `warn` or `fail`: the worst status of all checks |
| `checks[].name` | Built-in checks: `database`, `cache_adapter`, `filesystem`, `elasticsearch`, `message_queue`, `mail_delivery`, `scheduled_tasks`, plus any [custom health checks](extending/health-checks.md) |
| `checks[].status` | `pass`, `warn` or `fail` |
| `checks[].duration_ms` | Time the check took |
| `checks[].detail` | Extra information; left out when empty. `non_critical: true` means that the check failed, but is listed in [`CANARY_NON_CRITICAL_CHECKS`](configuration.md#non-critical-checks) and counts as `warn` |
| `checks[].error` | Why the check warned or failed; left out when there is none |
| `meta.duration_ms` | Time all checks took |

**Mail delivery:** `mail_delivery` reports the results of the mails the shop sent. It warns after `CANARY_MAIL_FAILURE_THRESHOLD` failures in a row and never fails, so **the HTTP status stays `200` while the shop cannot send mail**. Monitor the check's status or the metric `canary_health_check_mail_delivery`. See [Configuration](configuration.md#mail-delivery).

```json
{
  "name": "mail_delivery",
  "status": "warn",
  "duration_ms": 1,
  "detail": {
    "last_success_at": "2026-12-24T07:41:12+00:00",
    "last_failure_at": "2026-12-24T08:03:55+00:00",
    "failures_since_success": 4,
    "failure_threshold": 2,
    "last_error": "TransportException: Process failed with exit code 75: postdrop: Permission denied"
  },
  "error": "Mail delivery failed 4 time(s) in a row"
}
```

**Scheduled tasks:** `scheduled_tasks` warns when Shopware's scheduled tasks are overdue by more than `CANARY_SCHEDULED_TASK_OVERDUE_MINUTES` or have failed, and never fails. `detail` has the counts (`overdue`, `failed`), up to five names of each (`overdue_tasks`, `failed_tasks`) and `oldest_due_at`. See [Configuration](configuration.md#scheduled-tasks).

**Kubernetes probes:** an `httpGet` probe cannot send a token from a Secret, and calls the pod over plain HTTP. Use `CANARY_PUBLIC_LIVENESS=true` for the liveness probe and `bin/console canary:health:ready` as an `exec` readiness probe; it runs these checks in-process and exits with `1` on `fail`. See [CI/CD Integration](deployment/ci-cd.md#kubernetes-rolling-deploy-with-health-probes).

### `GET /canary/health/metrics`

Health check results, OPcache and PHP memory metrics, and Shopware business metrics.

**Query parameters:**

| Name | Default | Description |
|---|---|---|
| `hours` | `24` | Look-back window in hours for the business metrics, clamped to 1–744 (31 days) |

**Headers:**

| Name | Description |
|---|---|
| `Accept` | Prometheus text is returned when `text/plain` is listed explicitly and preferred to JSON (by its `q` value, or by coming first on a tie); JSON also matches `application/*` and `*/*`. Prometheus's default header gets text. A missing header, `*/*`, or `application/json, text/plain, */*` gets JSON |

**Responses:** `200`.

**Example `data` (JSON):** a flat map of metric name to value.

```json
{
  "metrics": {
    "health_check_database": 1,
    "health_check_database_duration_ms": 4,
    "opcache_hit_rate": 98.4,
    "opcache_memory_used_bytes": 45678901,
    "opcache_memory_free_bytes": 98765432,
    "php_memory_usage_bytes": 31457280,
    "shop_orders_count": 42,
    "shop_customers_count": 8,
    "shop_carts_active": 3,
    "shop_queue_up": 1,
    "shop_queue_depth": 0,
    "shop_queue_failed": 0,
    "shop_revenue_total": 3812.5,
    "shop_newsletter_subscribers": 6,
    "shop_products_count": 240
  }
}
```

| Metric | Meaning |
|---|---|
| `health_check_<name>` | Status of each health check: `1` pass, `2` warn, `0` fail |
| `health_check_<name>_duration_ms` | Duration of each health check |
| `opcache_hit_rate` | OPcache hit rate in percent (0–100). OPcache metrics are left out when OPcache is not enabled |
| `opcache_memory_used_bytes`, `opcache_memory_free_bytes` | OPcache memory |
| `php_memory_usage_bytes` | PHP real memory usage of the request |
| `shop_orders_count` | Orders created in the window |
| `shop_customers_count` | Customers created in the window |
| `shop_carts_active` | Carts started or updated in the window |
| `shop_queue_up` | `1` if the message count of every queue transport could be read, else `0` |
| `shop_queue_depth` | Pending messages in all transports except the failure transport. Left out when `shop_queue_up` is `0` |
| `shop_queue_failed` | Messages in the failure transport. Left out when `shop_queue_up` is `0` |
| `shop_revenue_total` | Sum of the order totals in the window, converted to the shop's default currency with each order's own exchange rate, rounded to 2 decimals |
| `shop_newsletter_subscribers` | Newsletter sign-ups in the window: status `direct`, or `optIn` (double opt-in), counted when confirmed |
| `shop_products_count` | Main products (variants not counted) |

The `shop_*` metrics other than the queue metrics are `0` when their query fails.

Queue counts come from Symfony Messenger, like `bin/console messenger:stats`, so they work for every transport that can count messages (Doctrine, Redis, AMQP). The failure transport is Shopware's `failed`.

**Prometheus text:** with `Accept: text/plain`, the same metrics in exposition format 0.0.4 (`Content-Type: text/plain; version=0.0.4; charset=utf-8`). Every name gets the prefix `canary_`, and each metric has `# HELP` and `# TYPE` lines (all are gauges):

```
# HELP canary_health_check_database Health check status for database: 1=pass, 2=warn, 0=fail
# TYPE canary_health_check_database gauge
canary_health_check_database 1
# HELP canary_shop_orders_count Orders created in the last 24 hour(s)
# TYPE canary_shop_orders_count gauge
canary_shop_orders_count 42
...
```

**Prometheus scrape config example:**

```yaml
- job_name: shopware_canary
  scheme: https
  metrics_path: /canary/health/metrics
  params:
    hours: ["1"]
  authorization:
    type: Bearer
    credentials: <CANARY_TOKEN_MONITORING>
  static_configs:
    - targets: [your-shop.example]
```

---

## Cache endpoints

Scope `CACHE` (except [`POST /cache/adapters`](#post-canarycacheadapters), which needs `ADMIN`), feature group `cache`, rate-limit group `mutation`.

### `GET /canary/cache/opcache`

Snapshot of the OPcache state. Changes nothing.

**Parameters:** none.

**Responses:** `200`.

**Example `data`:**

```json
{
  "enabled": true,
  "cache_full": false,
  "restart_pending": false,
  "memory": {
    "used_bytes": 45678901,
    "free_bytes": 102345678,
    "wasted_bytes": 0,
    "wasted_percent": 0.0
  },
  "statistics": {
    "cached_scripts": 312,
    "hits": 1234567,
    "misses": 890,
    "hit_rate": 99.93
  }
}
```

When OPcache is not loaded or disabled, `data` is only `{"enabled": false, "reason": "..."}`, with the reason `OPcache extension not loaded` or `OPcache is disabled`.

### `POST /canary/cache/opcache/reset`

Resets OPcache for the PHP pool that serves the request. Every script is compiled again on its next use, so expect slower responses for a short time.

**Query parameters:**

| Name | Required | Value |
|---|---|---|
| `confirm` | Yes | `true` |

**Responses:**

| Status | When |
|---|---|
| `200` | Reset done; `data.reset` is the result of `opcache_reset()` (`false` when OPcache refused, for example because it is disabled) |
| `400` | `confirm=true` missing |
| `503` | OPcache extension not available |

**Example `data`:**

```json
{ "reset": true }
```

### `POST /canary/cache/shopware`

Clears Shopware's object cache pool and, when it is wired, the HTTP cache pool (`cache.http`). For a full cache clear, use [`POST /cache/adapters`](#post-canarycacheadapters).

**Parameters:** none.

**Responses:** `200`.

**Example `data`:**

```json
{ "cleared": { "object": true, "http": true } }
```

`http` is left out when the HTTP cache pool is not wired.

### `POST /canary/cache/shopware/{pool}`

Clears one cache pool.

**Path parameters:**

| Name | Values |
|---|---|
| `pool` | `object`, `http` |

**Responses:**

| Status | When |
|---|---|
| `200` | Pool cleared |
| `404` | `http` when the HTTP cache pool is not wired (Canary error format). Any other pool name also gets `404`, from Shopware's router |

**Example `data`:**

```json
{ "pool": "object", "cleared": true }
```

### `POST /canary/cache/adapters`

**Scope:** `ADMIN` only; a `CACHE` token gets `403`.

Flushes every cache, in this order:

1. `shopware`: Shopware's own cache clear, the same as the admin's **Clear caches** and `bin/console cache:clear`. It clears every Shopware cache pool (object, HTTP and the others), bans everything in the reverse proxy if one is configured, and empties the cache directory.
2. `opcache`: resets OPcache for the PHP pool that serves the request.

If step 1 fails, step 2 is skipped. Use this when a partial clear is not enough; expect slower responses while the caches warm up again.

**Query parameters:**

| Name | Required | Value |
|---|---|---|
| `confirm` | Yes | `true` |

**Responses:**

| Status | When |
|---|---|
| `200` | Caches flushed |
| `400` | `confirm=true` missing |
| `403` | Token is not the `ADMIN` token. Checked before `confirm` |
| `503` | Shopware's caches could not be cleared |

**Example `data`:**

```json
{
  "flushed": true,
  "cleared": { "shopware": true, "opcache": true }
}
```

`opcache` is `false` when OPcache refused the reset, and `null` when OPcache is not available.

---

## Deploy endpoints

Scope `DEPLOY`, feature group `deploy`, rate-limit group `mutation`.

### `GET /canary/deploy/pre`

Pre-deploy checks. Call it in your pipeline **before** deploying; `"pass": false` means the shop is not ready for a deployment. Changes nothing.

**Parameters:** none.

**Responses:** `200`, also when a check fails: read `data.pass`.

**Example `data`:**

```json
{
  "pass": true,
  "checks": [
    { "name": "maintenance_not_active", "pass": true, "detail": { "maintenance_enabled": false, "sales_channel_ids": [] } },
    { "name": "queue_depth",            "pass": true, "detail": { "depth": 3, "threshold": 100 } },
    { "name": "failed_messages",        "pass": true, "detail": { "count": 0, "threshold": 0 } }
  ]
}
```

| Check | Fails when |
|---|---|
| `maintenance_not_active` | Any active sales channel is in maintenance, whoever switched it on (`sales_channel_ids` lists them), or the sales channels cannot be read (`detail.error`) |
| `queue_depth` | Pending messages exceed `CANARY_DEPLOY_QUEUE_THRESHOLD` (default `100`) |
| `failed_messages` | Messages in the failure transport exceed `CANARY_DEPLOY_FAILED_THRESHOLD` (default `0`) |

`queue_depth` and `failed_messages` count through Symfony Messenger (any transport that can count: Doctrine, Redis, AMQP). When a transport cannot be read, both fail, with the reason in `detail.error`; an unknown queue does not count as empty. See [Deploy thresholds](configuration.md#deploy-thresholds).

Each registered pre-deploy hook adds an entry `{ "name", "pass", "detail" }` to `checks` (`detail.message` when the hook returned one). The top-level `pass` is `true` only when every check passes. See [Deploy hooks](extending/deploy-hooks.md).

### `POST /canary/deploy/post`

Post-deploy steps. Call it in your pipeline **after** deploying. The steps run in this order, all of them even if one fails:

1. `opcache_reset`: resets OPcache. Always passes; `detail` is `{"reset": true}`, or `{"skipped": true, "reason": "..."}` when OPcache is not loaded or not enabled.
2. `cache_clear`: clears the object cache pool and, when wired, the HTTP cache pool. `detail.pools_cleared` lists them; a pool that failed appears as `"object (failed: <message>)"` and the step fails.
3. `readiness_check`: runs the health checks of [`/health/ready`](#get-canaryhealthready). Fails when the overall status is `fail`.
4. Every registered post-deploy hook, `detail.message` when the hook returned one.

**Parameters:** none.

**Responses:** `200`, also when a step fails: read `data.pass`.

**Example `data`:**

```json
{
  "pass": true,
  "steps": [
    { "name": "opcache_reset",   "pass": true, "duration_ms": 5,  "detail": { "reset": true } },
    { "name": "cache_clear",     "pass": true, "duration_ms": 95, "detail": { "pools_cleared": ["object", "http"] } },
    {
      "name": "readiness_check",
      "pass": true,
      "duration_ms": 12,
      "detail": {
        "status": "pass",
        "checks": [ { "name": "database", "status": "pass", "duration_ms": 4 } ]
      }
    }
  ]
}
```

### Maintenance mode

Maintenance mode is Shopware's own: the `maintenance` flag and IP allowlist of each sales channel, the same fields that `bin/console sales-channel:maintenance:enable` and the admin set. A sales channel in maintenance answers storefront and Store API requests with Shopware's maintenance page (`503`), except for requests from its IP allowlist.

Canary remembers which sales channels it switched on, and their previous IP allowlist. `DELETE` switches off only those channels and restores their allowlists. A sales channel that was already in maintenance before `PUT` (switched on in the admin or the CLI) is left as it is by both `PUT` and `DELETE`.

`GET`, `PUT` and `DELETE` all return the current state:

```json
{
  "enabled": true,
  "reason": "Scheduled database migration",
  "sales_channels": [
    { "id": "0190a1b2c3d4e5f60718293a4b5c6d7e", "name": "Storefront", "active": true,  "maintenance": true,  "managed": true },
    { "id": "0190a1b2c3d4e5f60718293a4b5c6d7f", "name": "Headless",   "active": true,  "maintenance": true,  "managed": true },
    { "id": "0190a1b2c3d4e5f60718293a4b5c6d80", "name": "Parked",     "active": false, "maintenance": false, "managed": false }
  ]
}
```

| Field | Meaning |
|---|---|
| `enabled` | At least one **active** sales channel is in maintenance, whoever switched it on |
| `reason` | The reason Canary keeps with the state; `null` when Canary has no sales channel in maintenance. Shopware does not show it to customers |
| `sales_channels[].active` | The sales channel is active |
| `sales_channels[].maintenance` | The sales channel is in maintenance |
| `sales_channels[].managed` | Canary switched this sales channel on and will switch it off on `DELETE` |

### `GET /canary/deploy/maintenance`

Returns the [maintenance state](#maintenance-mode).

**Parameters:** none.

**Responses:** `200`.

### `PUT /canary/deploy/maintenance`

Switches maintenance on. Calling it again adds sales channels or changes the allowlist; the allowlist restored on `DELETE` stays the one from before the first call.

**Request body:** optional JSON object; every field is optional.

```json
{
  "reason": "Scheduled database migration",
  "sales_channel_ids": ["0190a1b2c3d4e5f60718293a4b5c6d7e"],
  "ip_allowlist": ["203.0.113.0/24", "2001:db8::1"]
}
```

| Field | Type | Default | Description |
|---|---|---|---|
| `reason` | string | The reason of an earlier call, else the **Default Maintenance Reason** setting | Free text, kept with the state |
| `sales_channel_ids` | non-empty list of IDs (32 hex characters) | Every active sales channel | Sales channels to switch on |
| `ip_allowlist` | list of IP addresses or CIDR ranges | Each channel's allowlist is left as it is | Replaces the allowlist of the channels Canary switches on, for example to let your office or the CI runner (for smoke tests) still use the shop |

**Responses:**

| Status | When |
|---|---|
| `200` | Maintenance switched on; returns the [state](#maintenance-mode) |
| `400` | Body is not a JSON object, a field has the wrong type, an IP address or CIDR range is invalid, or a sales channel ID does not exist. Nothing is changed |

### `DELETE /canary/deploy/maintenance`

Switches maintenance off for the sales channels Canary switched on, and restores their IP allowlists. `enabled` in the response stays `true` while a sales channel that Canary did not switch on is still in maintenance; switch that one off in the admin or with `bin/console sales-channel:maintenance:disable`.

**Parameters:** none.

**Responses:** `200`, with the [state](#maintenance-mode).

---

## Diagnostics endpoints

Scope `DIAGNOSTICS`, feature group `diagnostics`, rate-limit group `mutation`.

### `GET /canary/diag/env`

PHP runtime, Shopware version and environment variables. Only variables with upper-case names (`A-Z`, digits, `_`) are listed. A value is replaced with `[REDACTED]` when its name contains, in any case, `token`, `password`, `pass`, `secret`, `key`, `dsn`, `recipient`, `auth`, `credential`, `private` or `jwt`.

**Parameters:** none.

**Responses:** `200`.

**Example `data`:**

```json
{
  "php": {
    "version": "8.4.0",
    "memory_limit": "256M",
    "max_execution_time": 30,
    "extensions": ["Core", "date", "pdo_mysql", "Zend OPcache"]
  },
  "shopware": {
    "version": "6.6.3.0",
    "app_env": "prod"
  },
  "env": {
    "APP_ENV": "prod",
    "DATABASE_URL": "[REDACTED]",
    "CANARY_TOKEN_MONITORING": "[REDACTED]"
  }
}
```

### `GET /canary/diag/config`

Snapshot of the Shopware system config keys in a namespace, plus the built-in configuration checks. Values are masked by key name like in [`/diag/env`](#get-canarydiagenv).

**Query parameters:**

| Name | Default | Description |
|---|---|---|
| `namespace` | `YorvoLabsCanary` | Returns the keys that start with `<namespace>.` |

**Responses:** `200`. `snapshot` is empty when the config cannot be read.

**Example `data`:**

```json
{
  "namespace": "YorvoLabsCanary",
  "snapshot": {
    "YorvoLabsCanary.config.tokenMonitoring": "[REDACTED]",
    "YorvoLabsCanary.config.allowedCidrs": "10.0.0.0/8"
  },
  "validation": [
    { "name": "app_env",          "pass": true, "message": "APP_ENV is prod" },
    { "name": "queue_transport",  "pass": true, "message": "Async transport configured" },
    { "name": "mailer_transport", "pass": true, "message": "Mail agent \"smtp\" is set in the mailer settings; MAILER_DSN is not used. This does not test sending: see the mail_delivery health check", "detail": { "source": "admin", "transport": "smtp" } }
  ]
}
```

`validation[]` has `name`, `pass`, and `message` and `detail` when the check set them. Built-in checks: `app_env`, `queue_transport`, `mailer_transport`, `token_strength`, `non_critical_checks`, plus any [custom diagnostic checks](extending/diagnostic-checks.md).

### `GET /canary/diag/logs`

Tail of the most recently modified `*.log` file in Shopware's log directory. Email addresses become `[EMAIL]`, IPv4 and IPv6 addresses become `[IP]`.

**Query parameters:**

| Name | Default | Description |
|---|---|---|
| `lines` | `50` | Number of entries to return, clamped to 1–500 |
| `level` | _(all)_ | Keep only entries of this level, e.g. `error`, `critical`, `warning`, `notice`, `info`, `debug`. Matched as text, case-insensitive: a plain text line matches when it contains the word; a JSON line when its `level_name` (or, without one, its numeric Monolog `level`, e.g. `400` = `error`) contains it |

**Responses:**

| Status | When |
|---|---|
| `200` | Entries returned |
| `404` | No log file found |

**Example `data`:**

```json
{
  "file": "prod-2026-05-07.log",
  "format": "text",
  "lines_returned": 2,
  "entries": [
    "[2026-05-07 12:34:55] app.INFO: Order placed by [EMAIL]",
    "[2026-05-07 12:34:56] app.ERROR: Request from [IP] failed"
  ]
}
```

`format` is `json` when the file holds Monolog JSON lines; then each entry is the decoded object (with `message` and string values in `context` masked). Otherwise it is `text` and each entry is a string.

### `GET /canary/diag/queue`

Message counts of every Messenger transport, per-queue details for the Doctrine transport, and worker detection.

**Parameters:** none.

**Responses:** `200`.

**Example `data`:**

```json
{
  "transports": {
    "pending": 3,
    "failed": 0,
    "failure_transport": "failed",
    "counts": { "async": 3, "failed": 0, "low_priority": 0 }
  },
  "queues": [
    { "name": "default", "depth": 3, "oldest_age_seconds": 45 }
  ],
  "failed": {
    "count": 0,
    "oldest_failed_at": null
  },
  "workers": {
    "detected": true,
    "note": "At least one messenger:consume worker process detected"
  }
}
```

| Field | Meaning |
|---|---|
| `transports.pending` | Messages in all transports except the failure transport |
| `transports.failed` | Messages in the failure transport |
| `transports.failure_transport` | Name of the failure transport, or `null` |
| `transports.counts` | Count per transport; `null` for a transport that cannot count (e.g. `sync://`). Works with every transport that can count (Doctrine, Redis, AMQP) |
| `queues[]` | Per queue in the Doctrine `messenger_messages` table: `depth` (messages available and not delivered) and `oldest_age_seconds`. Empty with other transports |
| `failed.count` | Messages in the failure transport, counted through Messenger; falls back to the `messenger_messages` table only when Messenger cannot count |
| `failed.oldest_failed_at` | Time of the oldest failed message (ISO 8601), from the `messenger_messages` table, so only with the Doctrine transport; else `null` |
| `workers.detected` | A `messenger:consume` process was found in `/proc`. Linux only; on other systems always `false` |

A count that cannot be read is `null` with an `error`, never `0`: `transports` becomes `{"error": "..."}`, `failed` gets `"count": null` and an `error`, and a queue in `queues` gets `"depth": null` and an `error`.

### `GET /canary/diag/plugins`

All Shopware plugins, installed or not, sorted by name.

**Parameters:** none.

**Responses:** `200`. `plugins` is empty when the plugins cannot be read.

**Example `data`:**

```json
{
  "plugins": [
    {
      "name": "YorvoLabsCanary",
      "version": "1.5.1",
      "active": true,
      "installed": true,
      "upgrade_version": null
    }
  ]
}
```

---

## Mail endpoint

Scope `MAIL`, feature group `mail`, rate-limit group `mutation`.

### `POST /canary/mail/test`

Sends one fixed plain-text mail through the shop's mail transport, in this request and never through the queue, and reports whether the mail server accepted it. The recipient is [`CANARY_MAIL_TEST_RECIPIENT`](configuration.md#test-mail); the sender is the shop's email address (basic information), or else the sender address of the mailer settings.

**Parameters:** none. Anything sent with the request is ignored.

**Responses:**

| `data.result` | Status | Meaning |
|---|---|---|
| `sent` | `200` | The mail server accepted the mail. This does not prove that it reached the inbox |
| `failed` | `503` | The mail could not be sent; `message` has the error |
| `disabled` | `409` | Mail delivery is disabled in the mailer settings, or by staging mode |
| `discarded` | `409` | The shop uses a `null://` transport, which throws mails away |
| `not_configured` | `409` | The recipient or the sender is missing or is not one valid address |

```json
{
  "ok": false,
  "data": {
    "result": "failed",
    "message": "TransportException: Connection to \"[IP]:25\" timed out.",
    "send_ms": 10018
  },
  "meta": { "request_id": "canary-3f2a9c1b7e4d8a60", "duration_ms": 10055 }
}
```

`message` is there for every result except `sent`, with addresses and credentials masked. `send_ms` is there for `sent` and `failed`. The response never contains the recipient.

Two more cases use the normal [error format](#errors):

- `429`: 6 test mails were already sent within the hour, for the whole shop. `Retry-After` has the seconds until the next one is possible. The [rate limit](#rate-limiting) per IP applies as well.
- `503` with `SERVICE_UNAVAILABLE`: the test mail could not be counted, so none was sent (after an update, run `bin/console plugin:update YorvoLabsCanary`), or the settings could not be read.

While sending, each network step may take 10 seconds, so give the client a timeout of about 60 seconds. A `sendmail` program that hangs is not covered by this.

---

## Admin UI proxy endpoints

The Shopware admin calls these routes instead of the endpoints above. They are not under the Canary prefix, and they use Shopware's admin API authentication (an admin JWT) and ACL privileges instead of Canary tokens. Canary's access checks (token, IP allowlist, HTTPS, rate limit, `CANARY_FEATURES`) do not apply to them. Authentication and ACL failures use Shopware's error format. See [Admin UI](admin-ui.md#permissions).

Responses use the standard [success envelope](#success).

| Method | Path | ACL privilege | Returns |
|---|---|---|---|
| `GET` | `/api/_action/canary/diag/env` | `canary:viewer` | Same as [`GET /diag/env`](#get-canarydiagenv) |
| `GET` | `/api/_action/canary/diag/config` | `canary:viewer` | Same as [`GET /diag/config`](#get-canarydiagconfig) (`namespace` supported) |
| `GET` | `/api/_action/canary/diag/logs` | `canary:viewer` | Same as [`GET /diag/logs`](#get-canarydiaglogs); with `file`, a specific log file (see below) |
| `GET` | `/api/_action/canary/diag/log-files` | `canary:viewer` | Log files in the log directory |
| `GET` | `/api/_action/canary/diag/queue` | `canary:viewer` | Same as [`GET /diag/queue`](#get-canarydiagqueue) |
| `GET` | `/api/_action/canary/diag/plugins` | `canary:viewer` | Same as [`GET /diag/plugins`](#get-canarydiagplugins) |
| `GET` | `/api/_action/canary/diag/readiness` | `canary:viewer` | The [`/health/ready`](#get-canaryhealthready) body inside `data`, always `200` |
| `GET` | `/api/_action/canary/diag/metrics` | `canary:viewer` | Same as [`GET /health/metrics`](#get-canaryhealthmetrics) (`hours` supported) |
| `GET` | `/api/_action/canary/diag/opcache` | `canary:viewer` | Same as [`GET /cache/opcache`](#get-canarycacheopcache) |
| `POST` | `/api/_action/canary/cache/opcache/reset` | `canary:operator` | Same as [`POST /cache/opcache/reset`](#post-canarycacheopcachereset), without `confirm` |
| `POST` | `/api/_action/canary/cache/shopware` | `canary:operator` | Same as [`POST /cache/shopware`](#post-canarycacheshopware) |
| `GET` | `/api/_action/canary/info` | `canary:viewer` | Configuration summary |
| `GET` | `/api/_action/canary/deploy-hooks` | `canary:viewer` | Registered deploy hooks |
| `GET` | `/api/_action/canary/rate-limit-stats` | `canary:viewer` | Rate limiter usage |
| `GET` | `/api/_action/canary/audit` | `canary:viewer` | Tail of the audit log |

### `GET /api/_action/canary/diag/logs` with `file`

| Query parameter | Default | Description |
|---|---|---|
| `file` | _(none)_ | Name of a `*.log` file in the log directory (letters, digits, `_`, `-`, `.`) |
| `lines` | `100` | Last lines to return, clamped to 1–500 |

Returns `{ "file", "format": "text", "lines_returned", "entries" }`, with each line masked like in [`/diag/logs`](#get-canarydiaglogs). `400` for an invalid file name, `404` when the file does not exist. Without `file`, the request is the same as `GET /canary/diag/logs`.

### `GET /api/_action/canary/diag/log-files`

```json
{
  "files": [
    { "name": "prod-2026-05-07.log", "size": 52344, "modified": "2026-05-07T12:34:56+00:00" }
  ]
}
```

Newest first.

### `GET /api/_action/canary/info`

```json
{
  "app_url": "https://your-shop.example",
  "route_prefix": "/canary",
  "tokens": {
    "monitoring":  { "label": "Monitoring (read-only health & metrics)", "configured": true,  "count": 1 },
    "cache":       { "label": "Cache management",                        "configured": false, "count": 0 },
    "diagnostics": { "label": "Diagnostics (env, logs, queue)",          "configured": true,  "count": 2 },
    "deploy":      { "label": "Deployment lifecycle",                    "configured": true,  "count": 1 },
    "mail":        { "label": "Mail test (sends one fixed mail)",        "configured": false, "count": 0 },
    "admin":       { "label": "Admin (all scopes)",                      "configured": true,  "count": 1 }
  },
  "rate_limits": { "health": 60, "mutation": 10 },
  "allowed_cidrs": ["10.0.0.0/8"]
}
```

`tokens.<scope>.count` is the number of tokens configured for the scope (more than one during rotation). Token values are never returned.

### `GET /api/_action/canary/deploy-hooks`

```json
{
  "hooks": [
    { "name": "payment_api_reachable", "phase": "pre" }
  ]
}
```

`phase` is `pre` or `post`.

### `GET /api/_action/canary/rate-limit-stats`

Usage of the default file-based rate limiter over the last 60 seconds.

```json
{
  "configured": { "health": 60, "mutation": 10 },
  "active_buckets": 3,
  "active_buckets_by_group": { "health": 2, "mutation": 1 },
  "max_buckets_per_group": 10000,
  "overflow_in_use": [],
  "total_hits_last_minute": 27,
  "window_seconds": 60
}
```

| Field | Meaning |
|---|---|
| `configured` | Limits per minute for the `health` and `mutation` groups |
| `active_buckets` | Buckets (one per group and client IP) with at least one request in the window |
| `active_buckets_by_group` | `active_buckets` per group: `health`, `mutation`, and `token` for callers counted by token while their group's shared bucket is used up (see [Rate limiting](configuration.md#rate-limiting)). Groups without active buckets are left out |
| `max_buckets_per_group` | Bucket cap per group (`FileBasedRateLimiter::DEFAULT_MAX_BUCKETS`) |
| `overflow_in_use` | Groups that reached the bucket cap, where requests from new client IPs share one bucket. See [Rate limiting](configuration.md#rate-limiting) |
| `total_hits_last_minute` | Requests counted in the window, over all buckets |
| `window_seconds` | Always `60` |

### `GET /api/_action/canary/audit`

| Query parameter | Default | Description |
|---|---|---|
| `lines` | `100` | Last lines to return, clamped to 1–500 |

Reads `canary_audit.log` in the log directory or, if that does not exist, the newest `canary_audit-*.log`. `404` when there is no audit log.

```json
{
  "file": "canary_audit.log",
  "lines_returned": 1,
  "entries": ["<one line of the audit log>"]
}
```

Each entry is one raw line of the audit log, in the format of the Monolog handler that writes it, with email and IP addresses masked. The message of each record is `[canary] <METHOD> <path> → HTTP <status>`; its context holds `timestamp`, `ip`, `scope`, `endpoint`, `method`, `status_code`, `duration_ms`, `failure_reason` and `token_fingerprint`. See [Audit logging](authentication.md#audit-logging).
