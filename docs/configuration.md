# Configuration

Canary is configured with environment variables. In the Shopware plugin, most settings can also be set in the plugin configuration: in the Shopware administration, open **Extensions → My extensions** and choose **Configure** for YorvoLabs Canary. The fields are stored in `system_config` as `YorvoLabsCanary.config.<admin key>`.

How a value is chosen:

1. A non-empty plugin configuration field wins. It replaces the environment variable; the two are not combined (for tokens, the field's tokens replace the variable's tokens).
2. Otherwise the environment variable is used.
3. If both are empty or unset, the built-in default applies.

After changing an environment variable, run `bin/console cache:clear`. For `CANARY_ROUTE_PREFIX` this is required (see [Routing](#routing)).

## All settings

| Env var | Admin key | Default | Section |
|---|---|---|---|
| `CANARY_TOKEN_MONITORING` | `tokenMonitoring` | _(not set)_ | [Tokens](#tokens) |
| `CANARY_TOKEN_CACHE` | `tokenCache` | _(not set)_ | [Tokens](#tokens) |
| `CANARY_TOKEN_DIAGNOSTICS` | `tokenDiagnostics` | _(not set)_ | [Tokens](#tokens) |
| `CANARY_TOKEN_DEPLOY` | `tokenDeploy` | _(not set)_ | [Tokens](#tokens) |
| `CANARY_TOKEN_MAIL` | `tokenMail` | _(not set)_ | [Tokens](#tokens) |
| `CANARY_TOKEN_ADMIN` | `tokenAdmin` | _(not set)_ | [Tokens](#tokens) |
| `CANARY_ALLOWED_CIDRS` | `allowedCidrs` | _(empty: all IPs allowed)_ | [Access control](#access-control) |
| `APP_ENV` | — | `prod` if unset | [HTTPS](#https) |
| `CANARY_RATE_LIMIT_HEALTH` | `rateLimitHealth` | `60` | [Rate limiting](#rate-limiting) |
| `CANARY_RATE_LIMIT_MUTATION` | `rateLimitMutation` | `10` | [Rate limiting](#rate-limiting) |
| `CANARY_DEPLOY_QUEUE_THRESHOLD` | `queueThreshold` | `100` | [Deploy thresholds](#deploy-thresholds) |
| `CANARY_DEPLOY_FAILED_THRESHOLD` | `failedThreshold` | `0` | [Deploy thresholds](#deploy-thresholds) |
| `CANARY_MAIL_FAILURE_THRESHOLD` | `mailFailureThreshold` | `2` | [Mail delivery](#mail-delivery) |
| `CANARY_MAIL_TEST_RECIPIENT` | `mailTestRecipient` | _(not set: no test mails)_ | [Test mail](#test-mail) |
| `CANARY_SCHEDULED_TASK_OVERDUE_MINUTES` | `scheduledTaskOverdueMinutes` | `120` | [Scheduled tasks](#scheduled-tasks) |
| `CANARY_NON_CRITICAL_CHECKS` | `nonCriticalChecks` | _(empty: every check can fail readiness)_ | [Non-critical checks](#non-critical-checks) |
| `CANARY_ROUTE_PREFIX` | — | `canary` | [Routing](#routing) |
| `CANARY_FEATURES` | — | _(empty: all groups enabled)_ | [Feature flags](#feature-flags) |
| `CANARY_PUBLIC_LIVENESS` | — | `false` | [Probes](#probes) |
| — | `maintenanceReason` | _(none)_ | [Maintenance mode](#maintenance-mode) |

A dash means the setting has no admin field (environment only) or no environment variable (admin only).

---

## Tokens

| Env var | Admin key | Grants access to |
|---|---|---|
| `CANARY_TOKEN_MONITORING` | `tokenMonitoring` | `/health/*` |
| `CANARY_TOKEN_CACHE` | `tokenCache` | `/cache/*` |
| `CANARY_TOKEN_DIAGNOSTICS` | `tokenDiagnostics` | `/diag/*` |
| `CANARY_TOKEN_DEPLOY` | `tokenDeploy` | `/deploy/*` |
| `CANARY_TOKEN_MAIL` | `tokenMail` | `/mail/*` |
| `CANARY_TOKEN_ADMIN` | `tokenAdmin` | Every endpoint (supertoken) |

- Configure only the scopes you use. An endpoint whose scope has no token (and no `ADMIN` token is set) answers `503 Service Unavailable`.
- Every token must be at least 64 characters. A shorter token is a configuration error, not ignored.
- A setting can hold several tokens, separated by commas; all of them are accepted. Use this to [rotate a token](authentication.md#token-rotation) without downtime. Spaces around each token are ignored. Tokens cannot contain commas (generated tokens never do).

Generate tokens as 32 random bytes, hex-encoded (64 characters):

```bash
# Shopware plugin:
bin/console canary:token:generate <scope>
# any shell:
php -r "echo bin2hex(random_bytes(32)) . PHP_EOL;"
```

Scopes, the bearer scheme and how tokens are compared are described in [Authentication](authentication.md#token-scopes).

---

## Access control

| Env var | Admin key | Default | Description |
|---|---|---|---|
| `CANARY_ALLOWED_CIDRS` | `allowedCidrs` | _(empty)_ | Comma-separated IPv4 and IPv6 CIDR ranges allowed to call Canary. Empty allows every IP. |

```dotenv
# Single IP
CANARY_ALLOWED_CIDRS=203.0.113.42/32

# Private networks + a monitoring service + IPv6 localhost
CANARY_ALLOWED_CIDRS=10.0.0.0/8,172.16.0.0/12,198.51.100.0/24,::1/128
```

Each entry needs a prefix length (`/32` for a single IPv4 address, `/128` for a single IPv6 address). A malformed entry is a configuration error, not skipped. Setting an allowlist is strongly recommended in production.

Behind a reverse proxy or load balancer, Canary sees the client IP only if Symfony trusts the proxy; see [Trusted proxies](authentication.md#trusted-proxies).

---

## HTTPS

| Env var | Admin key | Default | Description |
|---|---|---|---|
| `APP_ENV` | — | `prod` if unset | With exactly `prod`, plain HTTP requests are rejected with `403 Forbidden`. Any other value (`dev`, `test`, ...) allows HTTP. |

`APP_ENV` is the application's own environment setting, not a Canary setting; Canary only reads it. See [HTTPS enforcement](authentication.md#https-enforcement).

---

## Rate limiting

| Env var | Admin key | Default | Applies to |
|---|---|---|---|
| `CANARY_RATE_LIMIT_HEALTH` | `rateLimitHealth` | `60` | `/health/*` (except [public liveness](#probes), which is not rate limited) |
| `CANARY_RATE_LIMIT_MUTATION` | `rateLimitMutation` | `10` | `/cache/*`, `/diag/*` and `/deploy/*` |

Values are requests per minute, counted per client IP (IPv6: per /64 network) and endpoint group, over a sliding 60-second window. Each limit must be a whole number of at least 1; an empty value means the default. Any other value (`0`, `abc`) is a configuration error, like a token that is too short.

When a limit is reached, Canary answers `429 Too Many Requests` with a `Retry-After: <seconds>` header.

The limit is checked after the IP allowlist and before the token, so every request that passes the allowlist counts, including requests with a missing or wrong token. See [Authentication flow](authentication.md#authentication-flow).

### Default rate limiter

The Shopware plugin stores the counters as JSON files in `var/canary/rate-limit/` (created if missing; the PHP process needs write access):

- There is one file per endpoint group and client IP. The groups are health, mutation (cache, diagnostics, deploy and mail) and public liveness.
- Files without a request in the last two minutes are deleted automatically, so a client that calls once a minute keeps its file.
- Each group has its own cap of 10,000 files (`FileBasedRateLimiter::DEFAULT_MAX_BUCKETS`, the second constructor argument). When a group is at its cap, requests from new IPs share one bucket for that group, limited like any other bucket; callers that already have a bucket keep it. When that shared bucket is used up, a request with a valid token for the endpoint is counted in a bucket of its own, keyed by the token (key group `token`), instead of being refused. Token checks in that state are limited per group (key group `authtry`) to the group's rate limit times the number of tokens that open it; requests without a token do not count. Once that limit is reached, requests get `429` without a token check until the window moves on. One group reaching its cap does not affect the others. The [admin](admin-ui.md#tools) rate-limit stats (`overflow_in_use`) show which groups are sharing that bucket.
- If the storage cannot be used (the directory or a file cannot be opened, read, written, or locked within two seconds), `/health/*` is still served and the other groups answer `503 Service Unavailable`.

For high-traffic deployments, implement a custom `RateLimiterInterface`, for example backed by Redis. See [Extending: New Bridge](extending/new-bridge.md#custom-rate-limiter).

---

## Deploy thresholds

| Env var | Admin key | Default | Description |
|---|---|---|---|
| `CANARY_DEPLOY_QUEUE_THRESHOLD` | `queueThreshold` | `100` | Highest number of pending messages that still passes |
| `CANARY_DEPLOY_FAILED_THRESHOLD` | `failedThreshold` | `0` | Highest number of failed (dead-letter) messages that still passes |

The thresholds are used in two places:

- `GET /deploy/pre`: the `queue_depth` and `failed_messages` checks fail when a count is above its threshold.
- `GET /health/ready`: the `message_queue` check reports `warn` (not `fail`) when a count is above its threshold.

Use whole numbers. The values are not validated: a value that is not a number counts as `0`.

---

## Mail delivery

| Env var | Admin key | Default | Description |
|---|---|---|---|
| `CANARY_MAIL_FAILURE_THRESHOLD` | `mailFailureThreshold` | `2` | Failed mails in a row from which the `mail_delivery` check of `GET /health/ready` reports `warn` |

The value must be a whole number of at least 1; an empty value means the default. Any other value is a configuration error.

Canary records the result of every mail the shop sends, and of its own [test mails](#test-mail). What counts:

- **Counted:** mails handed to the mail server or `sendmail`, from any mail agent, in the web request or in the queue worker. A mail the server refuses counts as a failure too, also when only the recipient's address is wrong. With `1`, one mistyped address is therefore enough for a warning.
- **Counted more than once:** a queued mail that fails is retried by the worker, and each attempt counts.
- **Not counted:** mails while delivery is disabled, mails discarded by `null://null`, and mails that fail before they reach the mail server (template errors, or an invalid mail agent setting).

The result is kept in the database table `yorvolabs_canary_mail_state`: the times of the last success and failure, the number of failures since the last success, and a short error text with addresses and credentials masked. It never holds recipients, subjects or mail content. The plugin's migration creates the table; uninstalling the plugin without keeping its data removes it.

Limits:

- `pass` means that the mail server accepted the mail, not that it reached the inbox.
- A warning stays until the next mail is sent successfully, so in a quiet shop it can outlast the problem. Likewise, a problem is only noticed when the shop sends mail. A regular [test mail](#test-mail) covers both.
- `warn` keeps `/health/ready` at `200`. Alert on the metric `canary_health_check_mail_delivery == 2` or on the check's status in the JSON, not on the HTTP status, and **do not send that alert by mail through the same server**.

---

## Test mail

| Env var | Admin key | Default | Description |
|---|---|---|---|
| `CANARY_MAIL_TEST_RECIPIENT` | `mailTestRecipient` | _(not set)_ | The one address that `POST /mail/test` sends to |

[`POST /mail/test`](api-reference.md#post-canarymailtest) sends one fixed mail and reports whether the mail server accepted it. Use it to confirm a fix right away, or call it regularly to notice a problem while the shop sends no mail itself. It needs its own token, `CANARY_TOKEN_MAIL`.

- The recipient comes from this setting only and never from the request, so the endpoint cannot be used to send spam. It must be exactly one address without a name. While it is empty or invalid, the endpoint answers `409` and sends nothing.
- At most 6 test mails per hour are sent for the whole shop, from any IP address and on any web server. This limit is fixed and applies on top of the [rate limit](#rate-limiting). It is counted in the database table `yorvolabs_canary_mail_test`, which the plugin's migration creates.
- `/diag/env` and `/diag/config` show the recipient as `[REDACTED]`.

An hourly call, for example from cron on a machine other than the shop's server. `curl -f` fails unless the mail was sent, so the job itself can raise the alert:

```cron
17 * * * * curl -fsS -m 60 -X POST -H "Authorization: Bearer $CANARY_TOKEN_MAIL" https://your-shop.example/canary/mail/test
```

Limits:

- Test mails count for the `mail_delivery` check like any other mail. With an hourly call and the default threshold of 2, that check warns at the second failed call in a row; the call itself reports the first one.
- The mail is sent in the web request. If the shop's mails are sent by a queue worker on another machine or in another container, a test mail does not show that the worker can send, and a successful one still clears a warning caused by the worker.

---

## Scheduled tasks

| Env var | Admin key | Default | Description |
|---|---|---|---|
| `CANARY_SCHEDULED_TASK_OVERDUE_MINUTES` | `scheduledTaskOverdueMinutes` | `120` | Minutes a scheduled task may be late before the `scheduled_tasks` check of `GET /health/ready` reports `warn` |

The value must be a whole number of at least 1; an empty value means the default. Any other value is a configuration error. Set it higher than the interval at which the shop runs `bin/console scheduled-task:run`.

The check warns when:

- **A task is overdue:** its status is `scheduled` or `queued`, and its planned time passed longer ago than the limit. Usually the scheduler (`scheduled-task:run`) or the queue worker (`messenger:consume`) is not running. If only one task is listed, its plugin may be gone: run `bin/console scheduled-task:register`.
- **A task failed:** its status is `failed`. Shopware does not run such a task again by itself. Fix the cause, then run `bin/console scheduled-task:run-single <name>`, which also puts it back on schedule.

Limits:

- Shopware reschedules most tasks after an error, so an error in a task is usually only visible in the log.
- Tasks that are `running`, `skipped` or `inactive` are not checked.
- Shops without a worker, which rely on the admin worker, run tasks only while someone has the administration open. There the check warns after quiet hours.
- `warn` keeps `/health/ready` at `200`. Alert on the metric `canary_health_check_scheduled_tasks == 2`.

---

## Routing

| Env var | Admin key | Default | Description |
|---|---|---|---|
| `CANARY_ROUTE_PREFIX` | — | `canary` | URL prefix for all Canary endpoints |

| Value | Liveness URL |
|---|---|
| `canary` (default) | `/canary/health/live` |
| `ops` | `/ops/health/live` |
| _(empty)_ | `/canary/health/live` (falls back to the default) |

Leading slashes and surrounding spaces are removed (`/ops` is the same as `ops`).

Run `bin/console cache:clear` after changing the prefix. The route table is built from it, and the Shopware plugin also compiles it into the container (so that the storefront's sales-channel lookup skips Canary paths). Until the cache is cleared, requests on the new prefix are answered by the storefront instead of Canary.

---

## Non-critical checks

| Env var | Admin key | Default | Description |
|---|---|---|---|
| `CANARY_NON_CRITICAL_CHECKS` | `nonCriticalChecks` | _(empty)_ | Comma-separated names of the health checks whose failure is only a warning |

By default every failed health check makes `GET /health/ready` answer `503`, which takes the shop out of rotation. List the checks your shop can run without:

```dotenv
CANARY_NON_CRITICAL_CHECKS=elasticsearch,message_queue
```

A failure of a listed check is reported as `warn`, with its error and `"non_critical": true` in `detail`. This applies everywhere the checks run:

- `GET /health/ready` stays at `200`, and `bin/console canary:health:ready` exits with `0`.
- The `readiness_check` step of `POST /deploy/post` passes.
- The metric `canary_health_check_<name>` is `2` (warn) instead of `0` (fail). **An alert on `0` no longer fires for a listed check**; alert on `!= 1` instead.

Names are the check names from the `/health/ready` response, [custom checks](extending/health-checks.md) included, and are case-sensitive. An unknown name has no effect; the `non_critical_checks` configuration check (`GET /diag/config`, admin dashboard) reports it.

---

## Feature flags

| Env var | Admin key | Default | Description |
|---|---|---|---|
| `CANARY_FEATURES` | — | _(empty: all enabled)_ | Comma-separated list of the endpoint groups to enable |

Group names (lower case): `health`, `cache`, `diagnostics`, `deploy`, `mail`. Unknown names are ignored, so a list without any valid name disables every group.

```dotenv
# Only health and diagnostics; cache, deploy and mail are disabled
CANARY_FEATURES=health,diagnostics

# All groups (default)
CANARY_FEATURES=
```

A disabled group answers `404 Not Found` before any other check, and the request is not audited. The response is the same as for a path under the prefix that matches no group, so a caller cannot tell a disabled group from a route that does not exist. Enabled groups still answer `401` to a caller without a token, so this does not hide which groups are enabled.

---

## Probes

| Env var | Admin key | Default | Description |
|---|---|---|---|
| `CANARY_PUBLIC_LIVENESS` | — | `false` | When `true`, `GET`/`HEAD /{prefix}/health/live` answers without token, HTTPS or IP allowlist check |

`true`, `1`, `on` and `yes` switch it on; any other value leaves it off.

Kubernetes `httpGet` probes and most load balancer health checks cannot send a bearer token and call the pod over plain HTTP. With `CANARY_PUBLIC_LIVENESS=true` they can call the liveness endpoint:

- It returns only `{"status": "alive"}`. Anyone who can reach it learns that Canary is installed under this prefix.
- It is not rate limited and keeps no rate-limit state: it does no work and always gives the same answer.
- Successful anonymous calls are not written to the audit log.
- Every other endpoint, `/health/ready` included, still requires a token.

In Shopware, `/health/live` also needs the database: Shopware loads its plugins from it, so while the database is unreachable every request gets `500`. See the note on database outages in [CI/CD Integration](deployment/ci-cd.md#kubernetes-rolling-deploy-with-health-probes).

For readiness, run `bin/console canary:health:ready` (as an `exec` probe or Docker `HEALTHCHECK`). It runs the readiness checks in-process and exits with `1` when one fails; `--json` prints the result as JSON.

---

## Maintenance mode

| Env var | Admin key | Default | Description |
|---|---|---|---|
| — | `maintenanceReason` | _(none)_ | **Default Maintenance Reason**: recorded when `PUT /deploy/maintenance` has no reason in its body and no reason is recorded yet |

Maintenance mode uses the `maintenance` flag of each Shopware sales channel (see [API Reference](api-reference.md#maintenance-mode)), so it persists across deploys. Canary keeps the sales channels it switched on, their previous IP allowlists and the reason in `system_config` under `YorvoLabsCanary.state.maintenance`.

---

## Filesystem requirements

| Path | Purpose | Used by |
|---|---|---|
| `var/canary/rate-limit/` | Rate limit counters | `FileBasedRateLimiter` |
| `var/log/canary_audit.log` | Audit log | `MonologAuditLogger` |

Both paths are relative to the Shopware project root. The PHP process needs read and write access to both.

### Audit log rotation

By default the plugin writes the `canary_audit` channel with a plain `stream` handler to one file, `var/log/canary_audit.log`, with **no rotation and no retention limit**. Add rotation yourself, either at OS level (`logrotate`) or by overriding the `canary_audit` handler in `config/packages/monolog.yaml`:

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

With `rotating_file`, Monolog writes `canary_audit-YYYY-MM-DD.log`. The admin audit view shows `canary_audit.log` if it exists, otherwise the newest of the dated files. What the audit log contains is described in [Audit logging](authentication.md#audit-logging).
