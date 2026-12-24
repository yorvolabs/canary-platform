# Extending: Writing a New Bridge

A bridge wires the core library `yorvolabs/canary` into an application: it registers the services, provides controllers and routes, and connects Canary to the application's configuration and logging. The Shopware plugin `yorvolabs/canary-bridge-shopware` is the reference implementation (`src/YorvoLabs/Bridge/Shopware` in the monorepo).

This page shows a bridge for a Symfony 7.4 application. The core requires `symfony/http-foundation`, `symfony/http-kernel` and `symfony/event-dispatcher` `^7.4`.

## What the core provides

| Component | Class | Role |
|---|---|---|
| Request guard | `Auth\RequestGuardSubscriber` | `kernel.request` subscriber (priority 256): route groups, HTTPS, IP allowlist, rate limit, token, audit |
| Token check | `Auth\TokenAuthenticator` | Bearer token validation and scope check |
| IP allowlist | `Auth\IpAllowlistChecker` | CIDR matching, IPv4 and IPv6 |
| Rate limiters | `RateLimit\FileBasedRateLimiter`, `RateLimit\InMemoryRateLimiter` | File-based for production; in-memory for tests and development |
| Runners | `Health\HealthCheckRunner`, `Diagnostics\DiagnosticsRunner`, `Deploy\DeployHookRunner` | Run the tagged checks and hooks |
| Responses | `Response\ResponseFactory`, `Response\PrometheusFormatter` | JSON envelopes, health responses, error responses and headers; Prometheus text format |
| Configuration | `Configuration\Options`, `Configuration\RoutePrefix` | Runtime settings from environment variables and an optional provider |
| Masking | `Diagnostics\SensitiveValueMasker` | Redacts sensitive values |

All classes are under the `YorvoLabs\Canary\` namespace. The core has no controllers, routes or framework-specific code.

## What your bridge provides

| Piece | Required | Notes |
|---|---|---|
| `AuditLoggerInterface` implementation | Yes | The guard writes one audit record per request through it; the core ships no implementation |
| Service wiring | Yes | Options, guard, authenticator, allowlist, rate limiter, runners |
| Controllers and routes | Yes | Under the route prefix and one of the five endpoint groups |
| `HealthCheckInterface` implementations | Recommended | At least a database check; see [Health checks](health-checks.md) |
| `ConfigProviderInterface` implementation | No | Only if settings come from somewhere other than environment variables |
| Other `RateLimiterInterface` implementation | No | For example Redis; see [Custom rate limiter](#custom-rate-limiter) |

## How the guard treats paths

The guard only handles paths that start with the route prefix (default `/canary`). Under it, the path must start with one of five endpoint groups, which decide the required token scope and the rate-limit group:

| Path | Scope | Rate-limit group | Limit setting |
|---|---|---|---|
| `{prefix}/health/...` | `monitoring` | `health` | `CANARY_RATE_LIMIT_HEALTH` |
| `{prefix}/cache/...` | `cache` | `mutation` | `CANARY_RATE_LIMIT_MUTATION` |
| `{prefix}/diag/...` | `diagnostics` | `mutation` | `CANARY_RATE_LIMIT_MUTATION` |
| `{prefix}/deploy/...` | `deploy` | `mutation` | `CANARY_RATE_LIMIT_MUTATION` |
| `{prefix}/mail/...` | `mail` | `mutation` | `CANARY_RATE_LIMIT_MUTATION` |

Any other path under the prefix gets `404` before it reaches a controller. A route outside the prefix is not guarded at all. So put every Canary route under the prefix and one of these groups. The full order of checks is in [Authentication](../authentication.md#authentication-flow).

When a request passes, the guard sets two request attributes for your controllers:

- `_canary_request_id`: the request ID, to pass to `ResponseFactory` so that the response carries the same `X-Canary-RequestId`
- `_canary_scope`: the `TokenScope` of the token, e.g. to allow an action only for `TokenScope::ADMIN` (not set for [public liveness](../configuration.md#probes))

## Step by step: Symfony application

The examples use the `App\Canary` namespace and rely on the default `config/services.yaml` (autowiring and autoconfiguration on, `src/` registered under `App\`).

### 1. Require the core

```bash
composer require yorvolabs/canary
```

### 2. Implement `AuditLoggerInterface`

```php
<?php

declare(strict_types=1);

