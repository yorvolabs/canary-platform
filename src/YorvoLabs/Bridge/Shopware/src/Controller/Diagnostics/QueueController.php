<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Controller\Diagnostics;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use YorvoLabs\Canary\Bridge\Shopware\Queue\MessengerQueueStats;
use YorvoLabs\Canary\Bridge\Shopware\Queue\QueueSnapshot;
use YorvoLabs\Canary\Response\ResponseFactory;

/**
 * GET {prefix}/diag/queue
 *
 * Reports the message count of every Messenger transport (`transports`, any
 * transport that can count), the failed message count (`failed.count`, from the
 * failure transport through Messenger, so it is right for Doctrine, Redis and
 * AMQP), plus, for the Doctrine transport only, the depth and oldest-message
 * age per queue and the timestamp of the oldest failure from the
 * messenger_messages table (`queues`, `failed.oldest_failed_at`), and a
 * best-effort worker detection result.
 *
 * A count that cannot be read is null with an `error`, never 0: an unreadable
 * queue must not look empty.
 *
 * Requires DIAGNOSTICS scope token.
 */
#[Route(
    '/diag/queue',
    name: 'canary.diag.queue',
    methods: ['GET'],
    defaults: ['_routeScope' => ['api'], 'auth_required' => false]
)]
final class QueueController
{
    public function __construct(
        private readonly ResponseFactory $responseFactory,
        private readonly Connection $connection,
        private readonly MessengerQueueStats|null $queueStats = null,
    ) {}

    public function __invoke(Request $request): Response
    {
        $requestId = $request->attributes->getString('_canary_request_id') ?: null;

        $snapshot = null;
        $statsError = 'Queue statistics are not available';
        if ($this->queueStats !== null) {
            try {
                $snapshot = $this->queueStats->collect();
            } catch (\Throwable $e) {
                $statsError = $e->getMessage();
            }
        }

        return $this->responseFactory->ok([
            'transports' => $this->buildTransportInfo($snapshot, $statsError),
            'queues'  => $this->buildQueueInfo(),
            'failed'  => $this->buildFailedInfo($snapshot),
            'workers' => $this->detectWorkers(),
        ], $requestId);
    }

    /** @return array<string, mixed> */
    private function buildTransportInfo(QueueSnapshot|null $snapshot, string $statsError): array
    {
        if ($snapshot === null) {
            return ['error' => $statsError];
        }

        return [
            'pending'           => $snapshot->pending,
            'failed'            => $snapshot->failed,
            'failure_transport' => $snapshot->failureTransport,
            'counts'            => $snapshot->transports,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function buildQueueInfo(): array
    {
        try {
            $names = $this->connection->fetchFirstColumn(
                "SELECT DISTINCT queue_name FROM messenger_messages WHERE queue_name != 'failed' ORDER BY queue_name",
            );
        } catch (\Throwable) {
            return [];
        }

        $queues = [];
        foreach ($names as $name) {
            $queues[] = $this->fetchQueueStats((string) $name);
        }

        return $queues;
    }

    /** @return array<string, mixed> */
    private function fetchQueueStats(string $queueName): array
    {
        try {
            $row = $this->connection->fetchAssociative(
                'SELECT COUNT(*) AS depth, MIN(available_at) AS oldest
                 FROM messenger_messages
                 WHERE queue_name = ?
                   AND available_at <= NOW()
                   AND delivered_at IS NULL',
                [$queueName],
            );

            $depth      = (int) ($row['depth'] ?? 0);
            $oldestAge  = null;

            if ($depth > 0 && isset($row['oldest'])) {
                $oldestAt  = new \DateTimeImmutable((string) $row['oldest']);
                $oldestAge = max(0, (int) (time() - $oldestAt->getTimestamp()));
            }
        } catch (\Throwable $e) {
            return [
                'name'               => $queueName,
                'depth'              => null,
                'oldest_age_seconds' => null,
                'error'              => $e->getMessage(),
            ];
        }

        return [
            'name'               => $queueName,
            'depth'              => $depth,
            'oldest_age_seconds' => $oldestAge,
        ];
    }

    /**
     * The count comes from the failure transport through Messenger when it can
     * be read; the table count is only the fallback. The oldest timestamp exists
     * only in the Doctrine table, so it is null with other transports.
     *
     * @return array<string, mixed>
     */
    private function buildFailedInfo(QueueSnapshot|null $snapshot): array
    {
        $tableCount = null;
        $oldestAt   = null;
        $tableError = null;

        try {
            $row = $this->connection->fetchAssociative(
                "SELECT COUNT(*) AS cnt, MIN(created_at) AS oldest
                 FROM messenger_messages
                 WHERE queue_name = 'failed'",
            );

            $tableCount = (int) ($row['cnt'] ?? 0);

            if ($tableCount > 0 && isset($row['oldest'])) {
                $dt       = new \DateTimeImmutable((string) $row['oldest']);
                $oldestAt = $dt->format(\DateTimeInterface::ATOM);
            }
        } catch (\Throwable $e) {
            $tableError = $e->getMessage();
        }

        $count = $snapshot !== null && $snapshot->failureTransport !== null
            ? $snapshot->failed
            : $tableCount;

        $failed = [
            'count'            => $count,
            'oldest_failed_at' => $oldestAt,
        ];

        if ($count === null) {
            $failed['error'] = $tableError ?? 'Failed message count is not available';
        }

        return $failed;
    }

    /** @return array<string, mixed> */
    private function detectWorkers(): array
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            return [
                'detected' => false,
                'note'     => 'Worker detection not available on this platform',
            ];
        }

        $detected = false;
        $cmdFiles = glob('/proc/*/cmdline');

        if (is_array($cmdFiles)) {
            foreach ($cmdFiles as $cmdFile) {
                $cmd = @file_get_contents($cmdFile);
                if ($cmd !== false && str_contains($cmd, 'messenger:consume')) {
                    $detected = true;
                    break;
                }
            }
        }

        return [
            'detected' => $detected,
            'note'     => $detected
                ? 'At least one messenger:consume worker process detected'
                : 'No messenger:consume worker processes detected',
        ];
    }
}
