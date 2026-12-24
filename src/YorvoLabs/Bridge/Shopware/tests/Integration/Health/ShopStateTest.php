<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Tests\Integration\Health;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The scheduled_tasks check and the order and newsletter metrics against
 * Shopware's real tables. Everything is rolled back.
 */
final class ShopStateTest extends TestCase
{
    use KernelTestBehaviour;

    protected function setUp(): void
    {
        $this->connection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->connection()->rollBack();
    }

    public function testScheduledTasksWarnWhenLateOrFailedAndKeepReadinessAt200(): void
    {
        $this->connection()->executeStatement("UPDATE scheduled_task SET status = 'scheduled', next_execution_time = UTC_TIMESTAMP()");
        self::assertSame('pass', $this->scheduledTasks()['status']);

        $names = $this->connection()->fetchFirstColumn('SELECT name FROM scheduled_task ORDER BY name LIMIT 5');
        self::assertCount(5, $names);

        // Late, but not expected to run or already running: ignored.
        foreach (['running', 'skipped', 'inactive'] as $i => $status) {
            $this->setTask($names[$i], $status, 600);
        }
        $this->setTask($names[3], 'scheduled', 100);
        self::assertSame('pass', $this->scheduledTasks()['status']);

        $this->setTask($names[3], 'queued', 130);
        $check = $this->scheduledTasks();
        self::assertSame('warn', $check['status']);
        self::assertSame([$names[3]], $check['detail']['overdue_tasks']);

        $this->setTask($names[3], 'scheduled', 0);
        $this->setTask($names[4], 'failed', 0);
        $check = $this->scheduledTasks();
        self::assertSame('warn', $check['status']);
        self::assertSame([$names[4]], $check['detail']['failed_tasks']);
    }

    public function testRevenueIsConvertedToTheDefaultCurrency(): void
    {
        $before = $this->metrics();
        $this->insertOrder(100.0, 1.0, Defaults::LIVE_VERSION);
        $this->insertOrder(100.0, 2.0, Defaults::LIVE_VERSION);
        $this->insertOrder(500.0, 1.0, Uuid::randomHex());
        $after = $this->metrics();

        self::assertSame(2, $after['shop_orders_count'] - $before['shop_orders_count']);
        self::assertEqualsWithDelta(150.0, $after['shop_revenue_total'] - $before['shop_revenue_total'], 0.001);
    }

    public function testNewsletterCountsConfirmedSignUps(): void
    {
        $before = $this->metrics()['shop_newsletter_subscribers'];
        $this->insertRecipient('direct', '-1 hour', null);
        $this->insertRecipient('optIn', '-3 days', '-1 hour');
        $this->insertRecipient('optIn', '-3 days', '-2 days');
        $this->insertRecipient('notSet', '-1 hour', null);
        $this->insertRecipient('optOut', '-1 hour', '-1 hour');

        self::assertSame(2, $this->metrics()['shop_newsletter_subscribers'] - $before);
    }

    private function setTask(string $name, string $status, int $minutesLate): void
    {
        $this->connection()->executeStatement(
            'UPDATE scheduled_task SET status = ?, next_execution_time = ? WHERE name = ?',
            [$status, self::utc("-{$minutesLate} minutes"), $name],
        );
    }

    private function insertOrder(float $total, float $factor, string $version): void
    {
        $this->insertWithoutRelations('`order`', [
            'id'              => Uuid::randomBytes(),
            'version_id'      => Uuid::fromHexToBytes($version),
            'order_number'    => Uuid::randomHex(),
            'currency_factor' => $factor,
            'price'           => json_encode([
                'netPrice' => $total, 'totalPrice' => $total, 'positionPrice' => $total, 'rawTotal' => $total,
                'taxStatus' => 'gross', 'calculatedTaxes' => [], 'taxRules' => [],
            ], JSON_THROW_ON_ERROR),
            'shipping_costs'  => json_encode(['unitPrice' => 0, 'totalPrice' => 0, 'quantity' => 1], JSON_THROW_ON_ERROR),
            'order_date_time' => self::utc('now'),
            'created_at'      => self::utc('now'),
        ]);
    }

    private function insertRecipient(string $status, string $createdAt, ?string $confirmedAt): void
    {
        $this->insertWithoutRelations('newsletter_recipient', [
            'id'           => Uuid::randomBytes(),
            'email'        => Uuid::randomHex() . '@example.com',
            'status'       => $status,
            'hash'         => Uuid::randomHex(),
            'created_at'   => self::utc($createdAt),
            'confirmed_at' => $confirmedAt === null ? null : self::utc($confirmedAt),
        ]);
    }

    /**
     * Only the columns the metrics read matter, so relations are left empty.
     *
     * @param array<string, mixed> $row
     */
    private function insertWithoutRelations(string $table, array $row): void
    {
        $connection = $this->connection();
        $mode       = $connection->fetchOne('SELECT @@SESSION.sql_mode');
        $connection->executeStatement("SET SESSION sql_mode = '', SESSION foreign_key_checks = 0");

        try {
            $connection->insert($table, $row);
        } finally {
            $connection->executeStatement('SET SESSION sql_mode = ?, SESSION foreign_key_checks = 1', [$mode]);
        }
    }

    /** @return array<string, mixed> */
    private function scheduledTasks(): array
    {
        $body = $this->request('/canary/health/ready');

        foreach ($body['checks'] as $check) {
            if ($check['name'] === 'scheduled_tasks') {
                return $check;
            }
        }

        self::fail('scheduled_tasks check missing');
    }

    /** @return array<string, int|float> */
    private function metrics(): array
    {
        return $this->request('/canary/health/metrics')['data']['metrics'];
    }

    /** @return array<string, mixed> */
    private function request(string $path): array
    {
        $token = (string) getenv('CANARY_TOKEN_MONITORING');
        if ($token === '') {
            $this->markTestSkipped('CANARY_TOKEN_MONITORING not configured');
        }

        $request = Request::create($path, 'GET');
        $request->headers->set('Authorization', 'Bearer ' . $token);
        $response = $this->getKernel()->handle($request, HttpKernelInterface::MAIN_REQUEST, false);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function connection(): Connection
    {
        $service = $this->getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $service);

        return $service;
    }

    private static function utc(string $time): string
    {
        return (new \DateTimeImmutable($time, new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
}
