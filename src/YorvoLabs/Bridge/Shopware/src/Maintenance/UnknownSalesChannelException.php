<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Maintenance;

final class UnknownSalesChannelException extends \InvalidArgumentException
{
    /**
     * @param list<string> $ids
     */
    public function __construct(public readonly array $ids)
    {
        parent::__construct('Unknown sales channel ID(s): ' . implode(', ', $ids));
    }
}
