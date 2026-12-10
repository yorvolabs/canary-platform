# API Reference

All endpoints share a configurable URL prefix (default: `canary`, set via `CANARY_ROUTE_PREFIX`). Examples below use the default.

## Standard envelopes

### Success

```json
{
  "ok": true,
  "data": { ... },
  "meta": {
    "request_id": "canary-550e8400-e29b-41d4-a716-446655440000",
    "duration_ms": 12
  }
}
```

### Error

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

### Error codes

| HTTP | Code | Meaning |
|---|---|---|
| 400 | `BAD_REQUEST` | Invalid input (e.g. missing `confirm=true`) |
| 401 | `UNAUTHORIZED` | Token missing, malformed or wrong (matches no configured token); `WWW-Authenticate: Bearer` header present |
| 403 | `FORBIDDEN` | Token valid but its scope does not cover the endpoint, IP not in allowlist, or HTTP in production |
| 404 | `NOT_FOUND` | Path under the prefix matches no endpoint group, or its group is disabled via `CANARY_FEATURES` (same response for both) |
| 429 | `RATE_LIMITED` | Rate limit exceeded; `Retry-After: N` header present. Failed authentication attempts count toward the limit |
| 503 | `SERVICE_UNAVAILABLE` | Token for scope not configured, or (not for `/health/*`) the rate limiter cannot use its storage |

---

## Health endpoints

**Required scope:** `MONITORING`

### `GET /canary/health/live`

Liveness probe. Confirms the PHP process is running. Does **not** execute health checks against dependencies.

