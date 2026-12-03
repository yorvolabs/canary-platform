<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Health;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use YorvoLabs\Canary\Bridge\Shopware\Health\MessageQueueCheck;
use YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Queue\FakeTransports;
use YorvoLabs\Canary\Configuration\Options;
use YorvoLabs\Canary\Health\HealthStatus;

final class MessageQueueCheckTest extends TestCase
{
    /**
     * @param array<string, int|\Throwable|null> $transports
     */
    private function makeCheck(array $transports, int $queueThreshold = 100, int $failedThreshold = 0): MessageQueueCheck
    {
        $options = Options::fromArray([
            'CANARY_DEPLOY_QUEUE_THRESHOLD'  => (string) $queueThreshold,
            'CANARY_DEPLOY_FAILED_THRESHOLD' => (string) $failedThreshold,
        ]);

        return new MessageQueueCheck(FakeTransports::stats($transports), $options);
    }

    #[Test]
    public function it_returns_the_correct_name(): void
    {
        self::assertSame('message_queue', $this->makeCheck(['async' => 0, 'failed' => 0])->getName());
    }

    #[Test]
    public function it_passes_when_counts_are_within_thresholds(): void
    {
        $result = $this->makeCheck(['async' => 3, 'low_priority' => 2, 'failed' => 0])->execute();

        self::assertSame(HealthStatus::PASS, $result->status);
        self::assertSame(5, $result->detail['depth']);
        self::assertSame(0, $result->detail['failed']);
        self::assertSame(['async' => 3, 'failed' => 0, 'low_priority' => 2], $result->detail['transports']);
    }

    #[Test]
    public function it_warns_when_queue_depth_exceeds_threshold(): void
    {
        $result = $this->makeCheck(['async' => 101, 'failed' => 0], queueThreshold: 100)->execute();

        self::assertSame(HealthStatus::WARN, $result->status);
        self::assertStringContainsString('101', (string) $result->error);
    }

    #[Test]
    public function it_warns_when_failed_messages_exceed_threshold(): void
    {
        $result = $this->makeCheck(['async' => 0, 'failed' => 1], failedThreshold: 0)->execute();

        self::assertSame(HealthStatus::WARN, $result->status);
        self::assertStringContainsString('Dead-letter', (string) $result->error);
    }

    #[Test]
    public function it_fails_when_a_transport_is_unreachable(): void
    {
        $result = $this->makeCheck(['async' => new \RuntimeException('Connection refused'), 'failed' => 0])->execute();

        self::assertSame(HealthStatus::FAIL, $result->status);
        self::assertStringContainsString('unreachable', (string) $result->error);
        self::assertStringContainsString('Connection refused', (string) $result->error);
    }

    #[Test]
    public function it_includes_non_negative_duration_ms(): void
    {
        $result = $this->makeCheck(['async' => 0, 'failed' => 0])->execute();

        self::assertGreaterThanOrEqual(0, $result->durationMs);
    }
}
