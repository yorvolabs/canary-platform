<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Health;

use Doctrine\DBAL\Connection;
use YorvoLabs\Canary\Configuration\Options;
use YorvoLabs\Canary\Contract\HealthCheckInterface;
use YorvoLabs\Canary\Health\HealthCheckResult;
use YorvoLabs\Canary\Util\Stopwatch;

/**
 * Notices when Shopware's scheduled tasks stop running: no scheduler
 * (scheduled-task:run), no queue worker, or a task that failed.
 *
 * Returns WARN when a task is overdue by more than
 * CANARY_SCHEDULED_TASK_OVERDUE_MINUTES (default 120), when a task has the
 * status "failed" (Shopware does not run it again by itself), and when the
 * tasks cannot be read.
 * Never returns FAIL: the shop still sells, and FAIL would take it out of
 * rotation.
 *
 * Overdue is measured from next_execution_time, which stays the same until the
 * task has run. updated_at would not do: Shopware requeues stuck tasks every
 * 12 hours, which resets it. Running, skipped and inactive tasks are ignored.
 */
final class ScheduledTasksCheck implements HealthCheckInterface
{
    private const MAX_NAMES = 5;

    public function __construct(
        private readonly Connection $connection,
        private readonly Options $options,
    ) {}

    public function getName(): string
    {
        return 'scheduled_tasks';
    }

    public function execute(): HealthCheckResult
    {
        $start = Stopwatch::start();
        $limit = $this->options->getScheduledTaskOverdueMinutes();

        try {
            // Shopware stores UTC.
            $dueBefore = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
                ->modify("-{$limit} minutes")
                ->format('Y-m-d H:i:s');

            $rows = $this->connection->fetchAllAssociative(
                "SELECT name, status, next_execution_time FROM scheduled_task
                 WHERE status = 'failed' OR (status IN ('scheduled', 'queued') AND next_execution_time < ?)
                 ORDER BY next_execution_time, name",
                [$dueBefore],
            );
        } catch (\Throwable $e) {
            return HealthCheckResult::warn(
                $this->getName(),
                Stopwatch::elapsedMs($start),
                'Scheduled tasks cannot be read: ' . $e->getMessage(),
            );
        }

        $durationMs = Stopwatch::elapsedMs($start);
        $failed     = array_values(array_filter($rows, static fn(array $row): bool => $row['status'] === 'failed'));
        $overdue    = array_values(array_filter($rows, static fn(array $row): bool => $row['status'] !== 'failed'));

        $detail = [
            'overdue'               => count($overdue),
            'failed'                => count($failed),
            'overdue_limit_minutes' => $limit,
        ];

        if ($rows === []) {
            return HealthCheckResult::pass($this->getName(), $durationMs, $detail);
        }

        $problems = [];
        if ($overdue !== []) {
            $detail['overdue_tasks'] = self::names($overdue);
            $detail['oldest_due_at'] = (new \DateTimeImmutable((string) $overdue[0]['next_execution_time'], new \DateTimeZone('UTC')))
                ->format(\DateTimeInterface::ATOM);
            $problems[] = count($overdue) . " scheduled task(s) overdue by more than {$limit} minutes";
        }
        if ($failed !== []) {
            $detail['failed_tasks'] = self::names($failed);
            $problems[]             = count($failed) . ' scheduled task(s) failed';
        }

        return HealthCheckResult::warn($this->getName(), $durationMs, implode('; ', $problems), $detail);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private static function names(array $rows): array
    {
        return array_map(
            static fn(array $row): string => (string) $row['name'],
            array_slice($rows, 0, self::MAX_NAMES),
        );
    }
}