namespace App\Canary;

use Psr\Log\LoggerInterface;
use YorvoLabs\Canary\Audit\AuditRecord;
use YorvoLabs\Canary\Contract\AuditLoggerInterface;

final class PsrAuditLogger implements AuditLoggerInterface
{
    public function __construct(private readonly LoggerInterface $logger) {}

    public function log(AuditRecord $record): void
    {
        $this->logger->info(
            sprintf('[canary] %s %s -> HTTP %d', $record->method, $record->endpoint, $record->statusCode),
            $record->toArray(),
        );
    }
}
```

`AuditRecord::toArray()` returns `timestamp`, `ip`, `scope`, `endpoint`, `method`, `status_code`, `duration_ms`, `failure_reason` and `token_fingerprint`.

### 3. Add a factory for the authenticator and the allowlist

`TokenAuthenticator` takes the list of tokens and `IpAllowlistChecker` the list of CIDR ranges, both from `Options`. A small factory builds them (the Shopware bridge has the same class, `AuthServiceFactory`):

```php
<?php

declare(strict_types=1);

namespace App\Canary;

use YorvoLabs\Canary\Auth\IpAllowlistChecker;
use YorvoLabs\Canary\Auth\TokenAuthenticator;
use YorvoLabs\Canary\Configuration\Options;

final class CanaryFactory
{
    public static function tokenAuthenticator(Options $options): TokenAuthenticator
    {
        return new TokenAuthenticator($options->getAllTokens());
    }

    public static function ipAllowlistChecker(Options $options): IpAllowlistChecker
    {
        return new IpAllowlistChecker($options->getAllowedCidrs());
    }
}
```

### 4. Wire the services

Add to `config/services.yaml`:

```yaml
services:
    # Keep your existing _defaults and App\ entries. Add this block to tag your
    # checks and hooks automatically (it applies to the services in this file).
    _instanceof:
        YorvoLabs\Canary\Contract\HealthCheckInterface:
            tags: ['canary.health_check']
        YorvoLabs\Canary\Contract\DiagnosticsInterface:
            tags: ['canary.diagnostic']
        YorvoLabs\Canary\Contract\DeployHookInterface:
            tags: ['canary.deploy_hook']

    # Settings from environment variables. With a config provider, use
    # factory: ['YorvoLabs\Canary\Configuration\Options', 'fromProvider']
    # and arguments: ['@App\Canary\AppConfigProvider'] instead.
    YorvoLabs\Canary\Configuration\Options:
        factory: ['YorvoLabs\Canary\Configuration\Options', 'fromEnv']

    YorvoLabs\Canary\Auth\TokenAuthenticator:
        factory: ['App\Canary\CanaryFactory', 'tokenAuthenticator']

    YorvoLabs\Canary\Auth\IpAllowlistChecker:
        factory: ['App\Canary\CanaryFactory', 'ipAllowlistChecker']

    YorvoLabs\Canary\RateLimit\FileBasedRateLimiter:
        arguments: ['%kernel.project_dir%/var/canary/rate-limit']

    YorvoLabs\Canary\Contract\RateLimiterInterface: '@YorvoLabs\Canary\RateLimit\FileBasedRateLimiter'
    YorvoLabs\Canary\Contract\AuditLoggerInterface: '@App\Canary\PsrAuditLogger'

    YorvoLabs\Canary\Response\ResponseFactory: ~

    # Autowired; autoconfiguration registers it as an event subscriber.
    YorvoLabs\Canary\Auth\RequestGuardSubscriber: ~

    YorvoLabs\Canary\Health\HealthCheckRunner:
        arguments: [!tagged_iterator canary.health_check, '@YorvoLabs\Canary\Configuration\Options']

    YorvoLabs\Canary\Diagnostics\DiagnosticsRunner:
        arguments: [!tagged_iterator canary.diagnostic]

    YorvoLabs\Canary\Deploy\DeployHookRunner:
        arguments: [!tagged_iterator canary.deploy_hook]
