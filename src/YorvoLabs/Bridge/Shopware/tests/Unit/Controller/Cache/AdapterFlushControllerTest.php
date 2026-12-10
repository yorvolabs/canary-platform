<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Controller\Cache;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Cache\CacheClearer;
use Symfony\Component\HttpFoundation\Request;
use YorvoLabs\Canary\Auth\TokenScope;
use YorvoLabs\Canary\Bridge\Shopware\Controller\Cache\AdapterFlushController;
use YorvoLabs\Canary\Response\ResponseFactory;

final class AdapterFlushControllerTest extends TestCase
{
    private ResponseFactory $responseFactory;
    private int $opcacheResets = 0;

    protected function setUp(): void
    {
        $this->responseFactory = new ResponseFactory();
        $this->opcacheResets = 0;
    }

    private function makeRequest(string $confirm, ?TokenScope $scope): Request
    {
        $request = Request::create('/canary/cache/adapters?confirm=' . $confirm, 'POST');
        $request->attributes->set('_canary_scope', $scope);

        return $request;
    }

    private function controller(CacheClearer $clearer, bool|null $opcacheResult = true): AdapterFlushController
    {
        return new AdapterFlushController($this->responseFactory, $clearer, function () use ($opcacheResult): bool|null {
            ++$this->opcacheResets;

            return $opcacheResult;
        });
    }

    /** @return array<string, mixed> */
    private function body(\Symfony\Component\HttpFoundation\Response $response): array
    {
        return json_decode((string) $response->getContent(), true);
    }

    #[Test]
    public function flush_clears_shopware_caches_then_opcache(): void
    {
        $clearer = $this->createMock(CacheClearer::class);
        $clearer->expects(self::once())->method('clear');

        $response = $this->controller($clearer)($this->makeRequest('true', TokenScope::ADMIN));

        self::assertSame(200, $response->getStatusCode());
        $body = $this->body($response);
        self::assertTrue($body['ok']);
        self::assertTrue($body['data']['flushed']);
        self::assertSame(['shopware' => true, 'opcache' => true], $body['data']['cleared']);
        self::assertSame(1, $this->opcacheResets);
    }

    #[Test]
    public function flush_reports_opcache_null_when_opcache_is_not_available(): void
    {
        $response = $this->controller($this->createStub(CacheClearer::class), null)($this->makeRequest('true', TokenScope::ADMIN));

        self::assertSame(200, $response->getStatusCode());
        self::assertNull($this->body($response)['data']['cleared']['opcache']);
    }

    #[Test]
    public function flush_returns_503_without_server_paths_and_skips_opcache_when_shopware_fails(): void
    {
        $clearer = $this->createStub(CacheClearer::class);
        $clearer->method('clear')->willThrowException(new \RuntimeException('Cache directory /var/www/html/var/cache/prod_h1 is not writable'));

        $response = $this->controller($clearer)($this->makeRequest('true', TokenScope::ADMIN));

        self::assertSame(503, $response->getStatusCode());
        self::assertStringNotContainsString('/var/www', (string) $response->getContent());
        self::assertSame(0, $this->opcacheResets);
    }

    #[Test]
    public function flush_returns_403_with_non_admin_scope(): void
    {
        $clearer = $this->createMock(CacheClearer::class);
        $clearer->expects(self::never())->method('clear');

        $response = $this->controller($clearer)($this->makeRequest('true', TokenScope::CACHE));

        self::assertSame(403, $response->getStatusCode());
        self::assertFalse($this->body($response)['ok']);
        self::assertSame(0, $this->opcacheResets);
    }

    #[Test]
    public function flush_returns_403_with_no_scope(): void
    {
        $clearer = $this->createMock(CacheClearer::class);
        $clearer->expects(self::never())->method('clear');

        $response = $this->controller($clearer)($this->makeRequest('true', null));

        self::assertSame(403, $response->getStatusCode());
    }

    #[Test]
    public function flush_returns_400_when_confirm_is_missing(): void
    {
        $clearer = $this->createMock(CacheClearer::class);
        $clearer->expects(self::never())->method('clear');

        $response = $this->controller($clearer)($this->makeRequest('', TokenScope::ADMIN));

        self::assertSame(400, $response->getStatusCode());
        self::assertFalse($this->body($response)['ok']);
    }

    #[Test]
    public function flush_returns_400_when_confirm_is_not_true(): void
    {
        $clearer = $this->createMock(CacheClearer::class);
        $clearer->expects(self::never())->method('clear');

        $response = $this->controller($clearer)($this->makeRequest('yes', TokenScope::ADMIN));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(0, $this->opcacheResets);
    }
}
