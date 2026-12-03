# CI/CD Integration

This page shows how to integrate Canary's deploy endpoints into common CI/CD pipelines. The key pattern is always the same:

1. **Before deploy:** `GET /deploy/pre` — abort if `"pass": false`
2. **Deploy your application** (rsync, Docker image push, etc.)
3. **After deploy:** `POST /deploy/post` — runs OPcache reset, cache clear, readiness check, and any custom POST hooks

---

## Environment variables to set as CI secrets

| Secret | Value |
|---|---|
| `CANARY_DEPLOY_TOKEN` | Your `DEPLOY` scope token |
| `CANARY_BASE_URL` | `https://your-shop.com` |

---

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

    steps:
      - name: Check out code
        uses: actions/checkout@v4

      - name: Pre-deploy check
        run: |
          result=$(curl -sf \
            -H "Authorization: Bearer ${{ secrets.CANARY_DEPLOY_TOKEN }}" \
            "${{ secrets.CANARY_BASE_URL }}/canary/deploy/pre")
          echo "$result" | jq .
          if [ "$(echo "$result" | jq -r '.data.pass')" != "true" ]; then
            echo "Pre-deploy check failed — aborting"
            exit 1
          fi

      - name: Deploy application
        run: |
          # your deployment steps here
          # rsync, docker push, etc.

      - name: Post-deploy verification
        run: |
          result=$(curl -sf \
            -X POST \
            -H "Authorization: Bearer ${{ secrets.CANARY_DEPLOY_TOKEN }}" \
            "${{ secrets.CANARY_BASE_URL }}/canary/deploy/post")
          echo "$result" | jq .
          if [ "$(echo "$result" | jq -r '.data.pass')" != "true" ]; then
            echo "Post-deploy verification failed"
            exit 1
          fi
```

---

## GitLab CI

```yaml
# .gitlab-ci.yml
stages:
  - pre-deploy
  - deploy
  - post-deploy

variables:
  CANARY_URL: "${CANARY_BASE_URL}/canary"

pre_deploy_check:
  stage: pre-deploy
  script:
    - |
      result=$(curl -sf \
        -H "Authorization: Bearer $CANARY_DEPLOY_TOKEN" \
        "${CANARY_URL}/deploy/pre")
      echo "$result" | python3 -m json.tool
      pass=$(echo "$result" | python3 -c "import sys,json; print(json.load(sys.stdin)['data']['pass'])")
      if [ "$pass" != "True" ]; then
        echo "Pre-deploy check failed"
        exit 1
      fi
  environment:
    name: production

deploy:
  stage: deploy
  script:
    - echo "Deploy your application here"
  environment:
    name: production
  needs: [pre_deploy_check]

post_deploy_check:
  stage: post-deploy
  script:
    - |
      result=$(curl -sf \
        -X POST \
        -H "Authorization: Bearer $CANARY_DEPLOY_TOKEN" \
        "${CANARY_URL}/deploy/post")
      echo "$result" | python3 -m json.tool
      pass=$(echo "$result" | python3 -c "import sys,json; print(json.load(sys.stdin)['data']['pass'])")
      if [ "$pass" != "True" ]; then
        echo "Post-deploy verification failed"
        exit 1
      fi
  environment:
    name: production
  needs: [deploy]
```

---

## Bitbucket Pipelines

```yaml
# bitbucket-pipelines.yml
pipelines:
  branches:
    main:
      - step:
          name: Pre-deploy check
          script:
            - |
              result=$(curl -sf \
                -H "Authorization: Bearer $CANARY_DEPLOY_TOKEN" \
                "$CANARY_BASE_URL/canary/deploy/pre")
              pass=$(echo "$result" | python3 -c "import sys,json; print(json.load(sys.stdin)['data']['pass'])")
              [ "$pass" = "True" ] || (echo "Pre-deploy failed"; exit 1)

      - step:
          name: Deploy
          script:
            - echo "Your deploy commands"

      - step:
          name: Post-deploy
          script:
            - |
              result=$(curl -sf -X POST \
                -H "Authorization: Bearer $CANARY_DEPLOY_TOKEN" \
                "$CANARY_BASE_URL/canary/deploy/post")
              pass=$(echo "$result" | python3 -c "import sys,json; print(json.load(sys.stdin)['data']['pass'])")
              [ "$pass" = "True" ] || (echo "Post-deploy failed"; exit 1)