With `CANARY_PUBLIC_LIVENESS=true` this endpoint needs no token and skips the HTTPS requirement and the IP allowlist (rate limiting still applies), so that Kubernetes or a load balancer can call it. See [Configuration](configuration.md#probes).

**Response 200:**

```json
{
  "ok": true,
  "data": { "status": "alive" },
  "meta": { "request_id": "...", "duration_ms": 1 }
}
```

---

### `GET /canary/health/ready`

Readiness probe. Runs all registered health checks and aggregates results.

**Response 200 (PASS or WARN):**

```json
{
  "status": "pass",
  "checks": [
    {
      "name": "database",
      "status": "pass",
      "duration_ms": 4,
      "detail": {},
      "error": null
    },
    {
      "name": "cache_adapter",
      "status": "pass",
      "duration_ms": 1,
      "detail": {},
      "error": null
    }
  ],
  "request_id": "canary-...",
  "elapsed_ms": 12
}
```

**Response 503 (FAIL):** Same shape, `"status": "fail"`, at least one check has `"status": "fail"`.

Status values: `pass`, `warn`, `fail`.

The response `Content-Type` is `application/health+json` (RFC 8908).

**Kubernetes probes:** an `httpGet` probe cannot send a token from a Secret, and it calls the pod over plain HTTP. Use `CANARY_PUBLIC_LIVENESS=true` for the liveness probe and `bin/console canary:health:ready` as an `exec` readiness probe; it runs these checks in-process and exits with 1 on `fail`. See [CI/CD Integration](deployment/ci-cd.md#kubernetes-rolling-deploy-with-health-probes).

---

### `GET /canary/health/metrics`

Infrastructure metrics (OPcache, PHP memory, health check durations) plus Shopware business metrics.

**Query parameters:**

| Param | Default | Max | Description |
|---|---|---|---|
| `hours` | `24` | `744` | Look-back window for business metrics (hours) |

**Accept: application/json** (default) — wrapped envelope:

```json
{
  "ok": true,
  "data": {
    "metrics": {
      "opcache_enabled":              { "value": 1,     "help": "...", "type": "gauge" },
      "opcache_hit_rate":             { "value": 98.4,  "help": "...", "type": "gauge" },
      "opcache_memory_used_bytes":    { "value": 45678, "help": "...", "type": "gauge" },
      "opcache_memory_free_bytes":    { "value": 98765, "help": "...", "type": "gauge" },
      "opcache_cached_scripts":       { "value": 312,   "help": "...", "type": "gauge" },
      "php_memory_usage_bytes":       { "value": 31457, "help": "...", "type": "gauge" },
      "health_check_database_ms":     { "value": 4,     "help": "...", "type": "gauge" },
      "shop_orders_count":            { "value": 42,    "help": "Orders created in the last 24 hour(s)", "type": "gauge" },
      "shop_customers_count":         { "value": 8,     "help": "Customer registrations in the last 24 hour(s)", "type": "gauge" },
      "shop_revenue_total":           { "value": 3812.5,"help": "Total order revenue ... in the last 24 hour(s)", "type": "gauge" },
      "shop_carts_active":            { "value": 3,     "help": "Carts started or updated in the last 24 hour(s)", "type": "gauge" },
      "shop_queue_up":                { "value": 1,     "help": "Whether the message counts of every queue transport could be read: 1=yes, 0=no", "type": "gauge" },
      "shop_queue_depth":             { "value": 0,     "help": "Pending messages in all queue transports except the failure transport", "type": "gauge" },
      "shop_queue_failed":            { "value": 0,     "help": "Messages in the failure transport", "type": "gauge" },
      "shop_newsletter_subscribers":  { "value": 6,     "help": "New newsletter sign-ups ... in the last 24 hour(s)", "type": "gauge" },
      "shop_products_count":          { "value": 240,   "help": "Total main products (excluding variants)", "type": "gauge" }
    }
  },
  "meta": { "request_id": "...", "duration_ms": 18 }
}
```

Queue counts come from Symfony Messenger, like `bin/console messenger:stats`, so they work for every transport that can count messages (Doctrine, Redis, AMQP). `shop_queue_depth` is the sum over all transports except the failure transport (Shopware: `failed`); `shop_queue_failed` is the failure transport. When a transport cannot be read, `shop_queue_up` is `0` and the two queue metrics are left out, rather than reported as `0`.

**Accept: text/plain** — Prometheus exposition format (version 0.0.4):

```
# HELP opcache_enabled 1 if OPcache is enabled
# TYPE opcache_enabled gauge
opcache_enabled 1
# HELP shop_orders_count Orders created in the last 24 hour(s)
# TYPE shop_orders_count gauge
shop_orders_count 42
...
```

**Prometheus scrape config example:**

```yaml
- job_name: shopware_canary
  bearer_token: <CANARY_TOKEN_MONITORING>
  static_configs:
    - targets: [your-shop.com]
  metrics_path: /canary/health/metrics
  params:
    hours: ["1"]
```

---

## Cache endpoints

**Required scope:** `CACHE`, except `POST /cache/adapters`, which needs `ADMIN`.

### `GET /canary/cache/opcache`

Returns a snapshot of the current OPcache state. Does not modify anything.

**Response 200:**

```json
{
  "ok": true,
  "data": {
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
  },
  "meta": { "request_id": "...", "duration_ms": 1 }
}
```

---

### `POST /canary/cache/opcache/reset?confirm=true`

Clears the OPcache script cache. The `confirm=true` query parameter is required to prevent accidental resets.

**Query parameters:**

| Param | Required | Value |
|---|---|---|
| `confirm` | Yes | `true` |

**Response 200:**

```json
{
  "ok": true,
  "data": { "reset": true },
  "meta": { "request_id": "...", "duration_ms": 5 }
}
```

**Response 400** if `confirm=true` is missing.

---

### `POST /canary/cache/shopware`

Clears all Shopware cache pools (object cache + HTTP cache). `http` is left out when Shopware's HTTP cache (`cache.http`) is not wired.

**Response 200:**

```json
{
  "ok": true,
  "data": { "cleared": { "object": true, "http": true } },
  "meta": { "request_id": "...", "duration_ms": 120 }
}
```

---

### `POST /canary/cache/shopware/{pool}`

Clears a single named cache pool.

**Path parameters:**

| Param | Values |
|---|---|
| `pool` | `object`, `http` |

**Response 200:**

```json
{
  "ok": true,
  "data": { "pool": "object", "cleared": true },
  "meta": { "request_id": "...", "duration_ms": 80 }
}
```

**Response 404** for any other pool name, and for `http` when Shopware's HTTP cache is not wired.

---

### `POST /canary/cache/adapters?confirm=true`

**Required scope:** `ADMIN` (a `CACHE` token gets `403`).

Flushes every cache, in this order:

1. `shopware`: Shopware's own cache clear, the same as the admin's **Clear caches** and `bin/console cache:clear`. It clears every Shopware cache pool (object, HTTP and the others), bans everything in the reverse proxy if one is configured, and empties the cache directory.
2. `opcache`: resets OPcache for the PHP-FPM pool that serves the request.

If step 1 fails, step 2 is skipped and the response is `503`. Use it when a partial clear is not enough; expect slower responses while the caches warm up again.

**Query parameters:**

| Param | Required | Value |
|---|---|---|
| `confirm` | Yes | `true` |

**Response 200:**

```json
{
  "ok": true,
  "data": {
    "flushed": true,
    "cleared": { "shopware": true, "opcache": true }
  },
  "meta": { "request_id": "...", "duration_ms": 850 }
}
```

`opcache` is `false` when OPcache refused the reset, and `null` when OPcache is not available.

**Response 403** if the token is not the `ADMIN` token. **Response 400** if `confirm=true` is missing. The scope is checked first. **Response 503** if Shopware's caches could not be cleared.

---

## Deploy endpoints

**Required scope:** `DEPLOY`

### `GET /canary/deploy/pre`

Runs pre-deploy readiness checks. Use this in your CI pipeline **before** deploying. A `"pass": false` result means the shop is not ready to accept a deployment (e.g. queue is too deep, or maintenance mode is already active from another process).

**Response 200:**

```json
{
  "ok": true,
  "data": {
    "pass": true,
    "checks": [
      { "name": "maintenance_not_active", "pass": true, "detail": { "maintenance_enabled": false, "sales_channel_ids": [] } },
      { "name": "queue_depth",            "pass": true, "detail": { "depth": 3, "threshold": 100 } },
      { "name": "failed_messages",        "pass": true, "detail": { "count": 0, "threshold": 0 } }
    ]
  },
  "meta": { "request_id": "...", "duration_ms": 8 }
}
```

`maintenance_not_active` fails when any active sales channel is in maintenance, whoever switched it on, or when the sales channels cannot be read. `sales_channel_ids` lists the channels in maintenance.

`queue_depth` and `failed_messages` count through Symfony Messenger (any transport that can count: Doctrine, Redis, AMQP; see the metrics endpoint). When a transport cannot be read, both fail, with the reason in `detail.error`; an unknown queue does not count as empty.

If any registered pre-deploy hook fails, its result appears in `checks` with `"pass": false` and the top-level `"pass"` becomes `false`.

---

### `POST /canary/deploy/post`

Runs post-deploy steps. Use this in your CI pipeline **after** deploying. Executes in order: OPcache reset, Shopware cache clear, readiness check, then any registered post-deploy hooks.

**Response 200:**

```json
{
  "ok": true,
  "data": {
    "pass": true,
    "steps": [
      { "name": "opcache_reset",    "pass": true, "duration_ms": 5,  "detail": {} },
      { "name": "cache_clear",      "pass": true, "duration_ms": 95, "detail": {} },
      { "name": "readiness_check",  "pass": true, "duration_ms": 12, "detail": { "status": "pass" } }
    ]
  },
  "meta": { "request_id": "...", "duration_ms": 115 }
}
```

---

### Maintenance mode

Maintenance mode is Shopware's own: the `maintenance` flag and IP allowlist of each sales channel, the same fields that `bin/console sales-channel:maintenance:enable` and the admin set. A sales channel in maintenance answers storefront and Store API requests with Shopware's maintenance page (`503`), except for requests from its IP allowlist.

Canary remembers which sales channels it switched on, and their previous IP allowlist. `DELETE` switches off only those channels and restores their allowlists. A sales channel that was already in maintenance before `PUT` (switched on in the admin or the CLI) is left as it is by both `PUT` and `DELETE`.

All three methods return the same state:

```json
{
  "ok": true,
  "data": {
    "enabled": true,
    "reason": "Scheduled database migration",
    "sales_channels": [
      { "id": "0190a1b2c3d4e5f60718293a4b5c6d7e", "name": "Storefront", "active": true,  "maintenance": true,  "managed": true },
      { "id": "0190a1b2c3d4e5f60718293a4b5c6d7f", "name": "Headless",   "active": true,  "maintenance": true,  "managed": true },
      { "id": "0190a1b2c3d4e5f60718293a4b5c6d80", "name": "Parked",     "active": false, "maintenance": false, "managed": false }
    ]
  },
  "meta": { "request_id": "...", "duration_ms": 5 }
}
```

| Field | Meaning |
|---|---|
| `enabled` | At least one **active** sales channel is in maintenance, whoever switched it on |
| `reason` | The reason given to `PUT` (or the default reason setting); `null` when Canary has no sales channel in maintenance. Shopware does not show it to customers |
| `sales_channels[].managed` | Canary switched this sales channel on and will switch it off on `DELETE` |

---

### `GET /canary/deploy/maintenance`

Returns the current maintenance state.

---

### `PUT /canary/deploy/maintenance`

Switches maintenance on. Calling it again adds sales channels or changes the allowlist; the allowlist restored on `DELETE` stays the one from before the first call.

**Request body** (optional JSON object, every field optional):

```json
{
  "reason": "Scheduled database migration",
  "sales_channel_ids": ["0190a1b2c3d4e5f60718293a4b5c6d7e"],
  "ip_allowlist": ["203.0.113.0/24", "2001:db8::1"]
}
```

| Field | Default | Description |
|---|---|---|
| `reason` | the **Default Maintenance Reason** setting | Free text, kept with the state |
| `sales_channel_ids` | every active sales channel | Sales channels to switch on |
| `ip_allowlist` | each channel's allowlist is left as it is | IP addresses or CIDR ranges that can still use the shop, e.g. your office or the CI runner for smoke tests. Replaces the allowlist of the channels Canary switches on |

**Response 400** if the body is not a JSON object, a field has the wrong type, an IP or CIDR is invalid, or a sales channel ID does not exist. Nothing is changed.

---

### `DELETE /canary/deploy/maintenance`

Switches maintenance off for the sales channels Canary switched on, and restores their IP allowlists. `enabled` in the response stays `true` while a sales channel that Canary did not switch on is still in maintenance; switch that one off in the admin or with `bin/console sales-channel:maintenance:disable`.

---

## Diagnostics endpoints

**Required scope:** `DIAGNOSTICS`

### `GET /canary/diag/env`

Returns PHP runtime info, Shopware version, and sanitised environment variables. Sensitive values (`TOKEN`, `PASSWORD`, `SECRET`, `KEY`, `DSN`, etc.) are replaced with `[REDACTED]`.

**Response 200:**

```json
{
  "ok": true,
  "data": {
    "php": {
      "version": "8.4.0",
      "memory_limit": "256M",
      "max_execution_time": 30,
      "extensions": ["opcache", "mbstring", "pdo_mysql", "..."]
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
  },
  "meta": { "request_id": "...", "duration_ms": 3 }
}
```

---

### `GET /canary/diag/config`

Returns a Shopware system config snapshot for a given namespace, plus built-in validation checks.

**Query parameters:**

| Param | Default | Description |
|---|---|---|
| `namespace` | `YorvoLabsCanary` | Config key namespace prefix to snapshot |

**Response 200:**

```json
{
  "ok": true,
  "data": {
    "namespace": "YorvoLabsCanary",
    "snapshot": {
      "YorvoLabsCanary.config.tokenMonitoring": "[REDACTED]",
      "YorvoLabsCanary.config.allowedCidrs": "10.0.0.0/8"
    },
    "validation": [
      { "name": "app_env",               "pass": true,  "message": "APP_ENV is 'prod'" },
      { "name": "queue_transport",       "pass": true,  "message": "MESSENGER_TRANSPORT_DSN is set" },
      { "name": "mailer_transport",      "pass": false, "message": "MAILER_DSN is not set" }
    ]
  },
  "meta": { "request_id": "...", "duration_ms": 5 }
}
```

---

### `GET /canary/diag/logs`

Tails the most recent application log file. Email addresses and IP addresses (IPv4 and IPv6) in log entries are masked to `[EMAIL]` and `[IP]`.

**Query parameters:**

| Param | Default | Range | Description |
|---|---|---|---|
| `lines` | `50` | 1–500 | Number of log entries to return |
| `level` | _(all)_ | `error`, `critical`, `warning`, `notice`, `info`, `debug` | Filter by severity |

**Response 200:**

```json
{
  "ok": true,
  "data": {
    "file": "shopware-2025-05-07.log",
    "format": "json",
    "lines_returned": 10,
    "entries": [
      {
        "message": "Order placed by [EMAIL]",
        "level": "info",
        "level_name": "INFO",
        "datetime": "2025-05-07T12:34:56+00:00",
        "context": {}
      }
    ]
  },
  "meta": { "request_id": "...", "duration_ms": 8 }
}
```

`format` is either `json` (Monolog structured) or `text` (plain log lines).

---

### `GET /canary/diag/queue`

Returns the message count of every Messenger transport, queue details from the Doctrine transport's `messenger_messages` table, and worker detection status.

`transports` works with every transport that can count messages (Doctrine, Redis, AMQP); a transport that cannot count (e.g. `sync://`) has `null`. When a transport cannot be read, `transports` is `{"error": "..."}`.

`failed.count` is the number of messages in the failure transport, counted through Messenger, so it is right with every transport. Only when the Messenger counts cannot be read does it fall back to the `messenger_messages` table. `queues` and `failed.oldest_failed_at` read that table, so they are only filled with the Doctrine transport.

A count that cannot be read is `null` with an `error` field, never `0`: `failed` gets `{"count": null, "oldest_failed_at": null, "error": "..."}`, and a queue in `queues` gets `"depth": null` with an `error`.

**Response 200:**

```json
{
  "ok": true,
  "data": {
    "transports": {
      "pending": 3,
      "failed": 0,
      "failure_transport": "failed",
      "counts": { "async": 3, "failed": 0, "low_priority": 0 }
    },
    "queues": [
      {
        "name": "async",
        "depth": 3,
        "oldest_age_seconds": 45
      }
    ],
    "failed": {
      "count": 0,
      "oldest_failed_at": null
    },
    "workers": {
      "detected": true,
      "note": "Process detection via /proc (Linux only)"
    }
  },
  "meta": { "request_id": "...", "duration_ms": 6 }
}
```

---

### `GET /canary/diag/plugins`

Lists all installed Shopware plugins.

**Response 200:**

```json
{
  "ok": true,
  "data": {
    "plugins": [
      {
        "name": "YorvoLabsCanary",
        "label": "YorvoLabs Canary",
        "version": "1.0.0",
        "active": true,
        "installed_at": "2025-05-01T10:00:00+00:00",
        "upgrade_version": null
      }
    ]
  },
  "meta": { "request_id": "...", "duration_ms": 4 }
}
```

---

## Admin UI proxy endpoints

These endpoints are only accessible from inside the Shopware admin panel. They are protected by Shopware's own JWT authentication (`canary:viewer` ACL privilege) rather than a Canary bearer token.

| Method | Path | Description |
|---|---|---|
| `GET` | `/api/_action/canary/diag/env` | Proxy to `GET /diag/env` |
| `GET` | `/api/_action/canary/diag/config` | Proxy to `GET /diag/config` |
| `GET` | `/api/_action/canary/diag/logs` | Proxy to `GET /diag/logs` |
| `GET` | `/api/_action/canary/diag/queue` | Proxy to `GET /diag/queue` |
| `GET` | `/api/_action/canary/diag/plugins` | Proxy to `GET /diag/plugins` |
| `GET` | `/api/_action/canary/cache/opcache` | Proxy to `GET /cache/opcache` |
| `POST` | `/api/_action/canary/cache/opcache/reset` | Proxy to `POST /cache/opcache/reset` |
| `POST` | `/api/_action/canary/cache/shopware` | Proxy to `POST /cache/shopware` |
| `GET` | `/api/_action/canary/info` | Token status + config summary |
| `GET` | `/api/_action/canary/deploy-hooks` | List registered hooks |
| `GET` | `/api/_action/canary/rate-limit-stats` | Current rate limit usage |
| `GET` | `/api/_action/canary/audit` | Tail audit log (`?lines=N`, max 500) |

The admin proxy calls the underlying action methods directly (no HTTP round-trip), so the Canary bearer tokens are **not** required for admin UI access.
