<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Health;

use YorvoLabs\Canary\Configuration\Options;
use YorvoLabs\Canary\Contract\HealthCheckInterface;
use YorvoLabs\Canary\Util\Stopwatch;

/**
 * Runs a collection of HealthCheckInterface implementations and
 * aggregates the results into a single HealthRunResult.
 *
 * Execution is sequential — checks are run in registration order.
 * Any check that throws (despite the contract forbidding it) is caught
 * here and recorded as FAIL so a buggy check can never take down the runner.
 *
 * With Options, a FAIL of a check listed in CANARY_NON_CRITICAL_CHECKS is
 * recorded as WARN, with "non_critical": true in its detail.
 */
final class HealthCheckRunner
{
    /** @var list<HealthCheckInterface> */
    private array $checks = [];

    /** @param iterable<HealthCheckInterface> $checks */
    public function __construct(
        iterable $checks = [],
        private readonly Options|null $options = null,
    ) {
        foreach ($checks as $check) {
            $this->add($check);
        }
    }

    public function add(HealthCheckInterface $check): void
    {
        $this->checks[] = $check;
    }

    /** @return list<string> */
    public function getCheckNames(): array
    {
        return array_map(static fn(HealthCheckInterface $check): string => $check->getName(), $this->checks);
    }

    public function run(): HealthRunResult
    {
        $nonCritical = $this->options?->getNonCriticalChecks() ?? [];
        $results = [];
        $overallStatus = HealthStatus::PASS;

        foreach ($this->checks as $check) {
            $start = Stopwatch::start();

            try {
                $result = $check->execute();
            } catch (\Throwable $e) {
                $durationMs = Stopwatch::elapsedMs($start);
                $result = HealthCheckResult::fail(
                    $check->getName(),
                    $durationMs,
                    'Check threw an unexpected exception: ' . $e->getMessage(),
                );
            }

            if ($result->status === HealthStatus::FAIL && in_array($check->getName(), $nonCritical, true)) {
                $result = $result->asNonCritical();
            }

            $results[] = $result;
            $overallStatus = $overallStatus->merge($result->status);
        }

        return new HealthRunResult($overallStatus, $results);
    }
}
