# CI/CD Integration

Canary gives a deploy pipeline a gate before the deploy and a verification after it:

1. **Before deploying:** `GET /canary/deploy/pre`. Stop if `data.pass` is not `true`.
2. **Deploy** your application.
3. **After deploying:** `POST /canary/deploy/post`. It resets OPcache, clears the Shopware cache pools, runs the readiness checks and your [POST hooks](../extending/deploy-hooks.md). Fail the pipeline if `data.pass` is not `true`.

Both endpoints need the `deploy` token. Full request and response details: [API Reference](../api-reference.md#deploy-endpoints).

## What the two calls do

**`GET /deploy/pre`** changes nothing. It fails when:

- an active sales channel is in maintenance mode (`maintenance_not_active`),
- more messages are waiting in the queue than `CANARY_DEPLOY_QUEUE_THRESHOLD` (default `100`) (`queue_depth`),
- more messages have failed than `CANARY_DEPLOY_FAILED_THRESHOLD` (default `0`) (`failed_messages`),
- the queue cannot be read (both queue checks), or
- one of your [PRE hooks](../extending/deploy-hooks.md) fails.

**`POST /deploy/post`** runs these steps in order, all of them even if one fails:

| Step | What it does |
|---|---|
| `opcache_reset` | Resets OPcache of the PHP process pool that answers the request. Skipped (and passed) if OPcache is not enabled |
| `cache_clear` | Clears Shopware's object cache pool and, if configured, the HTTP cache pool |
| `readiness_check` | Runs all health checks; fails only if one of them fails (`warn` passes) |
| your POST hooks | See [Deploy hooks](../extending/deploy-hooks.md) |

### Cache clearing after a deploy

- OPcache belongs to the web server's PHP processes, so `bin/console` cannot reset it. `POST /deploy/post` runs inside the web server and can.
- `/deploy/post` does not run Shopware's full cache clear (the one behind `bin/console cache:clear` and the admin's "Clear caches"). Run `bin/console cache:clear` in your deploy step as usual, or call `POST /canary/cache/adapters?confirm=true` with the `admin` token: it runs Shopware's full cache clear and then resets OPcache.
- Each HTTP call reaches one server. With several servers behind a load balancer, the OPcache reset (and the clear of any cache pool that is stored per server) affects only the server that answered.

