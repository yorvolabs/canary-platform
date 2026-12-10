# Contributing

Thanks for helping with Canary. This monorepo holds both packages; PHP, Composer and all tools run in Docker containers, driven by `make`.

## Repository layout

```
src/YorvoLabs/Canary/            yorvolabs/canary: framework-agnostic core library
src/YorvoLabs/Bridge/Shopware/   yorvolabs/canary-bridge-shopware: Shopware 6.6+ plugin
docs/                            documentation for both packages
docker/, compose.yml, Makefile   development environment
```

Each package is its own Composer package with its own `vendor/`, tests and tool configuration. On every push to `main`, the `split.yml` workflow copies each package folder to its own public repository. Open issues and pull requests here, in the monorepo.

## Requirements

- Docker with Docker Compose
- GNU Make

You do not need PHP on your machine.

## Setup

```bash
git clone https://github.com/yorvolabs/canary-platform.git
cd canary-platform
cp .env.example .env   # the defaults work for local development
make up                # start php, mysql and redis
make install           # composer install for both packages
```

Run `make` (or `make help`) to list all targets. `make shell` opens a shell in the PHP container (PHP 8.4 by default; set `PHP_VERSION` in `.env` and run `make build` to change it).

## Tests

```bash
make test                    # both packages (bridge: unit + functional)
make test-canary             # core: all suites (Unit, Functional, Integration)
make test-bridge-shopware    # bridge: Unit + Functional, no Shopware needed

make test-unit-canary        # single suites; also -bridge-shopware and test-functional-*
make test-filter-canary F=TokenAuthenticator          # one test class or method
make test-filter-bridge-shopware F=DatabaseCheckTest
```

The bridge's integration tests run inside a real Shopware installation:

```bash
make up-shopware             # first start installs Shopware and activates the plugin (about 5 minutes; follow with: make logs)
make test-integration
```

`make test-integration-ratelimit` and `make test-integration-prod` run the rate-limit and production-mode integration tests, each in isolation. To test against another Shopware version: `SHOPWARE_VERSION=~6.7.0 make build-shopware up-shopware`.

For coverage reports, build the PHP image with Xdebug (`make build-xdebug`), then run `make test-coverage-canary` or `make test-coverage-bridge-shopware`; the HTML report is written to the package's `.coverage/` folder.

## Code quality

```bash
make cs-check   # PHP-CS-Fixer, dry run: show violations
make cs-fix     # PHP-CS-Fixer: fix them
make stan       # PHPStan, both packages (or stan-canary, stan-bridge-shopware)
make lint       # PHP syntax check
```

- Style: PER-CS 2.0 (including its risky rules) with `declare(strict_types=1)` in every file; see `.php-cs-fixer.php` in each package.
- PHPStan runs at level 8 for both packages. New code must pass without new baseline entries or ignores.

## Before you open a pull request

```bash
make ci
```

This runs the same gates as the CI workflow (`.github/workflows/ci.yml`), for both packages: CS check, PHPStan and tests (bridge: Unit and Functional). CI runs them on PHP 8.2, 8.3 and 8.4; locally they run on the container's PHP version. Integration tests are not part of CI, so run `make test-integration` yourself when you change bridge behaviour.

## Pull requests

1. Fork the repository and create a branch from `main`.
2. Add tests for new behaviour and for bug fixes.
3. Update the documentation in `docs/` and the package `CHANGELOG.md` (under `Unreleased`) if users will notice the change.
4. Make sure `make ci` passes.
5. Open the pull request against `main` and describe what changed and why.

## Stopping the environment

```bash
make down
```

This stops and removes the containers; the named volumes (database, Shopware installation) are kept.

## Security issues

Do not open a public issue for a vulnerability. See [SECURITY.md](SECURITY.md).
