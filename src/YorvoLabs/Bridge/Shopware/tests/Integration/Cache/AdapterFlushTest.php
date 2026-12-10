<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Tests\Integration\Cache;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * POST /canary/cache/adapters?confirm=true — full flush through Shopware's
 * CacheClearer, then OPcache. Checks the DI wiring against a real Shopware.
 */
final class AdapterFlushTest extends TestCase
{
    use KernelTestBehaviour;

    private function handle(string $envToken, string $query): Response
    {
        $token = (string) getenv($envToken);
        if ($token === '') {
            $this->markTestSkipped($envToken . ' not configured');
        }

        $request = Request::create('http://example.com/canary/cache/adapters' . $query, 'POST');
        $request->headers->set('Authorization', 'Bearer ' . $token);

        return $this->getKernel()->handle($request, HttpKernelInterface::MAIN_REQUEST, false);
    }

    public function testAdminTokenFlushesShopwareCaches(): void
    {
        $response = $this->handle('CANARY_TOKEN_ADMIN', '?confirm=true');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $body = json_decode((string) $response->getContent(), true);
        self::assertTrue($body['data']['flushed']);
        self::assertTrue($body['data']['cleared']['shopware']);
        self::assertArrayHasKey('opcache', $body['data']['cleared']);
    }

    public function testCacheTokenIsRefused(): void
    {
        self::assertSame(403, $this->handle('CANARY_TOKEN_CACHE', '?confirm=true')->getStatusCode());
    }

    public function testMissingConfirmIsRefused(): void
    {
        self::assertSame(400, $this->handle('CANARY_TOKEN_ADMIN', '')->getStatusCode());
    }
}
