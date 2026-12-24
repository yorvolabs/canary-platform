# Changelog — yorvolabs/canary-bridge-shopware

All notable changes to this package are documented here.
This project adheres to [Keep a Changelog](https://keepachangelog.com/en/1.0.0/)
and [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.8.0] — 2026-12-24

### Summary

You can now choose which health checks may take a shop out of rotation, and the plugin is prepared for Shopware 6.8.

### Added

- `CANARY_NON_CRITICAL_CHECKS` (also a plugin setting): health checks whose failure is only a warning, for example `elasticsearch,message_queue`. `/health/ready` then stays at `200`, `canary:health:ready` exits with `0` and the post-deploy check passes. Empty by default, so nothing changes. The metric of a listed check is `2` instead of `0` when it fails: adjust alerts on `0`. The new configuration check `non_critical_checks` reports unknown names.

### Changed

- Requires `yorvolabs/canary` ^1.8.0, which has the new setting.
- Prepared for Shopware 6.8, which no longer loads XML service files and removes several administration components. The plugin's services are now defined in PHP (same service IDs), and the dashboard uses the new components on Shopware 6.7 and later. Checked on 6.7 with the 6.8 feature flag; 6.8 itself is not released yet. Earlier versions cannot be installed on 6.8.
- `mailer_transport` fails when the mail agent is `smtp+oauth` and the token URL, client ID, client secret or sender address is missing. Without a sender address Shopware does not log in to the mail server at all.

## [1.7.0] — 2026-12-24

### Summary

Canary can now send a test mail on request, so you can confirm that a shop's mail works without waiting for an order.

After updating, run `bin/console plugin:update YorvoLabsCanary`: this version adds a database table.

### Added

- `POST /mail/test` sends one fixed mail to the address in `CANARY_MAIL_TEST_RECIPIENT` (also a plugin setting) and reports whether the mail server accepted it. It has its own token, `CANARY_TOKEN_MAIL`, and sends nothing until a recipient is set. The recipient never comes from the request, and at most 6 test mails per hour are sent for the whole shop.

### Changed

- `/diag/env` and `/diag/config` redact values whose name contains `recipient`.
- Requires `yorvolabs/canary` ^1.7.0, which has the new token scope and setting.
- If `CANARY_FEATURES` is set, add `mail` to it to use the new endpoint.

### Fixed

- Dashboard buttons looked like plain text on Shopware 6.7.

## [1.6.0] — 2026-12-24

### Summary

Canary now warns when a shop can no longer send mail or its scheduled tasks stop running, and the admin dashboard loads on Shopware 6.7.

### Added

- **`mail_delivery` health check.** Canary records whether the mails the shop sends are accepted by the mail server, and warns after `CANARY_MAIL_FAILURE_THRESHOLD` failures in a row (default `2`, plugin setting **Failed Mails Threshold**) until the next mail is sent. It appears in `/health/ready`, in the metrics (`canary_health_check_mail_delivery`) and in the admin dashboard. It never fails, so `/health/ready` stays `200`: alert on the metric or the check's status. No recipients, subjects or mail content are stored. See "Mail delivery" in `docs/configuration.md`.
- **`scheduled_tasks` health check.** Warns when Shopware's scheduled tasks are overdue by more than `CANARY_SCHEDULED_TASK_OVERDUE_MINUTES` (default `120`, plugin setting **Overdue Limit**) or have failed, for example because the scheduler or the queue worker is not running. It never fails. Shops that rely on the admin worker run tasks only while the administration is open, so the check warns there after quiet hours. See "Scheduled tasks" in `docs/configuration.md`.

### Changed

- **`mailer_transport` configuration check** now checks the settings Shopware really uses: the mail agent from the admin's mailer settings, and `MAILER_DSN` only when no agent is set. It newly fails when delivery is disabled, when the agent or its sendmail options are not valid, and when the SMTP host is missing; it no longer fails for a missing `MAILER_DSN` when an agent is set. `detail` has the source and transport, never hosts or credentials.
- The plugin has its first database migration (table `yorvolabs_canary_mail_state`). Run `bin/console plugin:update YorvoLabsCanary` after updating; until then `mail_delivery` warns that the table is missing. Uninstalling without keeping the plugin's data drops the table.
- Requires `yorvolabs/canary` ^1.6.0, which has the settings for the two new checks.

### Fixed

- **The admin dashboard did not load on Shopware 6.7** unless the shop built its administration itself. The plugin now ships the dashboard files for 6.7 next to those for 6.6.
- **`shop_revenue_total` added up different currencies.** Order totals are now converted to the shop's default currency with each order's own exchange rate. **The value changes for shops that sell in several currencies.** The admin dashboard shows it in the default currency instead of always EUR.
- **`shop_newsletter_subscribers` left out double opt-in sign-ups.** Confirmed ones are now counted, at the time of confirmation. The value rises for shops that use double opt-in.

## [1.5.4] — 2026-12-10

### Summary

Token checks are rate limited in every state, and a new configuration check flags tokens that look hand-made rather than generated.

### Changed

- Requires `yorvolabs/canary` ^1.5.4: token checks are rate limited in every state (see the core changelog).
- The configuration checks (`/diag/config`, admin dashboard) include the new core `token_strength` check. The placeholder tokens from `.env.example` and other hand-made tokens make it fail; replace them with generated ones.

## [1.5.3] — 2026-12-10

### Summary

Callers with a valid token keep access when an endpoint group's shared rate-limit bucket is used up, and public liveness is no longer rate limited.

### Changed

- Requires `yorvolabs/canary` ^1.5.3: in a group at its bucket cap, callers with a valid token are counted in a bucket of their own once the shared bucket is used up, and public liveness is no longer rate limited (see the core changelog). Rate limit stats (`active_buckets_by_group`) show these token buckets as group `token`; the `public` group no longer appears.

## [1.5.2] — 2026-12-10

### Summary

Prometheus scrapes the metrics endpoint with its default settings, the log level filter works on JSON logs, and a failed audit log write no longer turns responses into 500 errors.

### Changed

- Requires `yorvolabs/canary` ^1.5.2: a failed audit log write (for example an unwritable `var/log/canary_audit.log`) no longer turns Canary responses into `500`; the failure goes to PHP's error log (see the core changelog).
- Removed the plugin's `enrichPrivileges()` override. It added no privileges (an empty list for `canary:viewer`); the dashboard permissions come from the administration's privilege mapping, so roles are unaffected.

### Fixed

- **Prometheus got JSON from `/health/metrics`.** Prometheus text was served only when the `Accept` header started with `text/plain`, but Prometheus asks for OpenMetrics first, so a default scrape job got JSON and failed. The endpoint now serves text whenever `text/plain` is listed and preferred to JSON by its `q` value; clients that prefer JSON, such as Axios, still get JSON. Checked with Prometheus 3.16 and its default settings.
- **`/diag/logs?level=` dropped every JSON log line.** The filter compared the numeric Monolog `level` (e.g. `400`) with the level name. It now uses `level_name`, or the name of the numeric level when there is none.
- The admin dashboard's endpoint list showed `/cache/adapters` as needing a CACHE token; it needs the ADMIN token.
- The help text of the mutation rate limit in the plugin settings now also names the diagnostics endpoints (`/diag/*`), which share that limit.

## [1.5.1] — 2026-12-10

### Summary

The rate limiter keeps separate bucket limits per endpoint group and keeps a caller's bucket for two minutes, and invalid rate limits are now reported as configuration errors.

### Changed

- Requires `yorvolabs/canary` ^1.5.1: separate rate-limit bucket caps per endpoint group, two-minute bucket retention, a lock timeout, and validated rate limits (see the core changelog). A rate limit of `0` or a non-number in the plugin configuration or environment is now an error instead of denying every request.
- Rate limit stats (`/api/_action/canary/rate-limit-stats`): new fields `active_buckets_by_group`, `max_buckets_per_group` and `overflow_in_use` (the groups at their bucket cap). The stats skip malformed bucket files instead of failing, and work when the project path contains `[`, `*` or `?`.

### Documentation

- README: complete feature and endpoint lists, `plugin:refresh` in the install steps, and the correct location of the plugin settings (Extensions → My extensions → Configure). The admin dashboard docs were rewritten to match the dashboard, including its permissions. See the core changelog for the rest of the documentation rework.

## [1.5.0] — 2026-12-10

### Added

- **Admin permissions you can assign.** Settings → Users & permissions → Roles → Additional permissions now lists **YorvoLabs Canary** with **View dashboard** (`canary:viewer`) and **Run cache actions** (`canary:operator`). Until now `canary:viewer` could not be given to a role in the admin, so only administrators could use the dashboard.

### Changed

- **The admin's cache actions need `canary:operator`.** Resetting OPcache and clearing the Shopware caches from the Tools tab required only `canary:viewer`. They now need **Run cache actions**; without it the buttons are disabled and the server answers `403`. Administrators are not affected. The module is hidden from the Settings menu for users without View dashboard.

- **`POST /cache/adapters?confirm=true` is now a full cache flush.** It cleared only the object cache pool, the same as `POST /cache/shopware/object`. It now runs Shopware's own cache clear (the admin's "Clear caches", `bin/console cache:clear`: every cache pool, the reverse proxy if configured, the cache directory) and then resets OPcache. The response adds `cleared` (`shopware`, `opcache`); `flushed` is unchanged. It answers `503` when Shopware's caches cannot be cleared. Still ADMIN only, with `confirm=true`.

