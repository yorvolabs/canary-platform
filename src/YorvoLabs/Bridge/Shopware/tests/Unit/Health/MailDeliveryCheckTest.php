<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Health;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use YorvoLabs\Canary\Bridge\Shopware\Health\MailDeliveryCheck;
use YorvoLabs\Canary\Bridge\Shopware\Mail\MailStateStore;
use YorvoLabs\Canary\Configuration\Options;
use YorvoLabs\Canary\Health\HealthCheckResult;
use YorvoLabs\Canary\Health\HealthStatus;

final class MailDeliveryCheckTest extends TestCase
{
    private function check(int|null $failures, string $threshold = ''): HealthCheckResult
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAssociative')->willReturn($failures === null ? false : [
            'last_success_at'        => '2026-12-24 07:00:00',
            'last_failure_at'        => '2026-12-24 07:56:00',
            'failures_since_success' => $failures,
            'last_error'             => $failures > 0 ? 'TransportException: Permission denied' : null,
        ]);

        return (new MailDeliveryCheck(
            new MailStateStore($connection),
            Options::fromArray(['CANARY_MAIL_FAILURE_THRESHOLD' => $threshold]),
        ))->execute();
    }

    #[Test]
    public function it_passes_and_says_so_when_no_mail_was_recorded(): void
    {
        $result = $this->check(null);

        self::assertSame('mail_delivery', $result->name);
        self::assertSame(HealthStatus::PASS, $result->status);
        self::assertSame(['no_mail_recorded' => true], $result->detail);
    }

    /** @return iterable<string, array{int, string, HealthStatus}> */
    public static function failures(): iterable
    {
        yield 'none' => [0, '', HealthStatus::PASS];
        yield 'below the default threshold' => [1, '', HealthStatus::PASS];
        yield 'at the default threshold' => [2, '', HealthStatus::WARN];
        yield 'at threshold 1' => [1, '1', HealthStatus::WARN];
        yield 'never fail' => [100_000, '1', HealthStatus::WARN];
    }

    #[Test]
    #[DataProvider('failures')]
    public function it_warns_from_the_threshold_on(int $failures, string $threshold, HealthStatus $expected): void
    {
        self::assertSame($expected, $this->check($failures, $threshold)->status);
    }

    #[Test]
    public function it_reports_times_and_the_last_error(): void
    {
        $detail = $this->check(1)->detail;

        self::assertSame('2026-12-24T07:00:00+00:00', $detail['last_success_at']);
        self::assertSame('2026-12-24T07:56:00+00:00', $detail['last_failure_at']);
        self::assertSame(1, $detail['failures_since_success']);
        self::assertSame('TransportException: Permission denied', $detail['last_error']);
        self::assertArrayNotHasKey('last_error', $this->check(0)->detail);
    }

    #[Test]
    public function it_warns_when_the_results_cannot_be_read(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAssociative')->willThrowException(new \RuntimeException('gone away'));

        $result = (new MailDeliveryCheck(new MailStateStore($connection), Options::fromArray([])))->execute();

        self::assertSame(HealthStatus::WARN, $result->status);
        self::assertStringContainsString('gone away', (string) $result->error);
    }
}
