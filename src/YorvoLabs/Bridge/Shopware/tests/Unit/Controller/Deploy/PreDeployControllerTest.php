<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Controller\Deploy;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use YorvoLabs\Canary\Bridge\Shopware\Controller\Deploy\PreDeployController;
use YorvoLabs\Canary\Bridge\Shopware\Maintenance\SalesChannelMaintenance;
use YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Maintenance\InMemorySalesChannelRepository;
use YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Maintenance\InMemorySystemConfigTrait;
use YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Queue\FakeTransports;
use YorvoLabs\Canary\Configuration\Options;
use YorvoLabs\Canary\Deploy\DeployHookRunner;
use YorvoLabs\Canary\Response\ResponseFactory;

final class PreDeployControllerTest extends TestCase
{
    use InMemorySystemConfigTrait;

    private const STOREFRONT = '0190a1b2c3d4e5f60718293a4b5c6d7e';

    /** @var array<string, mixed> */
    private array $config = [];

    private ResponseFactory $responseFactory;

    protected function setUp(): void
    {
        $this->responseFactory = new ResponseFactory();
    }

    private function makeController(
        bool $maintenanceEnabled = false,
        int $queueDepth = 0,
        int $failedCount = 0,
        \Throwable|null $queueError = null,
    ): PreDeployController {
        $salesChannels = new InMemorySalesChannelRepository();
        $salesChannels->add(self::STOREFRONT, 'Storefront', maintenance: $maintenanceEnabled);
        $maintenance = new SalesChannelMaintenance($salesChannels, $this->inMemorySystemConfig($this->config));

        $queueStats = FakeTransports::stats(['async' => $queueError ?? $queueDepth, 'failed' => $failedCount]);

        $options = Options::fromArray([]);

        return new PreDeployController($this->responseFactory, $maintenance, $queueStats, $options, new DeployHookRunner());
    }

    #[Test]
    public function it_returns_pass_when_all_conditions_are_met(): void
    {
        $response = ($this->makeController())(Request::create('/canary/deploy/pre', 'GET'));

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        self::assertTrue($body['ok']);
        self::assertTrue($body['data']['pass']);
        self::assertCount(3, $body['data']['checks']);
    }

    #[Test]
    public function it_fails_when_maintenance_is_already_active(): void
    {
        $response = ($this->makeController(maintenanceEnabled: true))(Request::create('/canary/deploy/pre', 'GET'));

        $body = json_decode((string) $response->getContent(), true);
        self::assertFalse($body['data']['pass']);

        $check = $this->findCheck($body['data']['checks'], 'maintenance_not_active');
        self::assertFalse($check['pass']);
        self::assertTrue($check['detail']['maintenance_enabled']);
        self::assertSame([self::STOREFRONT], $check['detail']['sales_channel_ids']);
    }

    #[Test]
    public function it_fails_when_the_maintenance_state_cannot_be_read(): void
    {
        $maintenance = $this->createStub(SalesChannelMaintenance::class);
        $maintenance->method('activeChannelsInMaintenance')->willThrowException(new \RuntimeException('DB down'));

        $controller = new PreDeployController(
            $this->responseFactory,
            $maintenance,
            FakeTransports::stats(['async' => 0, 'failed' => 0]),
            Options::fromArray([]),
            new DeployHookRunner(),
        );

        $body  = json_decode((string) $controller(Request::create('/canary/deploy/pre', 'GET'))->getContent(), true);
        $check = $this->findCheck($body['data']['checks'], 'maintenance_not_active');
        self::assertFalse($body['data']['pass']);
        self::assertFalse($check['pass']);
        self::assertStringContainsString('DB down', $check['detail']['error']);
    }

    #[Test]
    public function it_fails_when_queue_depth_exceeds_threshold(): void
    {
        // Default threshold is 100; send 101 pending messages.
        $response = ($this->makeController(queueDepth: 101))(Request::create('/canary/deploy/pre', 'GET'));

        $body  = json_decode((string) $response->getContent(), true);
        $check = $this->findCheck($body['data']['checks'], 'queue_depth');
        self::assertFalse($check['pass']);
        self::assertSame(101, $check['detail']['depth']);
        self::assertSame(100, $check['detail']['threshold']);
    }

    #[Test]
    public function it_fails_when_failed_messages_exceed_threshold(): void
    {
        // Default threshold is 0; any failed message fails the check.
        $response = ($this->makeController(failedCount: 1))(Request::create('/canary/deploy/pre', 'GET'));

        $body  = json_decode((string) $response->getContent(), true);
        $check = $this->findCheck($body['data']['checks'], 'failed_messages');
        self::assertFalse($check['pass']);
        self::assertSame(1, $check['detail']['count']);
    }

    #[Test]
    public function both_queue_checks_fail_when_a_transport_cannot_be_read(): void
    {
        $controller = $this->makeController(queueError: new \RuntimeException('Connection refused'));

        $body = json_decode((string) $controller(Request::create('/canary/deploy/pre', 'GET'))->getContent(), true);

        self::assertFalse($body['data']['pass']);
        foreach (['queue_depth', 'failed_messages'] as $name) {
            $check = $this->findCheck($body['data']['checks'], $name);
            self::assertFalse($check['pass'], $name);
            self::assertStringContainsString('Connection refused', $check['detail']['error']);
        }
    }

    #[Test]
    public function it_reports_all_checks_in_response(): void
    {
        $body = json_decode((string) ($this->makeController())(Request::create('/canary/deploy/pre', 'GET'))->getContent(), true);

        $names = array_column($body['data']['checks'], 'name');
        self::assertContains('maintenance_not_active', $names);
        self::assertContains('queue_depth', $names);
        self::assertContains('failed_messages', $names);
    }

    /** @param list<array<string, mixed>> $checks */
    private function findCheck(array $checks, string $name): mixed
    {
        foreach ($checks as $check) {
            if ($check['name'] === $name) {
                return $check;
            }
        }
        self::fail("Check '{$name}' not found in response");
    }
}
