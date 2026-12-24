# yorvolabs/canary

[![CI](https://github.com/yorvolabs/canary-platform/actions/workflows/ci.yml/badge.svg)](https://github.com/yorvolabs/canary-platform/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/yorvolabs/canary)](https://packagist.org/packages/yorvolabs/canary)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)

Secure, auditable HTTP endpoints for health monitoring, cache management and deployment automation in Symfony-based applications.

This is the framework-independent core of YorvoLabs Canary. It contains the building blocks; it ships **no controllers or routes**.

- **Using Shopware 6.6+?** Install the plugin [`yorvolabs/canary-bridge-shopware`](https://github.com/yorvolabs/canary-bridge-shopware) instead. It provides the endpoints, CLI commands and an admin dashboard, and pulls in this package.
- **Using another Symfony 7.4 application?** Use this package and write a few thin controllers, as described below.

## What it provides

- **Request guard** (`RequestGuardSubscriber`): a `kernel.request` subscriber that protects every path under the route prefix (default `/canary`). In order: HTTPS in production, IP allowlist (IPv4 and IPv6 CIDRs), rate limit, scoped bearer token. Requests are recorded through an audit logger.
- **Token scopes**: `MONITORING`, `CACHE`, `DIAGNOSTICS`, `DEPLOY`, `MAIL`, each for one endpoint group, plus an `ADMIN` supertoken. Tokens are at least 64 characters, compared in constant time, and a scope can have several tokens for rotation without downtime.
- **Rate limiting**: sliding window per client IP (IPv6 per /64) and endpoint group. `FileBasedRateLimiter` keeps its state in files, with a cap of 10,000 bucket files per endpoint group; buckets are kept two minutes after their last request. Swap in your own `RateLimiterInterface` (for example Redis).
- **Runners**: `HealthCheckRunner`, `DeployHookRunner` and `DiagnosticsRunner` run your health checks, deploy hooks and diagnostic checks (typically collected from tagged services).
- **Responses**: `ResponseFactory` builds the JSON envelope (`ok`, `data`/`error`, `meta.request_id`, `meta.duration_ms`) and the error responses; `PrometheusFormatter` renders metrics in the Prometheus text format.
- **Configuration**: `Options`, built from `CANARY_*` environment variables, optionally overlaid by your own `ConfigProviderInterface`. Endpoint groups can be switched off with `CANARY_FEATURES`.
- **Masking**: `SensitiveValueMasker` redacts secrets in config snapshots and emails and IP addresses in log text.

Extension points: `HealthCheckInterface`, `DeployHookInterface`, `DiagnosticsInterface`, `ConfigProviderInterface`, `AuditLoggerInterface`, `RateLimiterInterface`.

## Requirements

- PHP 8.2+
- Symfony 7.4 components: `http-foundation`, `http-kernel`, `event-dispatcher`

## Installation

```bash
composer require yorvolabs/canary
```

## Quick start

1. **Wire the services** in your DI container: `Options` (from `Options::fromEnv()` or `Options::fromProvider()`), `TokenAuthenticator`, `IpAllowlistChecker`, a `RateLimiterInterface` (such as `FileBasedRateLimiter` with a writable directory), `ResponseFactory`, an `AuditLoggerInterface` implementation, and `RequestGuardSubscriber` tagged as `kernel.event_subscriber`. [Extending: New Bridge](https://github.com/yorvolabs/canary-platform/blob/main/docs/extending/new-bridge.md) shows the wiring step by step.

2. **Add controllers** under the prefix. The guard knows five endpoint groups, `/canary/health/`, `/canary/cache/`, `/canary/diag/`, `/canary/deploy/` and `/canary/mail/`; any other path under the prefix gets `404`. A minimal liveness controller returns `$responseFactory->ok(['status' => 'alive'], $requestId)`, where `$requestId` is the request attribute `_canary_request_id` set by the guard.

3. **Create a token** (64 hex characters) and set it in the environment:

   ```bash
   php -r "echo bin2hex(random_bytes(32)) . PHP_EOL;"
   ```

   ```dotenv
   CANARY_TOKEN_MONITORING=<your-64-char-token>
   ```

4. **Make a request:**

   ```bash
   curl -H "Authorization: Bearer $CANARY_TOKEN_MONITORING" https://your-app.com/canary/health/live
   ```

   ```json
   {"ok": true, "data": {"status": "alive"}, "meta": {"request_id": "canary-...", "duration_ms": 1}}
   ```

## Documentation

Full documentation: [github.com/yorvolabs/canary-platform/tree/main/docs](https://github.com/yorvolabs/canary-platform/tree/main/docs)

| Page | Description |
|---|---|
| [Extending: New Bridge](https://github.com/yorvolabs/canary-platform/blob/main/docs/extending/new-bridge.md) | Wiring the core into a framework other than Shopware |
| [Authentication](https://github.com/yorvolabs/canary-platform/blob/main/docs/authentication.md) | Token scopes, order of checks, IP allowlist, HTTPS, audit log, rotation |
| [Configuration](https://github.com/yorvolabs/canary-platform/blob/main/docs/configuration.md) | All environment variables and defaults |
| [API Reference](https://github.com/yorvolabs/canary-platform/blob/main/docs/api-reference.md) | Response envelope, error codes, and the Shopware bridge's endpoints |
| [Extending: Health Checks](https://github.com/yorvolabs/canary-platform/blob/main/docs/extending/health-checks.md) | Custom health checks |
| [Extending: Deploy Hooks](https://github.com/yorvolabs/canary-platform/blob/main/docs/extending/deploy-hooks.md) | Custom pre- and post-deploy hooks |
| [Extending: Diagnostic Checks](https://github.com/yorvolabs/canary-platform/blob/main/docs/extending/diagnostic-checks.md) | Custom diagnostic checks |
| [Deployment Checklist](https://github.com/yorvolabs/canary-platform/blob/main/docs/deployment/checklist.md) | Pre-production checklist |
| [CI/CD Integration](https://github.com/yorvolabs/canary-platform/blob/main/docs/deployment/ci-cd.md) | GitHub Actions, GitLab CI, Bitbucket Pipelines, Kubernetes examples |

## Security

Report vulnerabilities privately; see the [security policy](https://github.com/yorvolabs/canary-platform/blob/main/SECURITY.md).

## License

MIT, see [LICENSE](LICENSE).