Both deploy endpoints always answer `200` when the request is allowed; the result is in `data.pass`. Any other status means the request itself was refused (see [Troubleshooting](#troubleshooting)).

## Before you start

- **Secrets:** store the `deploy` token as a CI secret (the examples use `CANARY_DEPLOY_TOKEN`) and the shop's base URL (`CANARY_BASE_URL`, e.g. `https://your-shop.example`).
- **Network:** with `APP_ENV=prod`, call over HTTPS. If `CANARY_ALLOWED_CIDRS` is set, it must include the CI runner's egress IP.
- **Rate limit:** `/deploy/*` shares the `CANARY_RATE_LIMIT_MUTATION` limit (default 10 requests per minute per IP) with `/cache/*`, `/diag/*` and `/mail/*`. A pipeline makes two to four calls, but retries in a loop can use up the limit.
- **Tools:** the examples use `curl` and `jq`; the job image needs both.

## GitHub Actions

```yaml
# .github/workflows/deploy.yml
name: Deploy

on:
  push:
    branches: [main]

jobs:
  deploy:
    runs-on: ubuntu-latest
    environment: production
    env:
      CANARY_URL: ${{ secrets.CANARY_BASE_URL }}/canary
      CANARY_DEPLOY_TOKEN: ${{ secrets.CANARY_DEPLOY_TOKEN }}

    steps:
      - uses: actions/checkout@v4

      - name: Pre-deploy check
        run: |
          result=$(curl -fsS -H "Authorization: Bearer $CANARY_DEPLOY_TOKEN" "$CANARY_URL/deploy/pre")
          echo "$result" | jq .
          [ "$(echo "$result" | jq -r '.data.pass')" = "true" ] || { echo "Pre-deploy check failed"; exit 1; }

      - name: Deploy
        run: |
          # your deployment steps

      - name: Post-deploy verification
        run: |
          result=$(curl -fsS -X POST -H "Authorization: Bearer $CANARY_DEPLOY_TOKEN" "$CANARY_URL/deploy/post")
          echo "$result" | jq .
          [ "$(echo "$result" | jq -r '.data.pass')" = "true" ] || { echo "Post-deploy verification failed"; exit 1; }
```

`curl -f` makes the step fail on a refused request (`401`, `403`, `429`, `503`); the `jq` line makes it fail when `data.pass` is `false`.

## GitLab CI

Set `CANARY_BASE_URL` and `CANARY_DEPLOY_TOKEN` as masked CI/CD variables.

```yaml
# .gitlab-ci.yml
stages: [pre-deploy, deploy, post-deploy]

variables:
  CANARY_URL: "${CANARY_BASE_URL}/canary"

pre_deploy_check:
  stage: pre-deploy
  environment: production
  script:
    - result=$(curl -fsS -H "Authorization: Bearer $CANARY_DEPLOY_TOKEN" "$CANARY_URL/deploy/pre")
    - echo "$result" | jq .
    - '[ "$(echo "$result" | jq -r .data.pass)" = "true" ] || { echo "Pre-deploy check failed"; exit 1; }'

deploy:
  stage: deploy
  environment: production
  script:
    - echo "your deployment steps"

post_deploy_check:
  stage: post-deploy
  environment: production
  script:
    - result=$(curl -fsS -X POST -H "Authorization: Bearer $CANARY_DEPLOY_TOKEN" "$CANARY_URL/deploy/post")
    - echo "$result" | jq .
    - '[ "$(echo "$result" | jq -r .data.pass)" = "true" ] || { echo "Post-deploy verification failed"; exit 1; }'
```

## Bitbucket Pipelines

Set `CANARY_BASE_URL` and `CANARY_DEPLOY_TOKEN` as secured repository variables.

```yaml
# bitbucket-pipelines.yml
pipelines:
  branches:
    main:
      - step:
          name: Pre-deploy check
          script:
            - result=$(curl -fsS -H "Authorization: Bearer $CANARY_DEPLOY_TOKEN" "$CANARY_BASE_URL/canary/deploy/pre")
            - echo "$result" | jq .
            - '[ "$(echo "$result" | jq -r .data.pass)" = "true" ] || { echo "Pre-deploy check failed"; exit 1; }'

      - step:
          name: Deploy
          deployment: production
          script:
            - echo "your deployment steps"

      - step:
          name: Post-deploy verification
          script:
            - result=$(curl -fsS -X POST -H "Authorization: Bearer $CANARY_DEPLOY_TOKEN" "$CANARY_BASE_URL/canary/deploy/post")
            - echo "$result" | jq .
            - '[ "$(echo "$result" | jq -r .data.pass)" = "true" ] || { echo "Post-deploy verification failed"; exit 1; }'
```

## Deploying with maintenance mode

For deploys that need the shop closed, switch Shopware's maintenance mode on and off around the deploy with `PUT` and `DELETE /canary/deploy/maintenance` (same `deploy` token). `PUT` switches on every active sales channel unless you pass `sales_channel_ids`; `DELETE` switches off only the channels Canary switched on. Details: [API Reference](../api-reference.md#maintenance-mode).

```bash
#!/usr/bin/env bash
set -euo pipefail

BASE="$CANARY_BASE_URL/canary"
AUTH="Authorization: Bearer $CANARY_DEPLOY_TOKEN"
RUNNER_IP="${RUNNER_IP:?set RUNNER_IP to the CI runner's egress IP}"

# 1. Gate. Run it before maintenance is on: maintenance_not_active fails while it is.
pre=$(curl -fsS -H "$AUTH" "$BASE/deploy/pre")
[ "$(echo "$pre" | jq -r '.data.pass')" = "true" ] || { echo "Pre-deploy check failed"; exit 1; }

# 2. Switch maintenance off whenever the script exits, also after a failure.
#    Set before switching on, so that a PUT that times out is undone too;
#    a DELETE with nothing to switch off changes nothing.
trap 'curl -fsS -X DELETE -H "$AUTH" "$BASE/deploy/maintenance" >/dev/null' EXIT

# 3. Maintenance on. The runner's IP stays allowed, so smoke tests can reach the storefront.
curl -fsS -X PUT -H "$AUTH" -H "Content-Type: application/json" \
  -d "{\"reason\":\"Scheduled release\",\"ip_allowlist\":[\"$RUNNER_IP\"]}" \
  "$BASE/deploy/maintenance" >/dev/null

# 4. Deploy
# ... your deployment steps ...

# 5. Verify; a failure fails the pipeline, and the trap still switches maintenance off.
post=$(curl -fsS -X POST -H "$AUTH" "$BASE/deploy/post")
echo "$post" | jq .
[ "$(echo "$post" | jq -r '.data.pass')" = "true" ] || exit 1
```

## Kubernetes rolling deploy with health probes

Kubernetes sends traffic to a new pod only once its readiness probe passes. Plain `httpGet` probes with a token do not work, for two reasons:

- Kubernetes does not expand `$(VAR)` in `httpHeaders` (only in `command`, `args` and `env`), so a probe cannot send a token from a Secret.
- The kubelet calls the pod over plain HTTP, at the pod IP, from the node's IP. With `APP_ENV=prod`, Canary answers `403` to plain HTTP, and the node IP is usually not in `CANARY_ALLOWED_CIDRS`.

Use instead:

- **Liveness:** set `CANARY_PUBLIC_LIVENESS=true`. `GET /canary/health/live` then needs no token, works over HTTP and ignores the IP allowlist. It is not rate limited. See [Configuration](../configuration.md#probes).
- **Readiness:** run `bin/console canary:health:ready` as an `exec` probe. It runs the same checks as `GET /canary/health/ready`, in-process without HTTP, and exits with `1` when one fails (`warn` exits with `0`).

```yaml
# deployment.yaml (excerpt)
spec:
  template:
    spec:
      containers:
        - name: shopware
          env:
            - name: CANARY_PUBLIC_LIVENESS
              value: "true"
          livenessProbe:
            httpGet:
              path: /canary/health/live
              port: 8080
            initialDelaySeconds: 10
            periodSeconds: 15
            timeoutSeconds: 5
            failureThreshold: 3   # restart after about 45 s without an answer
          readinessProbe:
            exec:
              # Runs in the image's working directory (/var/www/html in the Shopware images).
              command: ["php", "bin/console", "canary:health:ready"]
            initialDelaySeconds: 5
            periodSeconds: 10
            timeoutSeconds: 10    # the default of 1 s is too short for a console command
            failureThreshold: 3
```

With this setup:

- the liveness probe restarts a pod whose web server or PHP-FPM no longer answers,
- the readiness probe keeps traffic away from a pod until all health checks pass,
- a rolling deploy removes an old pod only after a new one is ready.

**Liveness during a database outage.** `/health/live` runs no checks, but Shopware reads its active plugins from the database when it handles a request. While the database is unreachable, Shopware answers every request with `500`, Canary's included, so the liveness probe fails and Kubernetes restarts pods, which does not bring the database back. Keep `failureThreshold × periodSeconds` well above a short database interruption (the example allows 45 s), or use a `tcpSocket` probe on the web port for liveness if restarts during a database outage are not acceptable.

The kubelet calls the pod directly, not through the ingress. To keep `/canary/health/live` unreachable from the internet, block the path at the ingress or load balancer; the probe keeps working.

**Docker:** the same command works as a health check: `HEALTHCHECK CMD php bin/console canary:health:ready || exit 1`.

Make the `/deploy/pre` and `/deploy/post` calls from the pipeline, not from the pod.

## Troubleshooting

| Status | Likely cause |
|---|---|
| `401` | Missing or wrong token |
| `403` | Plain HTTP with `APP_ENV=prod`, the runner IP is not in `CANARY_ALLOWED_CIDRS`, or the token is for another scope |
| `404` | Wrong prefix (`CANARY_ROUTE_PREFIX`), or the `deploy` group is disabled in `CANARY_FEATURES` |
| `429` | Rate limit used up; wait for the `Retry-After` seconds |
| `503` | No `deploy` (or `admin`) token configured, or the rate limiter cannot write `var/canary/rate-limit/` |

Every response has an `X-Canary-RequestId` header; the audit log records each refused request with its reason, except `404`s. See [Authentication](../authentication.md#authentication-flow).
