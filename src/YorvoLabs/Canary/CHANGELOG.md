# Changelog — yorvolabs/canary

All notable changes to this package are documented here.
This project adheres to [Keep a Changelog](https://keepachangelog.com/en/1.0.0/)
and [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.8.0] — 2026-12-24

### Summary

New setting for health checks whose failure is only a warning, and support for Symfony 8.

### Added

- `CANARY_NON_CRITICAL_CHECKS` and `Options::getNonCriticalChecks()`: health checks whose failure is only a warning. `HealthCheckRunner` applies it when it gets `Options` as its new, optional second argument.
- `Diagnostics\NonCriticalChecksCheck` reports unknown names in that setting.

### Changed

- Allows Symfony 8 as well as 7.4. Shopware 6.8 needs it.

## [1.7.0] — 2026-12-24

### Summary

New token scope and setting for the Shopware bridge's test mail endpoint.

### Added

- Token scope `MAIL` (`CANARY_TOKEN_MAIL`) and feature group `mail` for paths under `{prefix}/mail/`.
- `Options::getMailTestRecipient()` for `CANARY_MAIL_TEST_RECIPIENT`.
- `ResponseFactory::result()`: the JSON envelope with a status other than `200`.

### Changed

- `SensitiveValueMasker` also redacts values whose key contains `recipient`.

## [1.6.0] — 2026-12-24

### Summary

New settings for the Shopware bridge's `mail_delivery` and `scheduled_tasks` health checks.

### Added

- `CANARY_MAIL_FAILURE_THRESHOLD` (default `2`) and `Options::getMailFailureThreshold()`: failed mails in a row from which the Shopware bridge's `mail_delivery` health check warns. Values that are not a whole number of at least 1 are a configuration error.
- `CANARY_SCHEDULED_TASK_OVERDUE_MINUTES` (default `120`) and `Options::getScheduledTaskOverdueMinutes()`: how late a scheduled task may be before the Shopware bridge's `scheduled_tasks` health check warns. Validated the same way.

## [1.5.4] — 2026-12-10

### Summary

Token checks are rate limited in every state, and a new configuration check flags tokens that look hand-made rather than generated.

### Added

- **`token_strength` configuration check** (`Diagnostics\TokenStrengthCheck`): fails when a configured token looks hand-made rather than random (fewer than 8 distinct characters, or a repeated 8-character sequence), naming the scopes but never the tokens. Tokens are still accepted. `ScopedToken::looksWeak()` exposes the test; generated tokens (`bin2hex(random_bytes(32))`) are not flagged.
- `TokenAuthenticator::presentsToken()`: whether a request carries a Bearer token at all.

### Changed

- **Token checks are rate limited in every state.** While an endpoint group's shared rate-limit bucket is used up, the token checks made for callers in it are counted per group (key `authtry:<group>`, limit: the group's rate limit × the number of tokens that open it); once that limit is reached, requests get `429` without a token check. Requests without a token are not counted. See "Rate limiting" in `docs/configuration.md`.

## [1.5.3] — 2026-12-10

### Summary

Callers with a valid token keep access when an endpoint group's shared rate-limit bucket is used up, and public liveness is no longer rate limited.

### Changed

- **Rate limiting of authenticated callers in a full group.** When an endpoint group is at its bucket cap and the shared bucket for new IPs is used up, a request with a valid token for the endpoint is now counted in a bucket of its own, keyed by the token (`token:<group>:<fingerprint>`, at most one per configured token and group), instead of being refused. `RateLimitResult` has a new `shared` flag (default `false`, also accepted by `allow()` and `deny()`) that tells the guard a result came from a shared bucket; custom `RateLimiterInterface` implementations without shared buckets need no change. See "Rate limiting" in `docs/configuration.md`.
- **Public liveness is not rate limited.** With `CANARY_PUBLIC_LIVENESS=true`, `GET`/`HEAD /health/live` no longer goes through the rate limiter and keeps no rate-limit state; it does no work and always gives the same answer. `RequestGuardSubscriber::PUBLIC_BUCKET_GROUP` is deprecated and unused.

## [1.5.2] — 2026-12-10

### Summary

Prometheus scrapes the metrics endpoint with its default settings, the log level filter works on JSON logs, and a failed audit log write no longer turns responses into 500 errors.

### Fixed

- **A failed audit write no longer changes the response.** When the audit logger threw (for example because the audit log file was not writable), `RequestGuardSubscriber` let the exception through, so every request was answered with `500`, including requests whose action had already run, such as a cache clear. The guard now answers as usual and writes `[canary] Audit record could not be written (…)` to PHP's error log.

## [1.5.1] — 2026-12-10

### Summary

The rate limiter keeps separate bucket limits per endpoint group and keeps a caller's bucket for two minutes, and invalid rate limits are now reported as configuration errors.

### Changed

