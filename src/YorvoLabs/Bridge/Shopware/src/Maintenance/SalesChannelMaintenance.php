<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Maintenance;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Shopware maintenance mode, as the storefront and Store API apply it: the
 * `maintenance` flag and IP allowlist of each sales channel (the same fields
 * `bin/console sales-channel:maintenance:enable` writes).
 *
 * Canary remembers which sales channels it switched on, and their previous IP
 * allowlist, so that disable() restores exactly those channels. Sales channels
 * that were already in maintenance (switched on in the admin or the CLI) are
 * left as they are.
 *
 * State key: YorvoLabsCanary.state.maintenance
 *   ['reason' => ?string, 'channels' => [<id> => ['allowlist_changed' => bool, 'previous_allowlist' => ?list<string>]]]
 */
class SalesChannelMaintenance
{
    public const STATE_KEY = 'YorvoLabsCanary.state.maintenance';

    /** The admin setting "Default maintenance reason". */
    public const DEFAULT_REASON_KEY = 'YorvoLabsCanary.config.maintenanceReason';

    /**
     * Written by Canary up to 1.3.0, read by nothing in Shopware. disable()
     * removes it.
     */
    public const LEGACY_MODE_KEY = 'core.basicInformation.maintenanceMode';

    /**
     * @param EntityRepository<SalesChannelCollection> $salesChannelRepository
     */
    public function __construct(
        private readonly EntityRepository $salesChannelRepository,
        private readonly SystemConfigService $systemConfig,
    ) {}

    /**
     * @return array{enabled: bool, reason: string|null, sales_channels: list<array{id: string, name: string|null, active: bool, maintenance: bool, managed: bool}>}
     */
    public function status(): array
    {
        $state    = $this->loadState();
        $channels = [];

        foreach ($this->loadChannels() as $channel) {
            $name       = $channel->getTranslation('name');
            $channels[] = [
                'id'          => $channel->getId(),
                'name'        => is_string($name) ? $name : $channel->getName(),
                'active'      => $channel->getActive(),
                'maintenance' => $channel->isMaintenance(),
                'managed'     => isset($state['channels'][$channel->getId()]),
            ];
        }

        $enabled = false;
        foreach ($channels as $channel) {
            if ($channel['active'] && $channel['maintenance']) {
                $enabled = true;
                break;
            }
        }

        return [
            'enabled'        => $enabled,
            'reason'         => $state['channels'] !== [] ? $state['reason'] : null,
            'sales_channels' => $channels,
        ];
    }

    /**
     * IDs of active sales channels in maintenance, whoever switched them on.
     *
     * @return list<string>
     */
    public function activeChannelsInMaintenance(): array
    {
        $ids = [];
        foreach ($this->loadChannels() as $channel) {
            if ($channel->getActive() && $channel->isMaintenance()) {
                $ids[] = $channel->getId();
            }
        }

        return $ids;
    }

    /**
     * Switches maintenance on for the given sales channels (default: every
     * active sales channel). With an IP allowlist, it replaces the allowlist of
     * those channels until disable().
     *
     * @param list<string>|null $salesChannelIds
     * @param list<string>|null $ipAllowlist
     *
     * @throws UnknownSalesChannelException when an ID matches no sales channel
     */
    public function enable(array|null $salesChannelIds, array|null $ipAllowlist, string|null $reason): void
    {
        $channels = $this->loadChannels();

        if ($salesChannelIds !== null) {
            $unknown = array_values(array_diff($salesChannelIds, array_keys($channels)));
            if ($unknown !== []) {
                throw new UnknownSalesChannelException($unknown);
            }
            $targets = array_intersect_key($channels, array_flip($salesChannelIds));
        } else {
            $targets = array_filter($channels, static fn(SalesChannelEntity $c): bool => $c->getActive());
        }

        $state          = $this->loadState();
        $allowlistField = $this->allowlistField();
        $payloads       = [];

        foreach ($targets as $id => $channel) {
            $managed = isset($state['channels'][$id]);

            // Already in maintenance and not switched on by Canary: not ours to change.
            if (!$managed && $channel->isMaintenance()) {
                continue;
            }

            $payload = ['id' => $id];

            if (!$managed) {
                $state['channels'][$id] = ['allowlist_changed' => false, 'previous_allowlist' => null];
            }
            // Also for a channel Canary manages that was switched off since.
            if (!$channel->isMaintenance()) {
                $payload['maintenance'] = true;
            }

            if ($ipAllowlist !== null) {
                if (!$state['channels'][$id]['allowlist_changed']) {
                    $state['channels'][$id] = [
                        'allowlist_changed'  => true,
                        'previous_allowlist' => $this->readAllowlist($channel),
                    ];
                }
                $payload[$allowlistField] = $ipAllowlist;
            }

            if (count($payload) > 1) {
                $payloads[] = $payload;
            }
        }

        if ($state['channels'] === []) {
            return;
        }

        // State first: if the update fails, disable() still knows which
        // channels to switch off (switching off one that is not on is harmless).
        $state['reason'] = $reason ?? $state['reason'] ?? $this->defaultReason();
        $this->systemConfig->set(self::STATE_KEY, $state);

        if ($payloads !== []) {
            $this->salesChannelRepository->update($payloads, Context::createDefaultContext());
        }
    }

