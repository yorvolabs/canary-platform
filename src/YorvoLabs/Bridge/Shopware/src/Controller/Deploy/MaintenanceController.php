<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Controller\Deploy;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use YorvoLabs\Canary\Bridge\Shopware\Maintenance\SalesChannelMaintenance;
use YorvoLabs\Canary\Bridge\Shopware\Maintenance\UnknownSalesChannelException;
use YorvoLabs\Canary\Response\ResponseFactory;

/**
 * Maintenance mode toggle and status endpoints.
 *
 * GET    {prefix}/deploy/maintenance  → current state, per sales channel
 * PUT    {prefix}/deploy/maintenance  → enable (optional JSON body:
 *                                      {"reason": "...", "sales_channel_ids": [...], "ip_allowlist": [...]})
 * DELETE {prefix}/deploy/maintenance  → disable the sales channels Canary enabled
 *
 * Maintenance is Shopware's own per-sales-channel flag; see SalesChannelMaintenance.
 *
 * All three methods require DEPLOY scope token.
 */
final class MaintenanceController
{
    public function __construct(
        private readonly ResponseFactory $responseFactory,
        private readonly SalesChannelMaintenance $maintenance,
    ) {}

    #[Route(
        '/deploy/maintenance',
        name: 'canary.deploy.maintenance.status',
        methods: ['GET'],
        defaults: ['_routeScope' => ['api'], 'auth_required' => false]
    )]
    public function status(Request $request): JsonResponse
    {
        $requestId = $request->attributes->getString('_canary_request_id') ?: null;

        return $this->responseFactory->ok($this->maintenance->status(), $requestId);
    }

    #[Route(
        '/deploy/maintenance',
        name: 'canary.deploy.maintenance.enable',
        methods: ['PUT'],
        defaults: ['_routeScope' => ['api'], 'auth_required' => false]
    )]
    public function enable(Request $request): JsonResponse
    {
        $requestId = $request->attributes->getString('_canary_request_id') ?: null;

        $content = trim((string) $request->getContent());
        $body    = $content === '' ? [] : json_decode($content, true);
        if (!is_array($body) || ($body !== [] && array_is_list($body))) {
            return $this->responseFactory->badRequest('Request body must be a JSON object', $requestId);
        }

        $reason = $body['reason'] ?? null;
        if ($reason !== null && !is_string($reason)) {
            return $this->responseFactory->badRequest('"reason" must be a string', $requestId);
        }
        $reason = $reason !== null && trim($reason) !== '' ? $reason : null;

        $ids = null;
        if (array_key_exists('sales_channel_ids', $body) && $body['sales_channel_ids'] !== null) {
            $ids = $this->idList($body['sales_channel_ids']);
            if ($ids === null) {
                return $this->responseFactory->badRequest('"sales_channel_ids" must be a non-empty list of sales channel IDs (32 hex characters)', $requestId);
            }
        }

        $allowlist = null;
        if (array_key_exists('ip_allowlist', $body) && $body['ip_allowlist'] !== null) {
            $allowlist = $this->ipList($body['ip_allowlist']);
            if ($allowlist === null) {
                return $this->responseFactory->badRequest('"ip_allowlist" must be a list of IP addresses or CIDR ranges', $requestId);
            }
        }

        try {
            $this->maintenance->enable($ids, $allowlist, $reason);
        } catch (UnknownSalesChannelException $e) {
            return $this->responseFactory->badRequest($e->getMessage(), $requestId);
        }

        return $this->responseFactory->ok($this->maintenance->status(), $requestId);
    }

    #[Route(
        '/deploy/maintenance',
        name: 'canary.deploy.maintenance.disable',
        methods: ['DELETE'],
        defaults: ['_routeScope' => ['api'], 'auth_required' => false]
    )]
    public function disable(Request $request): JsonResponse
    {
        $requestId = $request->attributes->getString('_canary_request_id') ?: null;

        $this->maintenance->disable();

        return $this->responseFactory->ok($this->maintenance->status(), $requestId);
    }

    /**
     * @return list<string>|null null when the value is not a non-empty list of sales channel IDs
     */
    private function idList(mixed $value): array|null
    {
        if (!is_array($value) || $value === [] || !array_is_list($value)) {
            return null;
        }
        $ids = [];
        foreach ($value as $id) {
            if (!is_string($id) || preg_match('/^[0-9a-f]{32}$/i', $id) !== 1) {
                return null;
            }
            $ids[] = strtolower($id);
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return list<string>|null null when the value is not a list of IP addresses or CIDR ranges
     */
    private function ipList(mixed $value): array|null
    {
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }
        $entries = [];
        foreach ($value as $entry) {
            if (!is_string($entry)) {
                return null;
            }
            [$ip, $prefix] = array_pad(explode('/', trim($entry), 2), 2, null);
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                return null;
            }
            if ($prefix !== null) {
                $max = str_contains((string) $ip, ':') ? 128 : 32;
                if (preg_match('/^\d{1,3}$/', $prefix) !== 1 || (int) $prefix > $max) {
                    return null;
                }
            }
            $entries[] = trim($entry);
        }

        return array_values(array_unique($entries));
    }
}