- **Rate limiter.** `FileBasedRateLimiter` now applies its bucket cap (`DEFAULT_MAX_BUCKETS`, 10,000) to each endpoint group separately, each with its own shared bucket for new clients beyond the cap, so traffic in one group no longer affects the others. A bucket is kept for two minutes after its last request (was one), so a client calling once a minute keeps its own bucket. Bucket files are named `<group>.<hash>.json`; files from earlier versions are not counted and are deleted once idle. See "Rate limiting" in `docs/configuration.md`.
- With `CANARY_PUBLIC_LIVENESS=true`, `/health/live` requests are rate limited in buckets of their own (key group `public`), with the `/health/*` limit, separate from authenticated callers.
- The rate limiter gives up waiting for a file lock after 2 seconds and treats the storage as unavailable (`/health/*` served, `503` for the other groups).

### Fixed

- `CANARY_RATE_LIMIT_HEALTH` and `CANARY_RATE_LIMIT_MUTATION` accepted `0`, negative numbers and non-numbers such as `abc`, which denied every request. They must now be whole numbers of at least 1; any other value is a configuration error, like a token that is too short. An empty value means the default.
- Concurrent first requests from one client could count against the bucket cap more than once.
- Expired buckets were not removed, and the cap was not applied, when the storage path contained `[`, `*` or `?`.

### Documentation

- Configuration and authentication docs describe the per-group caps, the two-minute retention, and public liveness's separate buckets.
- Documentation reviewed against the code and reworked: getting started with troubleshooting, a table of all settings, the request checks and every audit failure reason, a complete API reference (response format, headers, every endpoint and status code), working examples for writing a new bridge and custom checks and hooks, a production checklist, and CI/CD cache-clearing guidance. Many inaccurate details were corrected, e.g. the request ID format, the `/health/ready` and `/health/metrics` response shapes, and the Prometheus metric names (`canary_` prefix).

## [1.5.0] — 2026-12-10

### Fixed

- **IPv6 addresses were not masked in log text.** `SensitiveValueMasker::maskText()` replaced email addresses and IPv4 addresses only. It now also replaces IPv6 addresses (full, compressed, with a zone ID, and IPv4-mapped) with `[IP]`. Candidates are checked with `filter_var()`, so PHP's `Foo::bar`, times and MAC addresses stay as they are.

## [1.4.1] — 2026-12-10

No code changes. Released together with `yorvolabs/canary-bridge-shopware` 1.4.1, which fixes the failed message count of `GET /diag/queue` with Redis and AMQP (see its changelog).

### Documentation

- The README says Symfony 7.4, not 7.4+: the package requires `^7.4`, which excludes Symfony 8.

## [1.4.0] — 2026-12-04

### Added

- **Several tokens per scope, for rotation without downtime.** Each `CANARY_TOKEN_*` setting accepts a comma-separated list; every token in it is accepted. `ScopedToken::listFromEnv()` parses such a value; `Options::getTokens($scope)` and `Options::getAllTokens()` return them. `getToken()` returns the first token of a scope.
- Audit records carry `token_fingerprint`, the first 12 hex characters of the SHA-256 hash of the token that authenticated the request (`ScopedToken::fingerprint()`, `AuthResult::$tokenFingerprint`, `AuditRecord::$tokenFingerprint`; `null` for rejections), so you can see when an old token is no longer used.
- `CANARY_PUBLIC_LIVENESS` (env only, default `false`). When `true`, `GET`/`HEAD {prefix}/health/live` skips the HTTPS requirement, the IP allowlist and token authentication, so that Kubernetes `httpGet` probes and load balancer health checks can call it. It is still rate limited; successful calls are not audited. `Options::isLivenessPublic()` returns the setting. Every other endpoint is unchanged. See "Probes" in `docs/configuration.md`.

### Changed

- `TokenAuthenticator` takes a list of tokens (`Options::getAllTokens()`); the keys of the array are ignored, so the old map keyed by scope still works.

### Deprecated

- `Options::getTokenMap()`: it returns only the first token of each scope. Use `getAllTokens()` or `getTokens()`.

## [1.3.1] — 2026-12-03

No changes to this package. Released together with `yorvolabs/canary-bridge-shopware` 1.3.1, which fixes maintenance mode (see its changelog).

## [1.3.0] — 2026-11-18

### Changed