### Fixed

- **The admin's queue counts showed 0 with Redis or AMQP, and when the queue could not be read.** The Queue tab added up the Doctrine table's queues; it now uses the Messenger counts from `GET /diag/queue` (`transports`), and its breakdown lists the transports when the table is empty. Counts that cannot be read show `—` instead of `0`, and the Overview's queue card says "Queue Unreadable" instead of "Processing Normally" when the metrics endpoint reports `shop_queue_up` = `0`.

## [1.4.1] — 2026-12-10

### Fixed

- **`GET /diag/queue` reported 0 failed messages with Redis or AMQP.** `failed.count` counted rows in the `messenger_messages` table, which Shopware creates but which stays empty with other transports. It now counts the failure transport through Symfony Messenger, like the health check, pre-deploy and metrics since 1.4.0, and uses the table only when Messenger cannot be read. `failed.oldest_failed_at` and `queues` still come from the table (Doctrine only).
- **`GET /diag/queue` reported unreadable counts as 0.** When a count cannot be read, `failed.count` and a queue's `depth` are now `null` with an `error` field.

### Documentation

- `POST /cache/adapters?confirm=true` (ADMIN token) is now in the API reference. It clears the `cache.object` pool, the same pool as `POST /cache/shopware/object`.
- The documented responses of `POST /cache/shopware` and `POST /cache/shopware/{pool}` now match what they return.
- `docs/authentication.md` describes the public liveness exception (`CANARY_PUBLIC_LIVENESS`) in the authentication flow, and says that passing the checks does not mean `200`.

