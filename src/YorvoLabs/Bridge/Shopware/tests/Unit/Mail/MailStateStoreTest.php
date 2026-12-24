<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Mail;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use YorvoLabs\Canary\Bridge\Shopware\Mail\MailStateStore;

/** The SQL itself runs against MySQL in tests/Integration/Mail/MailDeliveryTest. */
final class MailStateStoreTest extends TestCase
{
    private const NOW = 1_800_000_000;

    /** @var list<array{string, array<mixed>}> */
    private array $statements = [];

    /** @param array<string, mixed>|false $row */
    private function store(array|false $row, \Throwable|null $insertError = null): MailStateStore
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAssociative')->willReturn($row);
        $connection->method('executeStatement')->willReturnCallback(
            function (string $sql, array $params = []) use ($insertError): int {
                $this->statements[] = [$sql, $params];
                if ($insertError !== null && str_starts_with($sql, 'INSERT')) {
                    throw $insertError;
                }

                return 1;
            },
        );

        return new MailStateStore($connection, static fn(): int => self::NOW);
    }

    /** @return array<string, mixed> */
    private static function row(int $failures, int $successAge): array
    {
        return [
            'last_success_at'        => gmdate('Y-m-d H:i:s', self::NOW - $successAge),
            'last_failure_at'        => null,
            'failures_since_success' => (string) $failures,
            'last_error'             => null,
        ];
    }

    #[Test]
    public function it_returns_null_when_nothing_is_recorded(): void
    {
        self::assertNull($this->store(false)->load());
    }

    #[Test]
    public function it_reads_times_as_utc(): void
    {
        $state = $this->store(self::row(3, 10))->load();

        self::assertNotNull($state);
        self::assertSame(self::NOW - 10, $state->lastSuccessAt?->getTimestamp());
        self::assertNull($state->lastFailureAt);
        self::assertSame(3, $state->failuresSinceSuccess);
    }

    #[Test]
    public function it_does_not_write_every_success(): void
    {
        $this->store(self::row(0, 59))->recordSuccess();

        self::assertSame([], $this->statements);
    }

    #[Test]
    public function it_writes_a_success_once_the_last_one_is_a_minute_old(): void
    {
        $this->store(self::row(0, 60))->recordSuccess();

        self::assertCount(3, $this->statements);
    }

    #[Test]
    public function it_always_writes_a_success_after_a_failure(): void
    {
        $this->store(self::row(1, 0))->recordSuccess();

        self::assertStringContainsString('failures_since_success = 0', $this->statements[1][0]);
    }

    #[Test]
    public function it_restores_the_lock_timeout_when_the_write_fails(): void
    {
        try {
            $this->store(false, new \RuntimeException('Lock wait timeout exceeded'))->recordFailure('x');
            self::fail('Expected the database error');
        } catch (\RuntimeException) {
        }

        self::assertCount(3, $this->statements);
        self::assertSame('SET SESSION innodb_lock_wait_timeout = @canary_lock_wait', $this->statements[2][0]);
    }
}
