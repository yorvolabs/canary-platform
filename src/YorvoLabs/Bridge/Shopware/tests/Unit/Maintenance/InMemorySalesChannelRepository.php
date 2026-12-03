<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Maintenance;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * Sales channel repository fake: search() returns the current channels and
 * update() applies the maintenance fields to them, so tests see the effect of
 * one call in the next.
 *
 * @extends StaticEntityRepository<SalesChannelCollection>
 */
// @phpstan-ignore class.extendsFinalByPhpDoc (test fake; StaticEntityRepository's search queue cannot model state that changes between calls)
final class InMemorySalesChannelRepository extends StaticEntityRepository
{
    /** @var array<string, SalesChannelEntity> */
    public array $channels = [];

    /** @var list<list<array<string, mixed>>> */
    public array $updateCalls = [];

    public bool $failUpdates = false;

    public function __construct()
    {
        parent::__construct([]);
    }

    /**
     * @param list<string>|null $allowlist
     */
    public function add(string $id, string $name, bool $active = true, bool $maintenance = false, array|null $allowlist = null): SalesChannelEntity
    {
        $channel = new SalesChannelEntity();
        $channel->setId($id);
        $channel->setName($name);
        $channel->setActive($active);
        $channel->setMaintenance($maintenance);
        $channel->setMaintenanceIpAllowlist($allowlist);

        return $this->channels[$id] = $channel;
    }

    public function search(Criteria $criteria, Context $context): EntitySearchResult
    {
        $collection = new SalesChannelCollection(array_values($this->channels));

        return new EntitySearchResult('sales_channel', $collection->count(), $collection, null, $criteria, $context);
    }

    public function update(array $data, Context $context): EntityWrittenContainerEvent
    {
        if ($this->failUpdates) {
            throw new \RuntimeException('update failed');
        }

        $this->updateCalls[] = array_values($data);

        foreach ($data as $payload) {
            $channel = $this->channels[$payload['id']] ?? throw new \LogicException('update() for unknown sales channel ' . $payload['id']);
            if (array_key_exists('maintenance', $payload)) {
                $channel->setMaintenance((bool) $payload['maintenance']);
            }
            if (array_key_exists('maintenanceIpAllowlist', $payload)) {
                $channel->setMaintenanceIpAllowlist($payload['maintenanceIpAllowlist']);
            }
        }

        return parent::update($data, $context);
    }
}