## [1.4.0] — 2026-12-04

### Added

- **Several tokens per scope** (from `yorvolabs/canary`): the token fields in the admin and the `CANARY_TOKEN_*` variables accept a comma-separated list, so a token can be rotated without downtime. The audit log shows which token a request used (`token_fingerprint`); `canary:token:generate` prints the fingerprint of the new token. `GET /api/_action/canary/info` reports the number of tokens per scope (`count`). See "Token rotation" in `docs/authentication.md`.
- `bin/console canary:health:ready` runs the readiness checks (the same as `GET /health/ready`) in-process and exits with `1` when one fails; `--json` prints the result. Made for Kubernetes `exec` readiness probes and Docker `HEALTHCHECK`, which need no token, HTTPS or IP allowlist this way.
- With `yorvolabs/canary`'s new `CANARY_PUBLIC_LIVENESS=true`, `GET /health/live` answers without a token, so Kubernetes `httpGet` liveness probes and load balancer health checks can call it.

### Fixed

- **Queue counts only worked with the Doctrine transport.** The `message_queue` health check, the `queue_depth` and `failed_messages` pre-deploy checks and the `shop_queue_depth` / `shop_queue_failed` metrics counted rows in the `messenger_messages` table. With Redis or AMQP (RabbitMQ) the table is empty or missing, so they reported `0`, and with the table missing the health check failed. They now count through Symfony Messenger, like `bin/console messenger:stats`: pending = every transport except the failure transport, failed = the failure transport. The health check detail lists the count per transport (`transports`).
- **Pre-deploy passed when the queue could not be read.** A queue error counted as `0` messages, so `GET /deploy/pre` passed. `queue_depth` and `failed_messages` now fail, with the reason in `detail.error`.
- The metrics endpoint reported `0` for `shop_queue_depth` and `shop_queue_failed` when the queue could not be read. It now leaves them out; the new `shop_queue_up` metric is `0` in that case and `1` otherwise.

