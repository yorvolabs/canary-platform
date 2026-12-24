<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Health;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use YorvoLabs\Canary\Bridge\Shopware\Health\ScheduledTasksCheck;
use YorvoLabs\Canary\Configuration\Options;
use YorvoLabs\Canary\Health\HealthCheckResult;
use YorvoLabs\Canary\Health\HealthStatus;

final class ScheduledTasksCheckTest extends TestCase
{
    /** @param list<array{name: string, status: string, next_execution_time: string}> $rows */
    private function runCheck(array $rows): HealthCheckResult
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn($rows);

        return (new ScheduledTasksCheck($connection, Options::fromArray([])))->execute();
    }

    #[Test]
    public function it_passes_when_no_task_is_late_or_failed(): void
    {
        $result = $this->runCheck([]);

        self::assertSame('scheduled_tasks', $result->name);
        self::assertSame(HealthStatus::PASS, $result->status);
        self::assertSame(['overdue' => 0, 'failed' => 0, 'overdue_limit_minutes' => 120], $result->detail);
    }

    #[Test]
    public function it_warns_and_names_overdue_and_failed_tasks(): void
    {
        $result = $this->runCheck([
            ['name' => 'a.late', 'status' => 'queued', 'next_execution_time' => '2026-01-01 08:00:00.000'],
            ['name' => 'b.failed', 'status' => 'failed', 'next_execution_time' => '2026-01-01 08:30:00.000'],
            ['name' => 'c.late', 'status' => 'scheduled', 'next_execution_time' => '2026-01-01 09:00:00.000'],
        ]);

        self::assertSame(HealthStatus::WARN, $result->status);
        self::assertSame('2 scheduled task(s) overdue by more than 120 minutes; 1 scheduled task(s) failed', $result->error);
        self::assertSame(['a.late', 'c.late'], $result->detail['overdue_tasks']);
        self::assertSame(['b.failed'], $result->detail['failed_tasks']);
        self::assertSame('2026-01-01T08:00:00+00:00', $result->detail['oldest_due_at']);
    }

    #[Test]
    public function it_names_at_most_five_tasks(): void
    {
        $rows = array_map(
            static fn(int $i): array => ['name' => "task.{$i}", 'status' => 'scheduled', 'next_execution_time' => '2026-01-01 08:00:00'],
            range(1, 8),
        );

        $result = $this->runCheck($rows);

        self::assertSame(8, $result->detail['overdue']);
        self::assertCount(5, $result->detail['overdue_tasks']);
    }

    #[Test]
    public function it_warns_when_the_tasks_cannot_be_read(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willThrowException(new \RuntimeException('gone'));

        $result = (new ScheduledTasksCheck($connection, Options::fromArray([])))->execute();

        self::assertSame(HealthStatus::WARN, $result->status);
    }
}
