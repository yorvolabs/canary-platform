# Deployment Checklist

Work through this list before you run YorvoLabs Canary (Shopware plugin) in production. Each section links to the page with the details.

## 1. Server

- [ ] PHP 8.2 or later, Shopware 6.6 or later
- [ ] `APP_ENV=prod`. Canary then refuses plain HTTP with `403`
- [ ] The PHP process can write to `var/canary/rate-limit/` (rate limiter) and `var/log/` (audit log); see [Configuration](../configuration.md#filesystem-requirements)
- [ ] If TLS ends at a load balancer or reverse proxy: Symfony's trusted proxies are configured, so that requests count as HTTPS and Canary sees the real client IP (the IP allowlist and the rate limit use it)

## 2. Tokens

Generate one token per scope you use:

```bash
bin/console canary:token:generate monitoring
bin/console canary:token:generate cache
bin/console canary:token:generate diagnostics
bin/console canary:token:generate deploy
bin/console canary:token:generate mail     # optional: test mails
bin/console canary:token:generate admin    # optional supertoken: covers every scope
```

- [ ] Tokens kept in your secret store and CI secrets, never in version control
- [ ] Each client gets only the scope it needs: monitoring gets `monitoring`, the deploy pipeline gets `deploy`

Tokens must be at least 64 characters; Canary rejects shorter ones as a configuration error. See [Authentication](../authentication.md#token-scopes) for what each scope covers.

## 3. Configuration

Set environment variables, or the plugin settings (**Extensions → My extensions → YorvoLabs Canary → Configure**), which override them. The prefix, `CANARY_FEATURES` and `CANARY_PUBLIC_LIVENESS` exist only as environment variables. All settings and defaults: [Configuration](../configuration.md).

```dotenv
# Tokens for the scopes you use
CANARY_TOKEN_MONITORING=<64 hex characters>
CANARY_TOKEN_DEPLOY=<64 hex characters>

# Recommended: only these IP ranges may call Canary
CANARY_ALLOWED_CIDRS=10.0.0.0/8,<monitoring and CI egress ranges>

# Optional: enable only the endpoint groups you use (default: all)
CANARY_FEATURES=health,deploy

# Optional: liveness without token, for Kubernetes or load balancer probes
CANARY_PUBLIC_LIVENESS=true

# Optional, defaults shown
CANARY_ROUTE_PREFIX=canary
CANARY_RATE_LIMIT_HEALTH=60
CANARY_RATE_LIMIT_MUTATION=10
CANARY_DEPLOY_QUEUE_THRESHOLD=100
CANARY_DEPLOY_FAILED_THRESHOLD=0
CANARY_MAIL_FAILURE_THRESHOLD=2
CANARY_SCHEDULED_TASK_OVERDUE_MINUTES=120

# Optional: health checks whose failure is only a warning (default: none)
CANARY_NON_CRITICAL_CHECKS=elasticsearch
```

- [ ] `CANARY_ALLOWED_CIDRS` set, or left empty on purpose
- [ ] The CI runner's egress IP is in `CANARY_ALLOWED_CIDRS`, if you set it
- [ ] `bin/console cache:clear` run after changing environment variables

## 4. Smoke tests

Run these after the first deployment:

```bash
BASE=https://your-shop.example/canary
MONITORING_TOKEN=<monitoring token>
DEPLOY_TOKEN=<deploy token>

# Liveness and readiness: expect 200
curl -fsS -H "Authorization: Bearer $MONITORING_TOKEN" "$BASE/health/live"
curl -fsS -H "Authorization: Bearer $MONITORING_TOKEN" "$BASE/health/ready"

# Metrics as JSON, then in Prometheus format
curl -fsS -H "Authorization: Bearer $MONITORING_TOKEN" "$BASE/health/metrics?hours=1"
curl -fsS -H "Authorization: Bearer $MONITORING_TOKEN" -H "Accept: text/plain" "$BASE/health/metrics"

# Pre-deploy check: expect "pass": true
curl -fsS -H "Authorization: Bearer $DEPLOY_TOKEN" "$BASE/deploy/pre"

# A wrong token: expect 401
curl -s -o /dev/null -w "%{http_code}\n" -H "Authorization: Bearer wrong-token" "$BASE/health/ready"
```

- [ ] All calls succeed
- [ ] The wrong token gets `401` (a `403` means the IP or HTTPS check refused the request first)

## 5. Monitoring and probes

- [ ] Liveness probe: `GET /canary/health/live`, with `CANARY_PUBLIC_LIVENESS=true` if the prober cannot send a token
- [ ] Readiness probe: `bin/console canary:health:ready` as an `exec` probe or Docker `HEALTHCHECK`
- [ ] Prometheus scrape job with the monitoring token; Prometheus's default `Accept` header gets the Prometheus text format (see the [example job](../api-reference.md#get-canaryhealthmetrics))
- [ ] Alerts on `canary_health_check_<name>` (`0` = fail, `2` = warn), `canary_shop_queue_depth`, `canary_shop_queue_failed` and `canary_shop_queue_up == 0` (queue counts could not be read)
- [ ] Alert on `canary_health_check_mail_delivery == 2` (the shop cannot send mail; `/health/ready` stays `200`), not sent by mail through the shop's own mail server
- [ ] Optional: an hourly [test mail](../configuration.md#test-mail), so that a mail problem shows up while the shop sends no mail itself
- [ ] Alert on `canary_health_check_scheduled_tasks == 2` (scheduled tasks are overdue or failed; `/health/ready` stays `200`)

Probe setup with examples: [CI/CD Integration](ci-cd.md#kubernetes-rolling-deploy-with-health-probes).

## 6. CI/CD

- [ ] The pipeline calls `GET /deploy/pre` before deploying and stops if `data.pass` is not `true`
- [ ] The pipeline calls `POST /deploy/post` after deploying and fails if `data.pass` is not `true`
- [ ] The deploy token is a CI secret

Pipeline examples: [CI/CD Integration](ci-cd.md).

## 7. Admin UI

- [ ] Roles that need the dashboard (**Settings → YorvoLabs Canary**) have the **View dashboard** permission (`canary:viewer`); roles that may reset OPcache or clear caches also have **Run cache actions** (`canary:operator`). See [Admin UI](../admin-ui.md#permissions)
- [ ] **Overview** tab, Configuration Checks card: **API Token Scopes** shows every scope you configured

## 8. Ongoing

- [ ] Token rotation planned: add the new token next to the old one, switch clients, then remove the old one. See [Token rotation](../authentication.md#token-rotation)
- [ ] Audit log rotation configured: by default `var/log/canary_audit.log` is one file with no rotation. See [Configuration](../configuration.md#filesystem-requirements)
- [ ] The audit log is not reachable through the web server
- [ ] Free disk space for `var/canary/rate-limit/` monitored: if the directory cannot be written, `/health/*` keeps working, but the cache, diagnostics, deploy and mail endpoints answer `503`. Canary deletes idle rate-limit files itself
