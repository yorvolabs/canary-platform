<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Queue;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use YorvoLabs\Canary\Bridge\Shopware\Queue\QueueStatsUnavailableException;

final class MessengerQueueStatsTest extends TestCase
{
    #[Test]
    public function it_sums_every_transport_except_the_failure_transport(): void
    {
        $snapshot = FakeTransports::stats(['async' => 5, 'low_priority' => 2, 'failed' => 3])->collect();

        self::assertSame(7, $snapshot->pending);
        self::assertSame(3, $snapshot->failed);
        self::assertSame('failed', $snapshot->failureTransport);
        self::assertSame(['async' => 5, 'failed' => 3, 'low_priority' => 2], $snapshot->transports);
    }

    #[Test]
    public function the_failure_transport_is_recognised_by_identity_not_name(): void
    {
        $snapshot = FakeTransports::stats(['async' => 5, 'dead' => 4, 'failed' => 1], failureTransport: 'dead')->collect();

        self::assertSame(6, $snapshot->pending);
        self::assertSame(4, $snapshot->failed);
        self::assertSame('dead', $snapshot->failureTransport);
    }

    #[Test]
    public function without_a_configured_failure_transport_the_one_named_failed_counts_as_failed(): void
    {
        $snapshot = FakeTransports::stats(['async' => 5, 'failed' => 1], failureTransport: null)->collect();

        self::assertSame(5, $snapshot->pending);
        self::assertSame(1, $snapshot->failed);
    }

    #[Test]
    public function transports_that_cannot_count_are_listed_as_null(): void
    {
        $snapshot = FakeTransports::stats(['async' => null, 'failed' => 0])->collect();

        self::assertSame(0, $snapshot->pending);
        self::assertSame(['async' => null, 'failed' => 0], $snapshot->transports);
    }

    #[Test]
    public function an_unreadable_transport_throws_instead_of_counting_zero(): void
    {
        $stats = FakeTransports::stats(['async' => new \RuntimeException('Connection refused'), 'failed' => 0]);

        $this->expectException(QueueStatsUnavailableException::class);
        $this->expectExceptionMessage('Transport "async" cannot be read: Connection refused');

        $stats->collect();
    }
}
