# yorvolabs/canary-bridge-shopware

[![CI](https://github.com/yorvolabs/canary-platform/actions/workflows/ci.yml/badge.svg)](https://github.com/yorvolabs/canary-platform/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/yorvolabs/canary-bridge-shopware)](https://packagist.org/packages/yorvolabs/canary-bridge-shopware)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)

Shopware 6.6+ plugin for secure, auditable HTTP endpoints for health monitoring, cache management and deployment automation, with a dashboard in the Shopware administration. It is the Shopware integration of [yorvolabs/canary](https://github.com/yorvolabs/canary), which it installs as a dependency.

## Features

- **Health probes**: liveness and readiness (database, cache, filesystem, Elasticsearch, message queue, mail delivery, scheduled tasks) for monitors, load balancers and Kubernetes. Optional token-free liveness for probes that cannot send a token, and a `canary:health:ready` console command for `exec` probes.
- **Metrics**: JSON or Prometheus text. Health check status and duration, OPcache, PHP memory, queue counts and business figures (orders, revenue, customers, active carts, newsletter sign-ups, products).
- **Cache management**: OPcache status and reset, clearing Shopware's object and HTTP caches, and a full cache flush.
- **Deploy lifecycle**: pre-deploy readiness check (no sales channel in maintenance, queue and failed-message thresholds, custom hooks), post-deploy verification (resets OPcache, clears caches, runs the health checks and custom hooks), maintenance mode per sales channel.
- **Diagnostics**: runtime information, configuration snapshot with secrets masked, configuration checks, log tail with emails and IPs masked, queue depth and workers, plugin list.
- **Access control**: one token per endpoint group plus an optional admin supertoken, several tokens per scope for rotation, IP allowlist, HTTPS required in production, rate limits, endpoint groups that can be switched off. Requests are written to an audit log (`var/log/canary_audit.log`).
- **Admin dashboard** at **Settings → YorvoLabs Canary**, with its own role permissions (view, run cache actions).
- **Extensible**: add health checks, deploy hooks and diagnostic checks as tagged Symfony services.

## Requirements

- PHP 8.2+
- Shopware 6.6+
- Write access for the PHP process to `var/canary/rate-limit/` and `var/log/`

## Installation

```bash
composer require yorvolabs/canary-bridge-shopware
bin/console plugin:refresh
bin/console plugin:install --activate YorvoLabsCanary
bin/console cache:clear
```

## Quick start

**1. Generate a token** for each scope you need (`monitoring`, `cache`, `deploy`, `diagnostics`, `mail`, or `admin` for all):

```bash
bin/console canary:token:generate monitoring
```

It prints a line such as `CANARY_TOKEN_MONITORING=3f9a...` (64 hex characters). The token is not stored: copy it now.

**2. Configure it**, either as an environment variable followed by `bin/console cache:clear`:

```dotenv
CANARY_TOKEN_MONITORING=<your-64-char-token>
```

or in the plugin settings (**Extensions → My extensions → YorvoLabs Canary → Configure**). A value in the plugin settings overrides the environment variable.

**3. Verify:**

```bash
curl -H "Authorization: Bearer $CANARY_TOKEN_MONITORING" \
     https://your-shop.com/canary/health/live
```

```json
{"ok": true, "data": {"status": "alive"}, "meta": {"request_id": "canary-...", "duration_ms": 1}}
```

With `APP_ENV=prod`, use HTTPS: plain HTTP requests are refused with `403`. [Getting Started](https://github.com/yorvolabs/canary-platform/blob/main/docs/getting-started.md#if-the-request-fails) explains the other error responses.

## Endpoints

All paths start with the route prefix, `canary` by default (`CANARY_ROUTE_PREFIX`). The `ADMIN` token works for every endpoint.

| Method | Path | Scope | Description |
|---|---|---|---|
| GET | `/canary/health/live` | MONITORING (none with `CANARY_PUBLIC_LIVENESS=true`) | Liveness probe |
| GET | `/canary/health/ready` | MONITORING | Readiness probe: all health checks |
| GET | `/canary/health/metrics` | MONITORING | Metrics, JSON or Prometheus (`Accept: text/plain`) |
| GET | `/canary/cache/opcache` | CACHE | OPcache status |
| POST | `/canary/cache/opcache/reset?confirm=true` | CACHE | Reset OPcache |
| POST | `/canary/cache/shopware` | CACHE | Clear the object cache and, if configured, the HTTP cache |
| POST | `/canary/cache/shopware/{pool}` | CACHE | Clear one pool: `object` or `http` |
| POST | `/canary/cache/adapters?confirm=true` | ADMIN | Full flush: Shopware's cache clear, then OPcache |
| GET | `/canary/deploy/pre` | DEPLOY | Pre-deploy readiness check |
| POST | `/canary/deploy/post` | DEPLOY | Post-deploy verification |
| GET / PUT / DELETE | `/canary/deploy/maintenance` | DEPLOY | Maintenance mode: status / enable / disable |
| GET | `/canary/diag/env` | DIAGNOSTICS | PHP and Shopware runtime information |
| GET | `/canary/diag/config` | DIAGNOSTICS | Configuration snapshot and configuration checks |
| GET | `/canary/diag/logs` | DIAGNOSTICS | Tail of the newest log file |
| GET | `/canary/diag/queue` | DIAGNOSTICS | Queue depth, failed messages, workers |
| GET | `/canary/diag/plugins` | DIAGNOSTICS | Plugin list with available updates |
| POST | `/canary/mail/test` | MAIL | Send one test mail to the configured address |

Console commands: `canary:token:generate <scope>` and `canary:health:ready [--json]`.

## Documentation

Full documentation: [github.com/yorvolabs/canary-platform/tree/main/docs](https://github.com/yorvolabs/canary-platform/tree/main/docs)

| Page | Description |
|---|---|
| [Getting Started](https://github.com/yorvolabs/canary-platform/blob/main/docs/getting-started.md) | Install, tokens, first request, troubleshooting |
| [API Reference](https://github.com/yorvolabs/canary-platform/blob/main/docs/api-reference.md) | All endpoints with full request and response shapes |
| [Configuration](https://github.com/yorvolabs/canary-platform/blob/main/docs/configuration.md) | All environment variables and plugin settings |
| [Authentication](https://github.com/yorvolabs/canary-platform/blob/main/docs/authentication.md) | Token scopes, IP allowlist, HTTPS, audit log, rotation |
| [Admin UI](https://github.com/yorvolabs/canary-platform/blob/main/docs/admin-ui.md) | The admin dashboard and its permissions |
| [Extending: Health Checks](https://github.com/yorvolabs/canary-platform/blob/main/docs/extending/health-checks.md) | Custom health checks |
| [Extending: Deploy Hooks](https://github.com/yorvolabs/canary-platform/blob/main/docs/extending/deploy-hooks.md) | Custom pre- and post-deploy hooks |
| [Extending: Diagnostic Checks](https://github.com/yorvolabs/canary-platform/blob/main/docs/extending/diagnostic-checks.md) | Custom diagnostic checks |
| [Deployment Checklist](https://github.com/yorvolabs/canary-platform/blob/main/docs/deployment/checklist.md) | Pre-production checklist |
| [CI/CD Integration](https://github.com/yorvolabs/canary-platform/blob/main/docs/deployment/ci-cd.md) | GitHub Actions, GitLab CI, Bitbucket Pipelines, Kubernetes examples |

## Security

Report vulnerabilities privately; see the [security policy](https://github.com/yorvolabs/canary-platform/blob/main/SECURITY.md).

## License

MIT, see [LICENSE](LICENSE).