```

If autoconfiguration is off, tag `RequestGuardSubscriber` with `kernel.event_subscriber` yourself. Its constructor takes, in this order: `Options`, `TokenAuthenticator`, `IpAllowlistChecker`, `RateLimiterInterface`, `ResponseFactory`, `AuditLoggerInterface`.

`FileBasedRateLimiter` creates its directory if needed; the PHP process must be able to write to it. Its optional second argument is the maximum number of bucket files per rate-limit group (default `FileBasedRateLimiter::DEFAULT_MAX_BUCKETS`, 10,000). See [Configuration](../configuration.md#rate-limiting) for how the limits work.

### 5. Write controllers

Controllers call a runner and return a response from `ResponseFactory`. Never build a `JsonResponse` yourself: the factory adds the envelope and the Canary headers.

```php
<?php

declare(strict_types=1);

namespace App\Canary\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use YorvoLabs\Canary\Health\HealthCheckRunner;
use YorvoLabs\Canary\Response\HealthResponse;
use YorvoLabs\Canary\Response\ResponseFactory;
use YorvoLabs\Canary\Util\Stopwatch;

#[AsController]
final class HealthController
{
    public function __construct(
        private readonly HealthCheckRunner $runner,
        private readonly ResponseFactory $responseFactory,
    ) {}

    #[Route('/health/live', name: 'canary.health.live', methods: ['GET'])]
    public function live(Request $request): JsonResponse
    {
        return $this->responseFactory->ok(
            ['status' => 'alive'],
            $request->attributes->getString('_canary_request_id') ?: null,
        );
    }

    #[Route('/health/ready', name: 'canary.health.ready', methods: ['GET'])]
    public function ready(Request $request): JsonResponse
    {
        $requestId = $request->attributes->getString('_canary_request_id')
            ?: $this->responseFactory->generateRequestId();

        $start  = Stopwatch::start();
        $result = $this->runner->run();

        // 200 for pass and warn, 503 for fail; Content-Type application/health+json.
        return $this->responseFactory->health(
            HealthResponse::fromRunResult($result, $requestId, Stopwatch::elapsedMs($start)),
        );
    }
}
```

`ResponseFactory` also has `noContent()`, `badRequest()`, `serviceUnavailable()` and `prometheus()` for other endpoints.

### 6. Add the routes under the prefix

The routes need the same prefix the guard uses. Read it with `RoutePrefix::fromEnv()`, which falls back to `canary`, as the Shopware bridge does. Create `config/routes/canary.php`:

```php
<?php

use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use YorvoLabs\Canary\Configuration\RoutePrefix;

return static function (RoutingConfigurator $routes): void {
    $routes->import('../../src/Canary/Controller/', 'attribute')
        ->prefix(RoutePrefix::fromEnv()->withLeadingSlash());
};
```

The prefix is read when the route cache is built, so run `bin/console cache:clear` after changing `CANARY_ROUTE_PREFIX`. Keep `CANARY_ROUTE_PREFIX` in the environment, not in a config provider: the routes read only the environment, and the guard must use the same prefix.

### 7. Set tokens and test

Set at least `CANARY_TOKEN_MONITORING` (64 characters or more, see [Configuration](../configuration.md#tokens)) and call:

```bash
curl -H "Authorization: Bearer $CANARY_TOKEN_MONITORING" https://your-app.example/canary/health/ready
```

## Optional: a config provider

`Options::fromEnv()` reads the `CANARY_*` environment variables and `APP_ENV`. To take settings from elsewhere (a database, an admin screen), implement `ConfigProviderInterface` and build `Options` with `Options::fromProvider($provider)`. Provider values override environment variables.

```php
<?php

declare(strict_types=1);

namespace App\Canary;

use YorvoLabs\Canary\Contract\ConfigProviderInterface;

final class AppConfigProvider implements ConfigProviderInterface
{
    /** @param array<string, string|int|bool|null> $settings e.g. loaded from your settings table */
    public function __construct(private readonly array $settings) {}

    public function getConfig(): array
    {
        // Same keys as the environment variables, e.g. 'CANARY_TOKEN_DEPLOY'.
        // Only string, int or bool values: leave out keys that are not set
        // (an empty string also falls back to the environment variable).
        return array_filter($this->settings, static fn(mixed $v): bool => $v !== null);
    }
}
```

Shopware's `ShopwareConfigProvider` maps the plugin settings to the environment variable names in the same way.

`Options` rejects invalid settings with a `YorvoLabs\Canary\Exception\RuntimeException` (for example a token shorter than 64 characters or a rate limit below 1), and `IpAllowlistChecker` rejects a malformed CIDR range with `InvalidCidrException`. These are thrown when the services are created, so a configuration error shows on the first Canary request.

## Custom rate limiter

`FileBasedRateLimiter` keeps its state on the local disk, so each server counts on its own. To share limits between servers, implement `RateLimiterInterface`, for example with Redis:

```php
<?php

