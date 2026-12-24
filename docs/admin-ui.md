# Admin UI

The Shopware bridge adds a dashboard to the Shopware administration at **Settings → YorvoLabs Canary**. It shows health, business figures, the message queue, plugins and logs, and offers a few cache actions.

The dashboard is not where Canary is configured. Tokens, IP allowlist, rate limits and deploy thresholds are plugin settings: **Extensions → My extensions → YorvoLabs Canary → Configure**. See [Configuration](configuration.md).

## Permissions

Administrators can use everything. For other users, give their role one of these in **Settings → Users & permissions → Roles → Additional permissions → YorvoLabs Canary**:

| Permission | Privilege | Allows |
|---|---|---|
| View dashboard | `canary:viewer` | Open the dashboard and read every tab |
| Run cache actions | `canary:operator` | Also reset OPcache and clear the Shopware caches (Tools tab). Includes View dashboard |

Without View dashboard, the module is not in the Settings menu. Without Run cache actions, the cache buttons are disabled, and the server refuses the calls (`403`) as well.

## How it gets its data

The dashboard calls the Admin API routes `/api/_action/canary/*` with the user's normal administration login. These routes call Canary's controllers directly inside Shopware, so no Canary bearer token is needed, and the checks of the public endpoints (token, IP allowlist, HTTPS, rate limit, `CANARY_FEATURES`) do not apply; access is controlled only by the permissions above. The routes are listed in the [API Reference](api-reference.md#admin-ui-proxy-endpoints).

Data is loaded when you open a tab. The **Refresh** button at the top reloads the current tab.

---

## Tabs

### Overview

**System status.** The overall readiness result (*All Systems Operational*, *System Warning* or *System Degraded*), how many checks pass, and each health check with its duration. These are the checks of `GET /health/ready`.

**Commerce Pulse.** Business figures for a time window you choose: last 1 hour, 6 hours, 24 hours (default) or 7 days.

| Figure | Meaning |
|---|---|
| Revenue | Sum of the order totals in the window, in the shop's default currency |
| Orders | Orders placed in the window |
| Active Carts | Carts started or updated in the window |
| New Customers | Customer registrations in the window |
| Newsletter | New confirmed newsletter sign-ups in the window |
| Products | Main products (variants not counted); not limited to the window |

**Queue Health.** Failed messages, pending messages, whether a worker is running, and the age of the oldest pending message, with a status:

| Status | When |
|---|---|
| Queue Unreadable | The queue counts could not be read; counts show `—` |
| Messages Failed | At least one message is in the failure transport |
| No Workers Detected | No `messenger:consume` process was found (see [Queue](#queue)) |
| Processing Slow | The oldest pending message is older than 5 minutes |
| Queue Backlog | More than 100 messages are pending |
| Processing Normally | None of the above |

These dashboard thresholds are fixed. The pre-deploy check uses its own, configurable thresholds (`CANARY_DEPLOY_QUEUE_THRESHOLD`, `CANARY_DEPLOY_FAILED_THRESHOLD`). **Inspect Queue** opens the Queue tab.

**Configuration Checks.** The results of the diagnostic checks (built in: `app_env`, `queue_transport`, `mailer_transport`, `token_strength`, `non_critical_checks`, plus any [custom ones](extending/diagnostic-checks.md)), and for each token scope whether a token is configured. Token values are never shown.

**Deploy Hooks.** The registered [deploy hooks](extending/deploy-hooks.md) and their phase (`pre` or `post`).

**Rate Limiting.** The configured health and mutation limits (requests per minute), the number of active rate-limit buckets and the total requests counted in the last 60 seconds. The underlying API response (`/api/_action/canary/rate-limit-stats`) also gives the active buckets per group, the cap per group (10,000), and `overflow_in_use`: the groups that have reached their cap, where requests from new IPs share one bucket. See [Configuration: Rate limiting](configuration.md#rate-limiting).

---

### Queue

The message queue in detail: pending messages, failed messages and the age of the oldest pending message.

- **Counts** come from Symfony Messenger and cover every transport (Doctrine, Redis, AMQP). A count that cannot be read shows `—`, never `0`.
- **Breakdown by Queue** lists each queue with its depth and the age of its oldest message when the Doctrine transport is used; with other transports it lists the count per transport, without ages.
- **Oldest failed at** shows when the oldest failed message failed (Doctrine transport only, and only when there are failed messages).
- **Workers online/offline** shows whether a `messenger:consume` process is running. Detection reads `/proc`, so it works only on Linux and sees only processes on the same machine or container as the web server. Workers in a separate container are reported as offline.

---

### Plugins

All plugins known to Shopware, installed or not, with counts of active, inactive and updatable plugins. For each plugin: technical name, installed version, Active/Inactive, and the available version if an update exists.

---

### Logs

The tail of a log file in `var/log/`, with email addresses replaced by `[EMAIL]` and IPv4 and IPv6 addresses by `[IP]`.

- **File** chooses the log file. The default, *Latest file*, is the most recently modified `.log` file.
- **Show last** sets the number of entries: 10, 25 (default), 50 or 100.
- **Counters** show how many of the loaded entries are errors, warnings, info and debug.
- **Filter** narrows the loaded entries by text (level, message or context).
- Monolog JSON lines are shown as expandable entries with their full context; plain-text lines are shown as they are.

The API endpoint behind this tab accepts up to 500 lines and a `level` filter; see [`GET /diag/logs`](api-reference.md#get-canarydiaglogs).

---

### Tools

**OPcache.** Whether OPcache is enabled (and whether it is full or a restart is pending), hit rate, cached scripts, hits, misses, memory use and wasted memory. **Reset OPcache** resets it, like `POST /cache/opcache/reset`.

**Shopware Cache.** **Clear All Caches** clears the object cache and, if configured, the HTTP cache, like `POST /cache/shopware`. Container and routing caches are not affected.

Both buttons need the Run cache actions permission.

**Token Generator.** Choose a scope and generate a token: 32 random bytes as 64 hex characters, created in the browser and never sent to the server. **Copy .env Line** copies it as `CANARY_TOKEN_<SCOPE>=...`. Then put it in your environment or the plugin settings; the dashboard does not save it.

**External API Endpoints.** The public Canary endpoints with method, scope and full URL (built from `APP_URL` and the route prefix). Click a path to copy its URL.

---

## URL parameters

- `?tab=overview|queue|plugins|logs|tools` opens a tab directly; the dashboard keeps the parameter up to date as you switch tabs.
- `?demo=1` shows built-in sample data and makes no API calls. Use it for screenshots and design reviews.

## Translations

The menu entry, the permission names, the **Refresh** button and the permission hints are translated into English (`en-GB`) and German (`de-DE`). The rest of the dashboard is in English only. The snippet files are in `src/Resources/app/administration/src/snippet/` of the bridge package.
