<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Controller\Deploy;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use YorvoLabs\Canary\Bridge\Shopware\Maintenance\SalesChannelMaintenance;
use YorvoLabs\Canary\Bridge\Shopware\Queue\MessengerQueueStats;
use YorvoLabs\Canary\Bridge\Shopware\Queue\QueueSnapshot;
use YorvoLabs\Canary\Configuration\DeployThreshold;
use YorvoLabs\Canary\Configuration\Options;
use YorvoLabs\Canary\Deploy\DeployHookRunner;
use YorvoLabs\Canary\Deploy\DeployPhase;
use YorvoLabs\Canary\Response\ResponseFactory;

/**
 * GET {prefix}/deploy/pre
 *
 * Read-only pre-deploy readiness check. No state is mutated.
 * Returns a pass/fail verdict for each condition so CI/CD pipelines
 * can decide whether it is safe to start a deployment.
 *
 * Checks (all non-fatal — the overall verdict is the AND of all):
 *   1. maintenance_not_active — no active sales channel is in maintenance (fails if that cannot be read)
 *   2. queue_depth            — pending messages ≤ CANARY_DEPLOY_QUEUE_THRESHOLD (default 100)
 *   3. failed_messages        — dead-letter count ≤ CANARY_DEPLOY_FAILED_THRESHOLD (default 0)
 *
 * Queue counts come from Symfony Messenger (any transport that can count). When
 * a transport cannot be read, both queue checks fail: an unknown queue is not
 * an empty one.
 *
 * Requires DEPLOY scope token.
 */
#[Route(
    '/deploy/pre',
    name: 'canary.deploy.pre',
    methods: ['GET'],
    defaults: ['_routeScope' => ['api'], 'auth_required' => false]
)]
final class PreDeployController
{
    public function __construct(
        private readonly ResponseFactory $responseFactory,
        private readonly SalesChannelMaintenance $maintenance,
        private readonly MessengerQueueStats $queueStats,
        private readonly Options $options,
        private readonly DeployHookRunner $hookRunner,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $requestId = $request->attributes->getString('_canary_request_id') ?: null;

        try {
            $queue = $this->queueStats->collect();
        } catch (\Throwable $e) {
            $queue = $e->getMessage();
        }

        $checks = [
            $this->checkMaintenanceNotActive(),
            $this->checkQueueDepth($queue),
            $this->checkFailedMessages($queue),
        ];

        foreach ($this->hookRunner->run(DeployPhase::PRE) as $hookResult) {
            $checks[] = [
                'name'   => $hookResult->name,
                'pass'   => $hookResult->pass,
                'detail' => $hookResult->message !== null ? ['message' => $hookResult->message] : [],
            ];
        }

        $pass = array_reduce($checks, fn(bool $carry, array $c) => $carry && (bool) $c['pass'], true);

        return $this->responseFactory->ok(['pass' => $pass, 'checks' => $checks], $requestId);
    }

    /** @return array{name: string, pass: bool, detail: array<string, mixed>} */
    private function checkMaintenanceNotActive(): array
    {
        try {
            $ids = $this->maintenance->activeChannelsInMaintenance();
        } catch (\Throwable $e) {
            return [
                'name'   => 'maintenance_not_active',
                'pass'   => false,
                'detail' => ['error' => 'Cannot read sales channel maintenance state: ' . $e->getMessage()],
            ];
        }

        return [
            'name'   => 'maintenance_not_active',
            'pass'   => $ids === [],
            'detail' => ['maintenance_enabled' => $ids !== [], 'sales_channel_ids' => $ids],
        ];
    }

    /**
     * @param QueueSnapshot|string $queue the snapshot, or why it could not be taken
     *
     * @return array{name: string, pass: bool, detail: array<string, mixed>}
     */
    private function checkQueueDepth(QueueSnapshot|string $queue): array
    {
        $threshold = $this->options->getDeployThreshold(DeployThreshold::QUEUE);

        if (is_string($queue)) {
            return ['name' => 'queue_depth', 'pass' => false, 'detail' => ['error' => $queue, 'threshold' => $threshold]];
        }

        return [
            'name'   => 'queue_depth',
            'pass'   => $queue->pending <= $threshold,
            'detail' => ['depth' => $queue->pending, 'threshold' => $threshold],
        ];
    }

    /**
     * @param QueueSnapshot|string $queue the snapshot, or why it could not be taken
     *
     * @return array{name: string, pass: bool, detail: array<string, mixed>}
     */
    private function checkFailedMessages(QueueSnapshot|string $queue): array
    {
        $threshold = $this->options->getDeployThreshold(DeployThreshold::FAILED);

        if (is_string($queue)) {
            return ['name' => 'failed_messages', 'pass' => false, 'detail' => ['error' => $queue, 'threshold' => $threshold]];
        }

        return [
            'name'   => 'failed_messages',
            'pass'   => $queue->failed <= $threshold,
            'detail' => ['count' => $queue->failed, 'threshold' => $threshold],
        ];
    }
}