declare(strict_types=1);

namespace App\Canary;

use Predis\ClientInterface;
use Predis\PredisException;
use YorvoLabs\Canary\Contract\RateLimiterInterface;
use YorvoLabs\Canary\Exception\RateLimiterUnavailableException;
use YorvoLabs\Canary\RateLimit\RateLimitResult;

final class RedisRateLimiter implements RateLimiterInterface
{
    private const WINDOW_SECONDS = 60;

    public function __construct(private readonly ClientInterface $redis) {}

    public function check(string $key, int $limit): RateLimitResult
    {
        $redisKey = 'canary_rl:' . hash('sha256', $key);
        $now      = time();

        try {
            $this->redis->zremrangebyscore($redisKey, 0, $now - self::WINDOW_SECONDS);
            $count = (int) $this->redis->zcard($redisKey);

            if ($count >= $limit) {
                return RateLimitResult::deny(self::WINDOW_SECONDS);
            }

            $this->redis->zadd($redisKey, [$now . '_' . random_int(0, PHP_INT_MAX) => $now]);
            $this->redis->expire($redisKey, self::WINDOW_SECONDS * 2);
        } catch (PredisException $e) {
            throw new RateLimiterUnavailableException('Redis unavailable', 0, $e);
        }

        return RateLimitResult::allow($limit - $count - 1);
    }
}
```

The contract:

- `$key` is `{group}:{ip}`, e.g. `health:192.0.2.1` or `mutation:2001:db8:1:2::/64`, with the group `health` or `mutation`; IPv6 addresses are keyed per /64. A second form, `token:{group}:{token fingerprint}`, is used as described below.
- `$limit` is the number of requests allowed per minute.
- Return `RateLimitResult::allow($remaining)` or `RateLimitResult::deny($retryAfterSeconds)`; the guard sends the latter as `429` with `Retry-After`.
- If your limiter counts some callers in a bucket shared with others (as `FileBasedRateLimiter` does for a group at its cap), pass `shared: true` to `allow()`/`deny()` for those results. When such a request is denied and carries a token, the guard first counts the token check under the key `authtry:{group}` (limit: the group's rate limit times the number of tokens that open it), and, if that is allowed and the token is valid, checks again with the key `token:{group}:{token fingerprint}`, so the caller gets a bucket of its own. A limiter without shared buckets leaves `shared` at `false`.
- If the limiter cannot read or write its state, throw `RateLimiterUnavailableException`; do not allow or deny. The guard then still serves `/health/*` and answers `503` for the other groups.

Point the alias at your class:

```yaml
YorvoLabs\Canary\Contract\RateLimiterInterface: '@App\Canary\RedisRateLimiter'
```

## Route prefix integration

Two places must agree on the prefix: the guard reads it from `Options::getRoutePrefix()` (with leading slash, e.g. `/canary`), the routes from `RoutePrefix::fromEnv()` when the route cache is built (step 6). Both fall back to `canary`.

If your framework handles some paths before Symfony routing, make sure it lets the prefix through. The Shopware bridge needs this: its compiler pass `RegisterApiPrefixPass` adds the prefix to Shopware's registered API prefixes, so the storefront does not try to resolve Canary paths as sales-channel URLs.

## Checklist for a new bridge

- [ ] `AuditLoggerInterface` implemented and aliased
- [ ] `Options` built with `fromEnv()` or `fromProvider()`
- [ ] `TokenAuthenticator` and `IpAllowlistChecker` built from `Options`
- [ ] `RateLimiterInterface` aliased to a concrete limiter, its storage writable
- [ ] `RequestGuardSubscriber` registered as an event subscriber
- [ ] Runners wired with `canary.health_check`, `canary.diagnostic` and `canary.deploy_hook`
- [ ] At least a database health check registered
- [ ] Every route under the prefix and one of `/health/`, `/cache/`, `/diag/`, `/deploy/`
- [ ] Controllers respond through `ResponseFactory` with `_canary_request_id`
- [ ] Tests: `/health/live` end to end, with a correct token (`200`), a wrong token (`401`) and no token (`401`)
