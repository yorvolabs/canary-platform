<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Controller\Deploy;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use YorvoLabs\Canary\Bridge\Shopware\Controller\Deploy\MaintenanceController;
use YorvoLabs\Canary\Bridge\Shopware\Maintenance\SalesChannelMaintenance;
use YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Maintenance\InMemorySalesChannelRepository;
use YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Maintenance\InMemorySystemConfigTrait;
use YorvoLabs\Canary\Response\ResponseFactory;

final class MaintenanceControllerTest extends TestCase
{
    use InMemorySystemConfigTrait;

    private const STOREFRONT = '0190a1b2c3d4e5f60718293a4b5c6d7e';

    private InMemorySalesChannelRepository $repository;

    /** @var array<string, mixed> */
    private array $config = [];

    private MaintenanceController $controller;

    protected function setUp(): void
    {
        $this->repository = new InMemorySalesChannelRepository();
        $this->repository->add(self::STOREFRONT, 'Storefront');

        $this->config     = [];
        $maintenance      = new SalesChannelMaintenance($this->repository, $this->inMemorySystemConfig($this->config));
        $this->controller = new MaintenanceController(new ResponseFactory(), $maintenance);
    }

    #[Test]
    public function status_returns_disabled_by_default(): void
    {
        $body = $this->decode($this->controller->status(Request::create('/canary/deploy/maintenance', 'GET')));

        self::assertTrue($body['ok']);
        self::assertFalse($body['data']['enabled']);
        self::assertNull($body['data']['reason']);
        self::assertSame(
            [['id' => self::STOREFRONT, 'name' => 'Storefront', 'active' => true, 'maintenance' => false, 'managed' => false]],
            $body['data']['sales_channels'],
        );
    }

    #[Test]
    public function enable_puts_the_sales_channel_into_maintenance(): void
    {
        $response = $this->controller->enable($this->put(['reason' => 'Release v3']));

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decode($response);
        self::assertTrue($body['data']['enabled']);
        self::assertSame('Release v3', $body['data']['reason']);
        self::assertTrue($this->repository->channels[self::STOREFRONT]->isMaintenance());
    }

    #[Test]
    public function enable_accepts_an_empty_body(): void
    {
        $response = $this->controller->enable(Request::create('/canary/deploy/maintenance', 'PUT'));

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decode($response);
        self::assertTrue($body['data']['enabled']);
        self::assertNull($body['data']['reason']);
    }

    #[Test]
    public function enable_passes_ids_and_allowlist(): void
    {
        $response = $this->controller->enable($this->put([
            'sales_channel_ids' => [strtoupper(self::STOREFRONT)],
            'ip_allowlist'      => ['203.0.113.0/24', '2001:db8::/32', '192.0.2.1'],
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['203.0.113.0/24', '2001:db8::/32', '192.0.2.1'],
            $this->repository->channels[self::STOREFRONT]->getMaintenanceIpAllowlist(),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidBodies(): iterable
    {
        yield 'not JSON'                 => ['reason: x'];
        yield 'JSON list'                => ['["x"]'];
        yield 'reason not a string'      => ['{"reason": 5}'];
        yield 'ids not a list'           => ['{"sales_channel_ids": "0190a1b2c3d4e5f60718293a4b5c6d7e"}'];
        yield 'ids empty'                => ['{"sales_channel_ids": []}'];
        yield 'id not hex'               => ['{"sales_channel_ids": ["storefront"]}'];
        yield 'unknown id'               => ['{"sales_channel_ids": ["ffffffffffffffffffffffffffffffff"]}'];
        yield 'allowlist not a list'     => ['{"ip_allowlist": "203.0.113.1"}'];
        yield 'allowlist host name'      => ['{"ip_allowlist": ["example.com"]}'];
        yield 'allowlist prefix too big' => ['{"ip_allowlist": ["203.0.113.0/33"]}'];
    }

    #[Test]
    #[DataProvider('invalidBodies')]
    public function enable_rejects_invalid_bodies_without_changes(string $content): void
    {
        $request  = Request::create('/canary/deploy/maintenance', 'PUT', content: $content);
        $response = $this->controller->enable($request);

        self::assertSame(400, $response->getStatusCode());
        self::assertFalse($this->repository->channels[self::STOREFRONT]->isMaintenance());
        self::assertSame([], $this->config);
    }

    #[Test]
    public function disable_takes_the_sales_channel_out_of_maintenance(): void
    {
        $this->controller->enable($this->put(['reason' => 'old reason']));

        $response = $this->controller->disable(Request::create('/canary/deploy/maintenance', 'DELETE'));

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decode($response);
        self::assertFalse($body['data']['enabled']);
        self::assertNull($body['data']['reason']);
        self::assertFalse($this->repository->channels[self::STOREFRONT]->isMaintenance());
    }

    /**
     * @param array<string, mixed> $body
     */
    private function put(array $body): Request
    {
        $request = Request::create('/canary/deploy/maintenance', 'PUT', content: (string) json_encode($body));
        $request->headers->set('Content-Type', 'application/json');

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(JsonResponse $response): array
    {
        $body = json_decode((string) $response->getContent(), true);
        self::assertIsArray($body);

        return $body;
    }
}
