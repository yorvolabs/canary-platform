# YorvoLabs Canary: Documentation

Canary gives a Shopware 6.6+ shop (or any Symfony 7.4 or 8 application, through the core library) a set of token-protected HTTP endpoints for health monitoring, cache management and deployment automation. Every request passes an HTTPS check (in production), an IP allowlist, a rate limit and a scoped token check, and is written to an audit log.

## Where to start

| You want to | Read |
|---|---|
| Install Canary in Shopware and make the first request | [Getting Started](getting-started.md) |
| Look up an endpoint, its parameters and responses | [API Reference](api-reference.md) |
| Prepare a production rollout | [Deployment Checklist](deployment/checklist.md) |
| Call Canary from a pipeline or a Kubernetes probe | [CI/CD Integration](deployment/ci-cd.md) |
| Use Canary in a Symfony application without Shopware | [Extending: New Bridge](extending/new-bridge.md) |

## Packages

| Package | Composer name | Purpose |
|---|---|---|
| **Shopware bridge** | `yorvolabs/canary-bridge-shopware` | Shopware 6.6+ plugin: the endpoints, CLI commands, plugin settings and admin dashboard. Installs the core library as a dependency |
| **Core** | `yorvolabs/canary` | Framework-independent building blocks: request guard (tokens, IP allowlist, rate limit, audit), health/deploy/diagnostics runners, response format, extension contracts. No controllers or routes |

## All pages

| Page | What it covers |
|---|---|
| [Getting Started](getting-started.md) | Installation, tokens, first request, troubleshooting |
| [Authentication](authentication.md) | Token scopes, Bearer scheme, order of checks, IP allowlist, HTTPS, audit log, token rotation |
| [API Reference](api-reference.md) | Every endpoint: method, path, parameters, response shapes, status codes |
| [Configuration](configuration.md) | All environment variables and plugin settings, with defaults |
| [Admin UI](admin-ui.md) | The dashboard in the Shopware administration, and its permissions |
| [Extending: Health Checks](extending/health-checks.md) | Adding custom readiness checks |
| [Extending: Deploy Hooks](extending/deploy-hooks.md) | Adding custom pre- and post-deploy hooks |
| [Extending: Diagnostic Checks](extending/diagnostic-checks.md) | Adding custom configuration checks |
| [Extending: New Bridge](extending/new-bridge.md) | Wiring the core library into another framework |
| [Deployment Checklist](deployment/checklist.md) | Pre-production checklist |
| [CI/CD Integration](deployment/ci-cd.md) | Pipeline examples, maintenance window, Kubernetes probes |

## Quick reference

Endpoints of the Shopware bridge. All paths start with the route prefix, `canary` by default (`CANARY_ROUTE_PREFIX`). Each group needs the token of its scope; the `ADMIN` token works everywhere.

| Method | Path | Scope | Purpose |
|---|---|---|---|
| GET | `/canary/health/live` | MONITORING | Liveness probe. No token needed with `CANARY_PUBLIC_LIVENESS=true` |
| GET | `/canary/health/ready` | MONITORING | Readiness: runs all health checks, `503` if one fails |
| GET | `/canary/health/metrics` | MONITORING | Metrics as JSON, or Prometheus text with `Accept: text/plain` |
| GET | `/canary/cache/opcache` | CACHE | OPcache status |
| POST | `/canary/cache/opcache/reset?confirm=true` | CACHE | Reset OPcache |
| POST | `/canary/cache/shopware` | CACHE | Clear the object cache and, if configured, the HTTP cache |
| POST | `/canary/cache/shopware/{pool}` | CACHE | Clear one pool: `object` or `http` |
| POST | `/canary/cache/adapters?confirm=true` | ADMIN | Full flush: Shopware's own cache clear, then OPcache |
| GET | `/canary/deploy/pre` | DEPLOY | Pre-deploy readiness check |
| POST | `/canary/deploy/post` | DEPLOY | Post-deploy verification |
| GET | `/canary/deploy/maintenance` | DEPLOY | Maintenance state per sales channel |
| PUT | `/canary/deploy/maintenance` | DEPLOY | Enable maintenance mode |
| DELETE | `/canary/deploy/maintenance` | DEPLOY | Disable maintenance mode |
| GET | `/canary/diag/env` | DIAGNOSTICS | PHP and Shopware runtime information, environment variables with secrets masked |
| GET | `/canary/diag/config` | DIAGNOSTICS | System config snapshot (default namespace `YorvoLabsCanary`, secrets masked) and configuration checks |
| GET | `/canary/diag/logs` | DIAGNOSTICS | Tail of the newest log file, emails and IPs masked |
| GET | `/canary/diag/queue` | DIAGNOSTICS | Queue depth, failed messages, worker detection |
| GET | `/canary/diag/plugins` | DIAGNOSTICS | Plugin list with versions and available updates |
| POST | `/canary/mail/test` | MAIL | Send one test mail to the configured address |

Console commands:

| Command | Purpose |
|---|---|
| `bin/console canary:token:generate <scope>` | Print a new random token as a ready-to-paste `CANARY_TOKEN_<SCOPE>=...` line |
| `bin/console canary:health:ready [--json]` | Run the readiness checks in-process; exit code `1` when one fails (for `exec` probes and Docker `HEALTHCHECK`) |