### Changed

- `GET /diag/queue` has a new `transports` section with the count per transport for any transport. `queues` and `failed` still read the `messenger_messages` table, so they only cover the Doctrine transport.
- Requires `yorvolabs/canary` `^1.4`.
- `Repository\MessengerQueueRepository` is replaced by `Queue\MessengerQueueStats`.

### Documentation

- **The Kubernetes probe example did not work**: Kubernetes does not expand `$(CANARY_TOKEN_MONITORING)` in `httpHeaders`, and with `APP_ENV=prod` the kubelet's plain-HTTP probes got `403 HTTPS required`. `docs/deployment/ci-cd.md` and `docs/api-reference.md` now use `CANARY_PUBLIC_LIVENESS` for liveness and `canary:health:ready` as an `exec` readiness probe.

## [1.3.1] — 2026-12-03

### Fixed

- **Maintenance mode did not put the shop into maintenance.** `PUT /deploy/maintenance` wrote `core.basicInformation.maintenanceMode` to `system_config`, a key nothing in Shopware reads; the storefront kept serving customers. It now sets Shopware's own `maintenance` flag on each sales channel (default: every active sales channel), the same flag `bin/console sales-channel:maintenance:enable` sets. `DELETE` switches off only the sales channels Canary switched on; channels that were already in maintenance are left as they are. `DELETE` also removes the old `core.basicInformation.maintenanceMode` key.
- The `maintenance_not_active` check of `GET /deploy/pre` read the same unused key, so it never saw real maintenance mode. It now fails when any active sales channel is in maintenance, or when the sales channels cannot be read.
- Enabling or disabling maintenance overwrote the **Default Maintenance Reason** admin setting with the request's reason, and the default was never used. The setting is now only read, as the reason when the request gives none.

### Added

- `PUT /deploy/maintenance` accepts `sales_channel_ids` (switch on only these channels) and `ip_allowlist` (IPs or CIDR ranges that can still use the shop; the previous allowlist is restored on `DELETE`). An invalid body now answers `400` without changing anything.
- The maintenance responses list each sales channel (`sales_channels`: `id`, `name`, `active`, `maintenance`, `managed`). `enabled` is `true` while any active sales channel is in maintenance. The `maintenance_not_active` detail lists the channels in maintenance (`sales_channel_ids`).

### Documentation

- `docs/api-reference.md` describes the new maintenance behaviour; the CI/CD maintenance-window example disables maintenance from an `EXIT` trap, so a failing step no longer leaves the shop in maintenance.

## [1.3.0] — 2026-11-18

### Changed

