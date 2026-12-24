# Extending: Custom Deploy Hooks

Deploy hooks add your own steps to the two deploy endpoints that a CI/CD pipeline calls (see [CI/CD Integration](../deployment/ci-cd.md)):

| Phase | Runs during | Use it for | A failing hook |
|---|---|---|---|
| `DeployPhase::PRE` | `GET /deploy/pre` | Checks before a deploy starts, e.g. "is the payment provider reachable?" | Sets `"pass": false`, so the pipeline stops before deploying |
| `DeployPhase::POST` | `POST /deploy/post` | Actions and checks after a deploy, e.g. warm a cache, send a release notification | Sets `"pass": false`, so the pipeline reports the deploy as failed. Nothing is rolled back |

`GET /deploy/pre` is meant to be read-only and may be called repeatedly, so a PRE hook should only check, not change anything.

Registered hooks and their phase are also listed in the admin UI (**Overview** tab, Deploy Hooks).

## Interface

```php
namespace YorvoLabs\Canary\Contract;

use YorvoLabs\Canary\Deploy\DeployHookResult;
use YorvoLabs\Canary\Deploy\DeployPhase;

interface DeployHookInterface
{
    /** Short, stable snake_case identifier, e.g. "warm_cache". */
    public function getName(): string;

    /** The phase in which this hook runs: DeployPhase::PRE or DeployPhase::POST. */
    public function getPhase(): DeployPhase;

    /** Run the hook. Must never throw: catch exceptions and return DeployHookResult::fail(). */
    public function execute(): DeployHookResult;
}
```

A hook runs in exactly one phase. Write two classes if you need both.

## Results

```php
use YorvoLabs\Canary\Deploy\DeployHookResult;

DeployHookResult::pass(string $name, int $durationMs, ?string $message = null);
DeployHookResult::fail(string $name, int $durationMs, string $message);
```

Measure the duration yourself with `YorvoLabs\Canary\Util\Stopwatch` (`Stopwatch::start()`, then `Stopwatch::elapsedMs($start)`). It must be an `int`; with `strict_types`, a float is a `TypeError`.

## Example: PRE hook, check an external API

```php
<?php

declare(strict_types=1);

namespace MyPlugin\Canary;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use YorvoLabs\Canary\Contract\DeployHookInterface;
use YorvoLabs\Canary\Deploy\DeployHookResult;
use YorvoLabs\Canary\Deploy\DeployPhase;
use YorvoLabs\Canary\Util\Stopwatch;

final class PaymentApiPreCheck implements DeployHookInterface
{
    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $paymentApiUrl,
    ) {}

    public function getName(): string
    {
        return 'payment_api_reachable';
    }

    public function getPhase(): DeployPhase
    {
        return DeployPhase::PRE;
    }

    public function execute(): DeployHookResult
    {
        $start = Stopwatch::start();

        try {
            $status = $this->http->request('GET', $this->paymentApiUrl . '/health', ['timeout' => 5])->getStatusCode();
        } catch (\Throwable $e) {
            return DeployHookResult::fail($this->getName(), Stopwatch::elapsedMs($start), $e->getMessage());
        }

        if ($status !== 200) {
            return DeployHookResult::fail($this->getName(), Stopwatch::elapsedMs($start), "Payment API returned HTTP {$status}");
        }

        return DeployHookResult::pass($this->getName(), Stopwatch::elapsedMs($start), 'Payment API reachable');
    }
}
```

## Example: POST hook, release notification

This hook reports `pass` even when the notification cannot be sent, so that a chat outage does not mark the deploy as failed. The message still shows what happened.

