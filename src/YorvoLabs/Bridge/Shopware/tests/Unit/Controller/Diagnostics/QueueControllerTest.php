<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Controller\Diagnostics;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use YorvoLabs\Canary\Bridge\Shopware\Controller\Diagnostics\QueueController;
use YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Queue\FakeTransports;
use YorvoLabs\Canary\Response\ResponseFactory;

final class QueueControllerTest extends TestCase
{
    private function makeController(Connection $connection): QueueController
    {
        return new QueueController(new ResponseFactory(), $connection, FakeTransports::stats(['async' => 4, 'failed' => 1]));
    }

    /** @return array<string, mixed> */
    private function invoke(Connection $connection): array
    {
        $response = ($this->makeController($connection))(Request::create('/canary/diag/queue', 'GET'));
        return json_decode((string) $response->getContent(), true)['data'];
    }

    #[Test]
    public function it_returns_200_with_queues_failed_and_workers_sections(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn([]);
        $connection->method('fetchAssociative')->willReturn(['cnt' => 0, 'oldest' => null]);

        $response = ($this->makeController($connection))(Request::create('/canary/diag/queue', 'GET'));

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true)['data'];

        self::assertArrayHasKey('queues', $body);
        self::assertArrayHasKey('failed', $body);
        self::assertArrayHasKey('workers', $body);
    }

    #[Test]
    public function it_returns_queue_depth_and_oldest_age(): void
    {
        $connection = $this->createMock(Connection::class);

        $connection->method('fetchFirstColumn')->willReturn(['async']);

        $connection->method('fetchAssociative')->willReturnCallback(
            static function (string $sql, array $params = []) {
                if (isset($params[0]) && $params[0] === 'async') {
                    return ['depth' => 3, 'oldest' => date('Y-m-d H:i:s', time() - 30)];
                }
                // failed
                return ['cnt' => 0, 'oldest' => null];
            },
        );

        $data = $this->invoke($connection);

        self::assertCount(1, $data['queues']);
        self::assertSame('async', $data['queues'][0]['name']);
        self::assertSame(3, $data['queues'][0]['depth']);
        self::assertIsInt($data['queues'][0]['oldest_age_seconds']);
    }

    #[Test]
    public function it_returns_failed_count_and_oldest_timestamp(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn([]);
        $connection->method('fetchAssociative')->willReturn([
            'cnt'    => 1,
            'oldest' => '2026-04-25 09:15:00',
        ]);

        $data = $this->invoke($connection);

        self::assertSame(1, $data['failed']['count']);
        self::assertNotNull($data['failed']['oldest_failed_at']);
        self::assertArrayNotHasKey('error', $data['failed']);
    }

    #[Test]
    public function it_counts_failed_messages_through_messenger_when_the_table_is_empty(): void
    {
        // Redis or AMQP: Shopware still creates messenger_messages, but it stays empty.
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn([]);
        $connection->method('fetchAssociative')->willReturn(['cnt' => 0, 'oldest' => null]);

        $controller = new QueueController(new ResponseFactory(), $connection, FakeTransports::stats(['async' => 0, 'failed' => 5]));
        $data = json_decode((string) $controller(Request::create('/canary/diag/queue'))->getContent(), true)['data'];

        self::assertSame(5, $data['failed']['count']);
        self::assertNull($data['failed']['oldest_failed_at']);
    }

    #[Test]
    public function it_keeps_the_messenger_failed_count_when_the_table_cannot_be_read(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willThrowException(new \RuntimeException('no table'));
        $connection->method('fetchAssociative')->willThrowException(new \RuntimeException('no table'));

        $data = $this->invoke($connection);

        self::assertSame([], $data['queues']);
        self::assertSame(1, $data['failed']['count']);
        self::assertNull($data['failed']['oldest_failed_at']);
        self::assertArrayNotHasKey('error', $data['failed']);
    }

    #[Test]
    public function it_reports_an_unknown_failed_count_as_null_with_an_error_not_zero(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willThrowException(new \RuntimeException('no table'));
        $connection->method('fetchAssociative')->willThrowException(new \RuntimeException('no table'));

        $controller = new QueueController(
            new ResponseFactory(),
            $connection,
            FakeTransports::stats(['async' => 0, 'failed' => new \RuntimeException('Connection refused')]),
        );
        $data = json_decode((string) $controller(Request::create('/canary/diag/queue'))->getContent(), true)['data'];

        self::assertNull($data['failed']['count']);
        self::assertSame('no table', $data['failed']['error']);
        self::assertStringContainsString('Connection refused', $data['transports']['error']);
    }

    #[Test]
    public function it_falls_back_to_the_table_count_without_queue_statistics(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn([]);
        $connection->method('fetchAssociative')->willReturn(['cnt' => 2, 'oldest' => '2026-04-25 09:15:00']);

        $controller = new QueueController(new ResponseFactory(), $connection);
        $data = json_decode((string) $controller(Request::create('/canary/diag/queue'))->getContent(), true)['data'];

        self::assertSame(2, $data['failed']['count']);
        self::assertSame('Queue statistics are not available', $data['transports']['error']);
    }

    #[Test]
    public function it_reports_an_unreadable_queue_depth_as_null_with_an_error(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn(['async']);
        $connection->method('fetchAssociative')->willReturnCallback(
            static function (string $sql, array $params = []) {
                if (isset($params[0]) && $params[0] === 'async') {
                    throw new \RuntimeException('lock wait timeout');
                }

                return ['cnt' => 0, 'oldest' => null];
            },
        );

        $data = $this->invoke($connection);

        self::assertNull($data['queues'][0]['depth']);
        self::assertNull($data['queues'][0]['oldest_age_seconds']);
        self::assertSame('lock wait timeout', $data['queues'][0]['error']);
    }

    #[Test]
    public function it_includes_worker_detection_result(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn([]);
        $connection->method('fetchAssociative')->willReturn(['cnt' => 0, 'oldest' => null]);

        $data = $this->invoke($connection);

        self::assertArrayHasKey('detected', $data['workers']);
        self::assertIsBool($data['workers']['detected']);
        self::assertArrayHasKey('note', $data['workers']);
    }

    #[Test]
    public function it_reports_the_count_of_every_transport(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn([]);
        $connection->method('fetchAssociative')->willReturn(false);

        $data = $this->invoke($connection);

        self::assertSame(
            ['pending' => 4, 'failed' => 1, 'failure_transport' => 'failed', 'counts' => ['async' => 4, 'failed' => 1]],
            $data['transports'],
        );
    }

    #[Test]
    public function it_reports_an_unreadable_transport_as_an_error(): void
    {
        $controller = new QueueController(
            new ResponseFactory(),
            $this->createStub(Connection::class),
            FakeTransports::stats(['async' => new \RuntimeException('Connection refused'), 'failed' => 0]),
        );

        $body = json_decode((string) $controller(Request::create('/canary/diag/queue'))->getContent(), true);

        self::assertStringContainsString('Connection refused', $body['data']['transports']['error']);
    }
}
