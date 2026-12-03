<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Queue;

final class QueueSnapshot
{
    /**
     * @param array<string, int|null> $transports Message count per transport; null when the transport cannot count (e.g. sync://)
     */
    public function __construct(
        public readonly int $pending,
        public readonly int $failed,
        public readonly array $transports,
        public readonly string|null $failureTransport,
    ) {}
}