    /**
     * Switches maintenance off for the sales channels Canary switched on and
     * restores their IP allowlists.
     */
    public function disable(): void
    {
        $state    = $this->loadState();
        $channels = $this->loadChannels();
        $field    = $this->allowlistField();
        $payloads = [];

        foreach ($state['channels'] as $id => $saved) {
            if (!isset($channels[$id])) {
                continue; // deleted since
            }
            $payload = ['id' => $id, 'maintenance' => false];
            if ($saved['allowlist_changed']) {
                $payload[$field] = $saved['previous_allowlist'];
            }
            $payloads[] = $payload;
        }

        if ($payloads !== []) {
            $this->salesChannelRepository->update($payloads, Context::createDefaultContext());
        }

        if ($this->systemConfig->get(self::STATE_KEY) !== null) {
            $this->systemConfig->delete(self::STATE_KEY);
        }
        if ($this->systemConfig->get(self::LEGACY_MODE_KEY) !== null) {
            $this->systemConfig->delete(self::LEGACY_MODE_KEY);
        }
    }

    /**
     * @return array<string, SalesChannelEntity>
     */
    private function loadChannels(): array
    {
        $channels = [];
        $result   = $this->salesChannelRepository->search(new Criteria(), Context::createDefaultContext());

        foreach ($result->getEntities() as $channel) {
            $channels[$channel->getId()] = $channel;
        }

        return $channels;
    }

    /**
     * @return array{reason: string|null, channels: array<string, array{allowlist_changed: bool, previous_allowlist: list<string>|null}>}
     */
    private function loadState(): array
    {
        $raw   = $this->systemConfig->get(self::STATE_KEY);
        $state = ['reason' => null, 'channels' => []];

        if (!is_array($raw)) {
            return $state;
        }

        if (isset($raw['reason']) && is_string($raw['reason']) && $raw['reason'] !== '') {
            $state['reason'] = $raw['reason'];
        }

        if (isset($raw['channels']) && is_array($raw['channels'])) {
            foreach ($raw['channels'] as $id => $saved) {
                if (!is_string($id) || !is_array($saved)) {
                    continue;
                }
                $previous = $saved['previous_allowlist'] ?? null;
                $state['channels'][$id] = [
                    'allowlist_changed'  => ($saved['allowlist_changed'] ?? false) === true,
                    'previous_allowlist' => is_array($previous) ? array_values(array_filter($previous, 'is_string')) : null,
                ];
            }
        }

        return $state;
    }

    private function defaultReason(): string|null
    {
        $reason = $this->systemConfig->get(self::DEFAULT_REASON_KEY);

        return is_string($reason) && trim($reason) !== '' ? $reason : null;
    }

    /**
     * Shopware 6.7.13 renamed maintenanceIpWhitelist to maintenanceIpAllowlist;
     * 6.8 removes the old name.
     */
    private function allowlistField(): string
    {
        // @phpstan-ignore function.alreadyNarrowedType (always true for the Shopware version PHPStan analyses against, not for 6.6)
        return method_exists(SalesChannelEntity::class, 'getMaintenanceIpAllowlist')
            ? 'maintenanceIpAllowlist'
            : 'maintenanceIpWhitelist';
    }

    /**
     * @return list<string>|null
     */
    private function readAllowlist(SalesChannelEntity $channel): array|null
    {
        $list = $this->allowlistField() === 'maintenanceIpAllowlist'
            ? $channel->getMaintenanceIpAllowlist()
            : $channel->getMaintenanceIpWhitelist();

        return $list;
    }
}