```php
<?php

declare(strict_types=1);

namespace MyPlugin\Canary;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use YorvoLabs\Canary\Contract\DeployHookInterface;
use YorvoLabs\Canary\Deploy\DeployHookResult;
use YorvoLabs\Canary\Deploy\DeployPhase;
use YorvoLabs\Canary\Util\Stopwatch;

final class ReleaseNotifier implements DeployHookInterface
{
    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $webhookUrl,
        private readonly string $appVersion,
    ) {}

    public function getName(): string
    {
        return 'release_notification';
    }

    public function getPhase(): DeployPhase
    {
        return DeployPhase::POST;
    }

    public function execute(): DeployHookResult
    {
        $start = Stopwatch::start();

        try {
            $this->http->request('POST', $this->webhookUrl, [
                'json'    => ['text' => "Deployed version {$this->appVersion}."],
                'timeout' => 5,
            ])->getStatusCode(); // waits for the response, so errors are caught here

            return DeployHookResult::pass($this->getName(), Stopwatch::elapsedMs($start), 'Notification sent');
        } catch (\Throwable $e) {
            return DeployHookResult::pass($this->getName(), Stopwatch::elapsedMs($start), 'Notification skipped: ' . $e->getMessage());
        }
    }
}
```

## Registering in Shopware

Tag the services with `canary.deploy_hook` in your plugin's `src/Resources/config/services.php`:

```php
<?php

declare(strict_types=1);

use MyPlugin\Canary\PaymentApiPreCheck;
use MyPlugin\Canary\ReleaseNotifier;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(PaymentApiPreCheck::class)
        ->args([service('http_client'), '%env(PAYMENT_API_URL)%'])
        ->tag('canary.deploy_hook');

    $services->set(ReleaseNotifier::class)
        ->args([service('http_client'), '%env(RELEASE_WEBHOOK_URL)%', '%env(APP_VERSION)%'])
        ->tag('canary.deploy_hook');
};
```

Shopware 6.8 no longer loads `services.xml`; on 6.6 and 6.7 the XML form still works.

The environment variables in this example are your own; set them before you clear the cache. Then run `bin/console cache:clear`. `DeployHookRunner` receives every service with the tag and, per phase, runs the hooks of that phase one after another.

## How results appear

PRE hooks are added to `checks` in `GET /deploy/pre`, after the built-in checks. The message goes into `detail.message`; `detail` is empty when there is no message. PRE checks have no duration.

```json
{
  "ok": true,
  "data": {
    "pass": false,
    "checks": [
      { "name": "maintenance_not_active", "pass": true,  "detail": { "maintenance_enabled": false, "sales_channel_ids": [] } },
      { "name": "queue_depth",            "pass": true,  "detail": { "depth": 3, "threshold": 100 } },
      { "name": "failed_messages",        "pass": true,  "detail": { "count": 0, "threshold": 0 } },
      { "name": "payment_api_reachable",  "pass": false, "detail": { "message": "Payment API returned HTTP 503" } }
    ]
  },
  "meta": { "request_id": "canary-...", "duration_ms": 140 }
}
```

POST hooks are added to `steps` in `POST /deploy/post`, after the built-in steps (`opcache_reset`, `cache_clear`, `readiness_check`). All steps run, even when an earlier one failed.

```json
{
  "ok": true,
  "data": {
    "pass": true,
    "steps": [
      { "name": "opcache_reset",        "pass": true, "duration_ms": 5,   "detail": { "reset": true } },
      { "name": "cache_clear",          "pass": true, "duration_ms": 95,  "detail": { "pools_cleared": ["object", "http"] } },
      { "name": "readiness_check",      "pass": true, "duration_ms": 12,  "detail": { "status": "pass", "checks": [] } },
      { "name": "release_notification", "pass": true, "duration_ms": 220, "detail": { "message": "Notification sent" } }
    ]
  },
  "meta": { "request_id": "canary-...", "duration_ms": 335 }
}
```

(`readiness_check.detail.checks` lists each health check with `name`, `status` and `duration_ms`; shortened here.)

## Rules

- **Do not throw.** If a hook throws anyway, the runner catches it and records a failed result with the message `Hook threw an unexpected exception: <message>`, so the other hooks still run.
- **Keep hooks short.** Hooks run inside the HTTP request, one after another. Set timeouts on network calls so a slow service cannot hold up the deploy endpoint.
- **Keep names stable.** Pipelines may look for a hook by name in the response.