```

---

## Maintenance window pattern

For deploys that require a maintenance window:

```bash
#!/usr/bin/env bash
set -euo pipefail

BASE="$CANARY_BASE_URL/canary"
AUTH="Authorization: Bearer $CANARY_DEPLOY_TOKEN"
RUNNER_IP="${RUNNER_IP:?set RUNNER_IP to the CI runner's egress IP}"

# 1. Check readiness
pre=$(curl -sf -H "$AUTH" "$BASE/deploy/pre")
[ "$(echo "$pre" | jq -r '.data.pass')" = "true" ] || { echo "Pre-deploy failed"; exit 1; }

# 2. Disable maintenance whenever the script exits, including when a later step
#    fails. Set before enabling, so a PUT that times out is undone too; a DELETE
#    with nothing to switch off changes nothing.
trap 'curl -sf -X DELETE -H "$AUTH" "$BASE/deploy/maintenance" >/dev/null' EXIT

# 3. Enable maintenance mode for every active sales channel. The CI runner's
#    IP stays allowed, so smoke tests can still reach the storefront.
curl -sf -X PUT -H "$AUTH" -H "Content-Type: application/json" \
  -d "{\"reason\":\"Scheduled release\",\"ip_allowlist\":[\"$RUNNER_IP\"]}" \
  "$BASE/deploy/maintenance"

# 4. Deploy
# ... your deploy commands ...

# 5. Post-deploy verification
post=$(curl -sf -X POST -H "$AUTH" "$BASE/deploy/post")
echo "$post" | jq .

# 6. Fail the pipeline if post-deploy had issues (the trap still disables maintenance)
[ "$(echo "$post" | jq -r '.data.pass')" = "true" ] || exit 1
```

---

## Kubernetes rolling deploy with health probes

Kubernetes delays routing traffic to a new pod until its readiness probe passes. Two things rule out plain `httpGet` probes with a token:

- Kubernetes does not expand `$(VAR)` in `httpHeaders` (only in `command`, `args` and `env`), so a probe cannot send a token from a Secret.
- The kubelet calls the pod over plain HTTP, at the pod IP, from the node's IP. With `APP_ENV=prod`, Canary answers `403 HTTPS required` to that, and the node IP is usually not in `CANARY_ALLOWED_CIDRS`.

So:

- **Liveness**: set `CANARY_PUBLIC_LIVENESS=true`. Then `GET /canary/health/live` needs no token, works over HTTP and ignores the IP allowlist (it is still rate limited). See [Configuration](../configuration.md#probes).
- **Readiness**: run `bin/console canary:health:ready` as an `exec` probe. It runs the same checks as `GET /canary/health/ready` in-process, without HTTP, and exits with 1 when one fails.

```yaml
# deployment.yaml (relevant excerpt)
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
            failureThreshold: 3   # restart after ~45 s without an answer

          readinessProbe:
            exec:
              # Runs in the image's working directory (/var/www/html in the Shopware images).
              command: ["php", "bin/console", "canary:health:ready"]
            initialDelaySeconds: 5
            periodSeconds: 10
            timeoutSeconds: 10   # the default of 1 s is too short for a console command
            failureThreshold: 3
```

With this setup:
- `livenessProbe` restarts pods whose web server or PHP-FPM no longer answers (deadlock, all workers stuck)
- `readinessProbe` keeps traffic away from a pod until all health checks pass
- Rolling deploys drain the old pod only after the new pod is ready

**Liveness and database outages.** `/health/live` runs no checks, but Shopware reads its list of active plugins from the database when it boots a request. While the database is unreachable, Shopware answers every request with `500`, Canary's included, so the liveness probe fails and Kubernetes restarts pods, which does not bring the database back. Keep `failureThreshold × periodSeconds` well above a short database blip (the example allows 45 s), or use a `tcpSocket` probe on the web port for liveness if restarts during a database outage are not acceptable.

The kubelet calls the pod directly, not through the ingress. If you do not want `/canary/health/live` reachable from the internet, block the path at the ingress or load balancer; the probe keeps working.

The same command works as a Docker health check: `HEALTHCHECK CMD php bin/console canary:health:ready || exit 1`.

The deploy token calls (`/deploy/pre`, `/deploy/post`) should still be made from your CI pipeline, not from the pod itself.