- **Rate limiter.** `FileBasedRateLimiter` removes buckets without a request for a full window and keeps at most 10,000 buckets (`DEFAULT_MAX_BUCKETS`, second constructor argument); beyond that, new client IPs share one bucket per endpoint group. IPv6 clients are limited per /64 (`IpBucket`). If the limiter cannot read or write its storage, it throws the new `RateLimiterUnavailableException`; the guard then serves `/health/*` and answers `503` for the other groups (audit reason `rate_limit_unavailable`). See "Rate limiting" in `docs/configuration.md`.
- `AuthFailureReason` has a new case, `RATE_LIMIT_UNAVAILABLE`. Code that matches every case of this enum needs a branch for it.
- Custom `RateLimiterInterface` implementations can throw `RateLimiterUnavailableException` when their storage is unavailable, so the guard applies the same per-group handling.
- The "token too short" and "no token configured" error messages no longer tell you to run `bin/console canary:token:generate`, a command that only the Shopware bridge provides. They now suggest `php -r 'echo bin2hex(random_bytes(32));'` and point to the token requirements in `docs/authentication.md`. The hint is `ScopedToken::GENERATE_HINT`.

### Documentation

- README and getting-started: the core package contains the request guard, runners and response factory, but no controllers or routes.
- The token-generation instructions mark `canary:token:generate` as the Shopware plugin's command.
- `TokenScope` docblock: scopes are matched exactly, not ordered by privilege.
- The disabled-group `404` hides only whether a group is disabled or does not exist, not which groups are enabled (enabled groups answer `401` without a token). The docs claimed more.
- Extending: the Redis rate limiter example uses the actual `RateLimitResult` methods.
- `SECURITY.md`: 1.3.x is the supported version.

## [1.2.0] — 2026-11-18

### Changed

- **Failed authentication attempts now count toward the rate limit.** `RequestGuardSubscriber` checks the rate limit before the token, so the order is: route group (404) → HTTPS (403) → IP allowlist (403) → rate limit (429) → token (401 missing · 503 not configured · 401 wrong · 403 insufficient scope). Requests rejected by the allowlist do not touch rate-limit state. A `429` audit record has `scope: null`.
- **Passed requests are audited with the status actually sent.** The audit record for a request that passes the guard is now written on `kernel.response` (new listener `RequestGuardSubscriber::onKernelResponse`, priority -1024) with the response's status code, instead of a fixed `200` at guard time. Its `duration_ms` now covers the controller as well. If you register the subscriber as a `kernel.event_subscriber`, nothing changes in your wiring.
- `TokenAuthenticator` compares the presented token against every configured token without returning on the first match, and decides the result after the loop.
- `ScopedToken::matches()` compares SHA-256 digests with `hash_equals()`, so the comparison no longer depends on the configured token's length.
- A path under the route prefix that matches no endpoint group now answers `404`.

### Fixed

- `401` responses now send `WWW-Authenticate: Bearer`.

### Documentation

- Authentication flow rewritten to match the code (order and status codes), including the `ADMIN` exception and exactly which requests are audited.
- Token requirements: the 64-character minimum is a length check, and the comparison's timing behaviour is by design, not measured.
- API reference: the error envelope example matches the actual body (`meta.request_id`, `meta.duration_ms`).
- API reference: a wrong token returns `401`, not `403`.
- `SECURITY.md`: 1.2.x is the supported version.
- The 1.0.0 entry below carries the date of the `v1.0.0` tag.

## [1.1.0] — 2026-10-19

No functional changes; released alongside `yorvolabs/canary-bridge-shopware` 1.1.0.

### Changed

- Documentation, issue and support links now point to the `yorvolabs/canary-platform` monorepo
- Development dependencies updated (`composer audit` clean)

## [1.0.0] — 2026-10-19

### Added

- `HealthCheckInterface` + `HealthCheckRunner` — extensible health check aggregation
- `DeployHookInterface` + `DeployHookRunner` — pre/post deploy hook execution
- `DiagnosticsInterface` + `DiagnosticsRunner` — config validation checks
- `ConfigProviderInterface` — pluggable configuration overlay (env var fallback)
- `AuditLoggerInterface` — pluggable audit log destination
- `RateLimiterInterface` with `FileBasedRateLimiter` and `InMemoryRateLimiter` implementations
- `RequestGuardSubscriber` — Symfony kernel event subscriber enforcing token auth, IP allowlist, HTTPS, and rate limiting at priority 256
- `TokenAuthenticator` with constant-time `hash_equals` comparison
- `IpAllowlistChecker` with IPv4 and IPv6 CIDR support
- `ResponseFactory` producing standard JSON envelopes with `X-Canary-RequestId`, `X-Content-Type-Options`, and `Cache-Control` headers
- `PrometheusFormatter` — Prometheus exposition format v0.0.4
- `SensitiveValueMasker` — redacts tokens, passwords, keys, DSNs in strings
- `Options` value object built from environment variables with optional provider overlay
- `TokenScope` enum with `MONITORING`, `CACHE`, `DIAGNOSTICS`, `DEPLOY`, `ADMIN` scopes
- `DeployPhase` enum with `PRE` and `POST` values
- `HealthStatus` enum with `pass`, `warn`, `fail` values
- Unit, functional, and integration test suites (PHPUnit 11, PHPStan level 8)
