<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Health;

use Doctrine\DBAL\Exception\TableNotFoundException;
use YorvoLabs\Canary\Bridge\Shopware\Mail\MailStateStore;
use YorvoLabs\Canary\Configuration\Options;
use YorvoLabs\Canary\Contract\HealthCheckInterface;
use YorvoLabs\Canary\Health\HealthCheckResult;
use YorvoLabs\Canary\Util\Stopwatch;

/**
 * Reports whether the shop's own mails reach the mail server, from the results
 * recorded by MailResultSubscriber. Sends nothing itself.
 *
 * Returns WARN after CANARY_MAIL_FAILURE_THRESHOLD (default 2) failures in a
 * row, until the next mail is sent, and when the results cannot be read.
 * Never returns FAIL: a shop that cannot send mail still sells, and FAIL would
 * take it out of rotation.
 */
final class MailDeliveryCheck implements HealthCheckInterface
{
    public function __construct(
        private readonly MailStateStore $store,
        private readonly Options $options,
    ) {}

    public function getName(): string
    {
        return 'mail_delivery';
    }

    public function execute(): HealthCheckResult
    {
        $start = Stopwatch::start();

        try {
            $state = $this->store->load();
        } catch (TableNotFoundException) {
            return HealthCheckResult::warn(
                $this->getName(),
                Stopwatch::elapsedMs($start),
                'Mail results are not recorded: the database table is missing. Run bin/console plugin:update YorvoLabsCanary',
            );
        } catch (\Throwable $e) {
            return HealthCheckResult::warn(
                $this->getName(),
                Stopwatch::elapsedMs($start),
                'Mail results cannot be read: ' . $e->getMessage(),
            );
        }

        $durationMs = Stopwatch::elapsedMs($start);

        if ($state === null) {
            return HealthCheckResult::pass($this->getName(), $durationMs, ['no_mail_recorded' => true]);
        }

        $failures  = $state->failuresSinceSuccess;
        $threshold = $this->options->getMailFailureThreshold();
        $detail    = [
            'last_success_at'        => $state->lastSuccessAt?->format(\DateTimeInterface::ATOM),
            'last_failure_at'        => $state->lastFailureAt?->format(\DateTimeInterface::ATOM),
            'failures_since_success' => $failures,
            'failure_threshold'      => $threshold,
        ];

        if ($state->lastError !== null) {
            $detail['last_error'] = $state->lastError;
        }

        if ($failures >= $threshold) {
            return HealthCheckResult::warn(
                $this->getName(),
                $durationMs,
                "Mail delivery failed {$failures} time(s) in a row",
                $detail,
            );
        }

        return HealthCheckResult::pass($this->getName(), $durationMs, $detail);
    }
}
