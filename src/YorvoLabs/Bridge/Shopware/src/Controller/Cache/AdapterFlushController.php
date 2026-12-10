<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Controller\Cache;

use Shopware\Core\Framework\Adapter\Cache\CacheClearer;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use YorvoLabs\Canary\Auth\TokenScope;
use YorvoLabs\Canary\Response\ResponseFactory;

/**
 * POST {prefix}/cache/adapters?confirm=true
 *
 * Full cache flush, in this order:
 *   1. shopware — Shopware's own CacheClearer::clear(), the same as the admin's
 *      "Clear caches" and `bin/console cache:clear`: every cache pool (object,
 *      HTTP, ...), the reverse proxy if one is configured, and the cache
 *      directory.
 *   2. opcache  — opcache_reset() for the PHP-FPM pool that serves the request.
 *
 * Requires the ADMIN scope (checked here: RequestGuardSubscriber only enforces
 * CACHE for {prefix}/cache/) and ?confirm=true. If step 1 fails, step 2 is
 * skipped and the response is 503.
 */
#[Route(
    '/cache/adapters',
    name: 'canary.cache.adapters.flush',
    defaults: ['_routeScope' => ['api'], 'auth_required' => false],
    methods: ['POST']
)]
final class AdapterFlushController
{
    /** @var \Closure(): (bool|null) */
    private readonly \Closure $opcacheReset;

    /**
     * @param (\Closure(): (bool|null))|null $opcacheReset Resets OPcache; returns null when OPcache is not available. Tests replace it.
     */
    public function __construct(
        private readonly ResponseFactory $responseFactory,
        private readonly CacheClearer $cacheClearer,
        \Closure|null $opcacheReset = null,
    ) {
        $this->opcacheReset = $opcacheReset ?? static fn(): bool|null => function_exists('opcache_reset') ? opcache_reset() : null;
    }

    public function __invoke(Request $request): JsonResponse
    {
        $requestId = $request->attributes->getString('_canary_request_id') ?: null;

        $scope = $request->attributes->get('_canary_scope');
        if ($scope !== TokenScope::ADMIN) {
            return $this->responseFactory->forbidden('ADMIN scope required for adapter flush', $requestId);
        }

        if ($request->query->get('confirm') !== 'true') {
            return $this->responseFactory->badRequest(
                'Pass ?confirm=true to proceed with adapter flush',
                $requestId,
            );
        }

        try {
            $this->cacheClearer->clear();
        } catch (\Throwable) {
            // The exception can name server paths: keep it out of the response.
            return $this->responseFactory->serviceUnavailable('Shopware cache could not be cleared', $requestId);
        }

        return $this->responseFactory->ok([
            'flushed' => true,
            'cleared' => [
                'shopware' => true,
                'opcache'  => ($this->opcacheReset)(),
            ],
        ], $requestId);
    }
}
