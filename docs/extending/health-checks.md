# Extending: Custom Health Checks

A health check tests one dependency (database, cache, a disk, an external API) and reports `pass`, `warn` or `fail`. Add your own to check what matters for your shop, next to the built-in checks.

Your check runs everywhere the built-in checks run:

| Where | Effect of your result |
|---|---|
| `GET /health/ready` | Listed in `checks`; a `fail` makes the response `503` |
| `bin/console canary:health:ready` | One line per check; a `fail` makes the exit code `1` (used by Kubernetes `exec` readiness probes) |
| `GET /health/metrics` | Gauges `health_check_<name>` (1 = pass, 2 = warn, 0 = fail) and `health_check_<name>_duration_ms`; in Prometheus format with the `canary_` prefix |
| `POST /deploy/post` | Part of the `readiness_check` step; a `fail` makes the deploy result `"pass": false` |
| Admin UI | **Overview** tab, Readiness Checks |

Because readiness probes run the checks every few seconds, keep each check fast and cheap.

## Interface

```php
namespace YorvoLabs\Canary\Contract;

use YorvoLabs\Canary\Health\HealthCheckResult;

interface HealthCheckInterface
{
    /** Short, stable snake_case identifier, e.g. "database", "disk_space". */
    public function getName(): string;

    /** Run the check. Must never throw: catch exceptions and return a fail result. */
    public function execute(): HealthCheckResult;
}
```

## Results

```php
use YorvoLabs\Canary\Health\HealthCheckResult;

HealthCheckResult::pass(string $name, int $durationMs, array $detail = []);
HealthCheckResult::warn(string $name, int $durationMs, string $error, array $detail = []);
HealthCheckResult::fail(string $name, int $durationMs, string $error, array $detail = []);
```

| Status | Use it when | `/health/ready` |
|---|---|---|
| `pass` | The dependency works | `200` |
| `warn` | Degraded but usable (slow, nearly full); not a reason to take the instance out of rotation | `200` |
| `fail` | The dependency is unusable | `503` |

The worst status of all checks is the overall status. A shop can list checks in [`CANARY_NON_CRITICAL_CHECKS`](../configuration.md#non-critical-checks); a `fail` of a listed check then counts as `warn`.

- `$durationMs` is an `int`. Measure it with `YorvoLabs\Canary\Util\Stopwatch`, as the built-in checks do (`Stopwatch::start()`, then `Stopwatch::elapsedMs($start)`). With `strict_types`, passing a float (such as `(hrtime(true) - $start) / 1_000_000`) is a `TypeError`.
- `$detail` is an optional key-value map that appears in the response. Do not put credentials or internal addresses in it.

## Example: free disk space

A complete check without external dependencies: it warns below 10% free space and fails below 2%.

```php
<?php

declare(strict_types=1);

namespace MyPlugin\Canary;

use YorvoLabs\Canary\Contract\HealthCheckInterface;
use YorvoLabs\Canary\Health\HealthCheckResult;
use YorvoLabs\Canary\Util\Stopwatch;

final class DiskSpaceCheck implements HealthCheckInterface
{
    public function __construct(
        private readonly string $path,
        private readonly float $warnBelowPercent = 10.0,
        private readonly float $failBelowPercent = 2.0,
    ) {}

    public function getName(): string
    {
        return 'disk_space';
    }

    public function execute(): HealthCheckResult
    {
        $start = Stopwatch::start();

        $free  = @disk_free_space($this->path);
        $total = @disk_total_space($this->path);

        if ($free === false || $total === false || $total <= 0) {
            return HealthCheckResult::fail($this->getName(), Stopwatch::elapsedMs($start), 'Cannot read disk space');
        }

        $freePercent = round($free / $total * 100, 1);
        $detail      = ['free_percent' => $freePercent];
        $durationMs  = Stopwatch::elapsedMs($start);

        if ($freePercent < $this->failBelowPercent) {
            return HealthCheckResult::fail($this->getName(), $durationMs, "Only {$freePercent}% disk space free", $detail);
        }

        if ($freePercent < $this->warnBelowPercent) {
            return HealthCheckResult::warn($this->getName(), $durationMs, "Only {$freePercent}% disk space free", $detail);
        }

        return HealthCheckResult::pass($this->getName(), $durationMs, $detail);
    }
}
```

## Registering in Shopware

Register the class as a service with the `canary.health_check` tag, in your plugin's `src/Resources/config/services.php`:

```php
<?php

declare(strict_types=1);

use MyPlugin\Canary\DiskSpaceCheck;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->services()
        ->set(DiskSpaceCheck::class)
        ->args(['%kernel.project_dir%'])
        ->tag('canary.health_check');
};
```

Shopware 6.8 no longer loads `services.xml`; on 6.6 and 6.7 the XML form still works.

Then run `bin/console cache:clear`. `HealthCheckRunner` receives every service with this tag (a `tagged_iterator`) and runs them one after another.

Your plugin uses the interfaces from `yorvolabs/canary`, so require `yorvolabs/canary-bridge-shopware` in its `composer.json` and keep the YorvoLabs Canary plugin active.

Outside Shopware, tag the service the same way in your own container; see [Extending: New Bridge](new-bridge.md).

## Rules

- **Do not throw.** If a check throws anyway, the runner records it as `fail` with the message `Check threw an unexpected exception: <message>`. Catch exceptions yourself to control the message.
- **Measure the real duration.** Do not hard-code `0`; slow checks show up in the metrics.
- **Keep the name stable.** It becomes part of metric names (`canary_health_check_<name>`), so dashboards and alerts depend on it. Use lowercase letters, digits and underscores only, so that the metric name is valid.
- **Use `warn` for degraded states.** It keeps `/health/ready` at `200`, so the instance stays in rotation.

## Built-in checks (Shopware bridge)

| Name | What it checks | Result |
|---|---|---|
| `database` | `SELECT 1` on Shopware's database connection | `fail` if the query fails |
| `cache_adapter` | Write, read and delete of a probe key in Shopware's object cache pool | `fail` if the round trip fails |
| `filesystem` | `var/cache` and `var/log` exist and are writable | `fail` naming the directories that are not |
| `elasticsearch` | TCP connection to the first host in `SHOPWARE_ES_HOSTS` | `pass` with `not_configured: true` if the variable is empty; `fail` if the connection fails |
| `message_queue` | Message counts of the Symfony Messenger transports | `fail` if a transport cannot be read; `warn` if pending messages exceed `CANARY_DEPLOY_QUEUE_THRESHOLD` or failed messages exceed `CANARY_DEPLOY_FAILED_THRESHOLD`. See [Configuration](../configuration.md#deploy-thresholds) |
| `mail_delivery` | Results of the mails the shop sent | `warn` after `CANARY_MAIL_FAILURE_THRESHOLD` failed mails in a row, or if the results cannot be read; never `fail`. `pass` with `no_mail_recorded: true` before the first mail. See [Configuration](../configuration.md#mail-delivery) |
| `scheduled_tasks` | Shopware's scheduled tasks | `warn` if a task is overdue by more than `CANARY_SCHEDULED_TASK_OVERDUE_MINUTES` or has failed, or if the tasks cannot be read; never `fail`. See [Configuration](../configuration.md#scheduled-tasks) |
