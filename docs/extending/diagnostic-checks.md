# Extending: Custom Diagnostic Checks

A diagnostic check validates configuration: a required setting is present, a value has the expected form, a feature is set up the way production needs it. Each check returns pass or fail with a message.

Diagnostic checks run only on demand, not on every probe:

- `GET /diag/config` (`DIAGNOSTICS` token), in the `validation` array
- Admin UI, **Overview** tab, Configuration Validation

A failing diagnostic check does not change any HTTP status: `/diag/config` answers `200` and you read `pass` per check. Use a [health check](health-checks.md) instead if a problem should fail readiness.

## Interface

```php
namespace YorvoLabs\Canary\Contract;

use YorvoLabs\Canary\Diagnostics\DiagnosticsResult;

interface DiagnosticsInterface
{
    /** Short, stable snake_case identifier, e.g. "app_env". */
    public function getName(): string;

    /** Run the check. Must never throw: catch exceptions and return a fail result. */
    public function execute(): DiagnosticsResult;
}
```

## Results

```php
use YorvoLabs\Canary\Diagnostics\DiagnosticsResult;

DiagnosticsResult::pass(string $name, ?string $message = null, array $detail = []);
DiagnosticsResult::fail(string $name, string $message, array $detail = []);
```

`$detail` is an optional key-value map shown in the response. Do not put secrets in it.

## Example: require an API key

```php
<?php

declare(strict_types=1);

namespace MyPlugin\Canary;

use YorvoLabs\Canary\Contract\DiagnosticsInterface;
use YorvoLabs\Canary\Diagnostics\DiagnosticsResult;

final class PaymentApiKeyCheck implements DiagnosticsInterface
{
    public function __construct(private readonly ?string $apiKey) {}

    public function getName(): string
    {
        return 'payment_api_key';
    }

    public function execute(): DiagnosticsResult
    {
        if ($this->apiKey === null || $this->apiKey === '') {
            return DiagnosticsResult::fail($this->getName(), 'PAYMENT_API_KEY is not set');
        }

        if (!str_starts_with($this->apiKey, 'live_')) {
            return DiagnosticsResult::fail($this->getName(), 'PAYMENT_API_KEY is not a live key');
        }

        return DiagnosticsResult::pass($this->getName(), 'PAYMENT_API_KEY is configured');
    }
}
```

## Registering in Shopware

Tag the service with `canary.diagnostic` in your plugin's `src/Resources/config/services.php`:

```php
<?php

declare(strict_types=1);

use MyPlugin\Canary\PaymentApiKeyCheck;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->services()
        ->set(PaymentApiKeyCheck::class)
        ->args(['%env(default::PAYMENT_API_KEY)%'])
        ->tag('canary.diagnostic');
};
```

Shopware 6.8 no longer loads `services.xml`; on 6.6 and 6.7 the XML form still works.

`%env(default::PAYMENT_API_KEY)%` passes `null` when the variable is not set, so the check can report it instead of the container failing. Run `bin/console cache:clear` afterwards. `DiagnosticsRunner` receives every service with the tag and runs them one after another.

If a check throws anyway, the runner records it as failed with the message `Check threw an unexpected exception: <message>`.

## How results appear

`GET /canary/diag/config`:

```json
{
  "ok": true,
  "data": {
    "namespace": "YorvoLabsCanary",
    "snapshot": { "...": "..." },
    "validation": [
      { "name": "app_env",         "pass": true,  "message": "APP_ENV is prod" },
      { "name": "payment_api_key", "pass": false, "message": "PAYMENT_API_KEY is not set" }
    ]
  },
  "meta": { "request_id": "canary-...", "duration_ms": 9 }
}
```

`message` is left out when it is `null`, `detail` when it is empty. For `snapshot` and the `namespace` parameter, see the [API Reference](../api-reference.md#get-canarydiagconfig).

## Built-in checks (Shopware bridge)

| Name | Passes when | Fails when |
|---|---|---|
| `app_env` | The kernel environment is `prod` | Any other environment |
| `queue_transport` | `MESSENGER_TRANSPORT_DSN` is not set, or is not `sync://` | `MESSENGER_TRANSPORT_DSN` starts with `sync://` (messages are handled during the request) |
| `mailer_transport` | The mail settings Shopware uses are complete: the mail agent from the admin's mailer settings, or `MAILER_DSN` if no agent is set. `detail` has the `source` (`admin` or `env`) and the `transport`. Does not test sending; see the [`mail_delivery` health check](health-checks.md) | Delivery is disabled (mailer settings or staging mode), the mail agent or its sendmail options are not valid, the SMTP host is missing, a setting that OAuth login needs is missing (token URL, client ID, client secret or sender address), or `MAILER_DSN` is used and is empty, not valid or a `null://` transport |
| `token_strength` | Every configured token looks random (core check, `TokenStrengthCheck`) | A token has fewer than 8 distinct characters or repeats an 8-character sequence, e.g. a hand-made or placeholder token. Names the scopes, never the tokens |
| `non_critical_checks` | Every name in `CANARY_NON_CRITICAL_CHECKS` is a health check, or the setting is empty (core check, `NonCriticalChecksCheck`) | A name is unknown. `detail` has the `unknown` and the `known` names |
