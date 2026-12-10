# YorvoLabs Canary

[![CI](https://github.com/yorvolabs/canary-platform/actions/workflows/ci.yml/badge.svg)](https://github.com/yorvolabs/canary-platform/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)

Secure, auditable HTTP endpoints for health monitoring, cache management and deployment automation.

Canary adds token-protected endpoints under one URL prefix (default `/canary`): liveness and readiness probes, Prometheus metrics, OPcache and cache clearing, pre- and post-deploy checks, maintenance mode and read-only diagnostics. Every request passes an IP allowlist, a rate limit and a scoped token check, and is written to an audit log.

This is the monorepo. It contains two Composer packages, each mirrored to its own repository:

| Package | What it is | Packagist |
|---|---|---|
| [`yorvolabs/canary-bridge-shopware`](src/YorvoLabs/Bridge/Shopware/) | Shopware 6.6+ plugin: the endpoints, CLI commands and an admin dashboard | [![Packagist](https://img.shields.io/packagist/v/yorvolabs/canary-bridge-shopware)](https://packagist.org/packages/yorvolabs/canary-bridge-shopware) |
| [`yorvolabs/canary`](src/YorvoLabs/Canary/) | Core library for Symfony 7.4 applications: request guard, runners, response format. No controllers or routes | [![Packagist](https://img.shields.io/packagist/v/yorvolabs/canary)](https://packagist.org/packages/yorvolabs/canary) |

Both require PHP 8.2+.

## Quick start (Shopware)

```bash
composer require yorvolabs/canary-bridge-shopware
bin/console plugin:refresh
bin/console plugin:install --activate YorvoLabsCanary
bin/console cache:clear
bin/console canary:token:generate monitoring   # prints CANARY_TOKEN_MONITORING=...
```

Add the printed line to your environment, clear the cache again, then:

```bash
curl -H "Authorization: Bearer $CANARY_TOKEN_MONITORING" https://your-shop.com/canary/health/live
```

[Getting Started](docs/getting-started.md) walks through this in detail, including the other token scopes and what to do when a request fails.

## Documentation

Start at the [documentation index](docs/index.md). The most used pages:

- [Getting Started](docs/getting-started.md): install, tokens, first request
- [API Reference](docs/api-reference.md): every endpoint with request and response
- [Configuration](docs/configuration.md): all environment variables and plugin settings
- [Authentication](docs/authentication.md): token scopes, IP allowlist, HTTPS, audit log
- [Admin UI](docs/admin-ui.md): the Shopware admin dashboard
- [Deployment Checklist](docs/deployment/checklist.md) and [CI/CD Integration](docs/deployment/ci-cd.md)

## Development

```bash
cp .env.example .env       # placeholder tokens are enough for the unit tests
make up                    # start the Docker services (php, mysql, redis)
make install               # composer install for both packages
make test-canary           # core library tests
make test-bridge-shopware  # bridge unit + functional tests
make help                  # all targets
```

See [CONTRIBUTING.md](CONTRIBUTING.md) for the full setup, integration tests and code style.

## Security

Please report vulnerabilities privately as described in [SECURITY.md](SECURITY.md).

## License

MIT, see [LICENSE](LICENSE).