- Requires `yorvolabs/canary` ^1.3: the rate limiter removes idle buckets, caps their number, limits IPv6 clients per /64, and on storage errors serves `/health/*` while the other groups answer `503`. Disk space for `var/canary/rate-limit/` is worth monitoring (see the core changelog).

## [1.2.0] — 2026-11-18

### Changed

- Requires `yorvolabs/canary` ^1.2: failed authentication attempts now count toward the rate limit, passed requests are audited with the status code actually sent, a path under the prefix that matches no group now answers `404`, and `401` responses now send `WWW-Authenticate` (see the core changelog).
- The admin audit view (`/api/_action/canary/audit`) reads `canary_audit.log` and, if that file does not exist, the newest `canary_audit-*.log` (the names Monolog's `rotating_file` handler uses).

### Fixed

- Documentation and docblocks said the audit log rotates with 30-day retention. The plugin's default handler is a plain stream to `var/log/canary_audit.log` without rotation; rotation is configuration you add (example in `docs/configuration.md`).
- The 1.0.0 entry below carries the date of the `v1.0.0` tag.

## [1.1.0] — 2026-10-19

### Added

- Admin setting for the diagnostics token (`tokenDiagnostics`, maps to `CANARY_TOKEN_DIAGNOSTICS`) — previously the only token that could only be set via environment variable.

### Fixed

- `CANARY_RATE_LIMIT_HEALTH`, `CANARY_RATE_LIMIT_MUTATION`, `CANARY_DEPLOY_QUEUE_THRESHOLD` and `CANARY_DEPLOY_FAILED_THRESHOLD` were ignored: plugin install saved the `config.xml` default values to the system config, which takes precedence over environment variables. The admin fields now start empty, so the environment variable (or the built-in default) applies until a value is set in the admin.

## [1.0.0] — 2026-10-19

### Added

- Shopware 6.6+ plugin class with `configureRoutes()`, `enrichPrivileges()` (`canary:viewer`), and `uninstall()` cleanup
- **Health controllers:** `LivenessController`, `ReadinessController`, `MetricsController`
  - Built-in health checks: `DatabaseCheck`, `CacheAdapterCheck`, `FilesystemCheck`, `ElasticsearchCheck`, `MessageQueueCheck`
  - Business metrics (time-windowed): orders, revenue, customers, active carts, newsletter sign-ups
  - Prometheus exposition format via `Accept: text/plain` content negotiation
- **Cache controllers:** `OpcacheController`, `ShopwareCacheController`, `AdapterFlushController`
- **Deploy controllers:** `PreDeployController`, `PostDeployController`, `MaintenanceController`
- **Diagnostics controllers:** `EnvController`, `ConfigController`, `LogController`, `QueueController`, `PluginsController`
  - PII masking (email addresses, IPv4 addresses) in log output
  - Chunked reverse log reader — reads only the requested tail, not the entire file
- **Admin UI** — full Vue.js dashboard (Overview, Queue, Plugins, Logs, Tools tabs) with EN/DE translations
- `ShopwareConfigProvider` — reads tokens and settings from Shopware `SystemConfig` with env var fallback
- `MonologAuditLogger` — writes audit records to a dedicated `canary_audit` Monolog channel (`var/log/canary_audit.log`; no rotation by default)
- `FileBasedRateLimiter` — file-based sliding-window rate limiter using `flock()` for atomicity
- `MessengerQueueRepository` — DBAL abstraction over `messenger_messages` table
- `RegisterApiPrefixPass` — compiler pass registering the configured route prefix before kernel boot
- `RouteScopeWhitelist` — prevents `SalesChannelMappingException` for Canary routes
- CLI command `canary:token:generate` — generates cryptographically random 64-byte tokens
- Shopware `config.xml` — admin Settings form for tokens, IP ranges, deploy thresholds, rate limits
- Unit, functional, and integration test suites (PHPUnit 11, PHPStan level 8)
