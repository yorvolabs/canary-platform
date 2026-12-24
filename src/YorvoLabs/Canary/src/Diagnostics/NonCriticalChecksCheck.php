<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Diagnostics;

use YorvoLabs\Canary\Configuration\Options;
use YorvoLabs\Canary\Contract\DiagnosticsInterface;
use YorvoLabs\Canary\Health\HealthCheckRunner;

/**
 * Fails when CANARY_NON_CRITICAL_CHECKS names a health check that does not
 * exist: a typo there has no effect, so the check meant would still fail
 * readiness.
 */
final class NonCriticalChecksCheck implements DiagnosticsInterface
{
    public function __construct(
        private readonly Options $options,
        private readonly HealthCheckRunner $runner,
    ) {}

    public function getName(): string
    {
        return 'non_critical_checks';
    }

    public function execute(): DiagnosticsResult
    {
        $configured = $this->options->getNonCriticalChecks();
        if ($configured === []) {
            return DiagnosticsResult::pass($this->getName(), 'Every health check can fail readiness');
        }

        $known   = $this->runner->getCheckNames();
        $unknown = array_values(array_diff($configured, $known));
        if ($unknown === []) {
            return DiagnosticsResult::pass(
                $this->getName(),
                'Failures that are only warnings: ' . implode(', ', $configured),
            );
        }

        return DiagnosticsResult::fail(
            $this->getName(),
            'CANARY_NON_CRITICAL_CHECKS has unknown health checks: ' . implode(', ', $unknown),
            ['unknown' => $unknown, 'known' => $known],
        );
    }
}
