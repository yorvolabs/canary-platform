<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Queue;

final class QueueStatsUnavailableException extends \RuntimeException
{
    public function __construct(string $message, \Throwable|null $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
