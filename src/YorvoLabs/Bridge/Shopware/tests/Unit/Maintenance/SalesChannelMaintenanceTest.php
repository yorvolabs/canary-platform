<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Maintenance;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use YorvoLabs\Canary\Bridge\Shopware\Maintenance\SalesChannelMaintenance;
use YorvoLabs\Canary\Bridge\Shopware\Maintenance\UnknownSalesChannelException;

final class SalesChannelMaintenanceTest extends TestCase
{
    use InMemorySystemConfigTrait;

    private const STOREFRONT = '0190a1b2c3d4e5f60718293a4b5c6d7e';
    private const HEADLESS   = '0190a1b2c3d4e5f60718293a4b5c6d7f';
    private const INACTIVE   = '0190a1b2c3d4e5f60718293a4b5c6d80';

    private InMemorySalesChannelRepository $repository;

    /** @var array<string, mixed> */
    private array $config = [];

    private SalesChannelMaintenance $maintenance;

    protected function setUp(): void
    {
        $this->repository = new InMemorySalesChannelRepository();
        $this->repository->add(self::STOREFRONT, 'Storefront');
        $this->repository->add(self::HEADLESS, 'Headless');
        $this->repository->add(self::INACTIVE, 'Parked', active: false);

        $this->config      = [];
        $this->maintenance = new SalesChannelMaintenance($this->repository, $this->inMemorySystemConfig($this->config));
    }

    #[Test]
    public function enable_switches_on_every_active_sales_channel(): void
    {
        $this->maintenance->enable(null, null, 'Release 4.2');

        self::assertTrue($this->repository->channels[self::STOREFRONT]->isMaintenance());
        self::assertTrue($this->repository->channels[self::HEADLESS]->isMaintenance());
        self::assertFalse($this->repository->channels[self::INACTIVE]->isMaintenance());

        $status = $this->maintenance->status();
        self::assertTrue($status['enabled']);
        self::assertSame('Release 4.2', $status['reason']);
        self::assertSame(
            [self::STOREFRONT => true, self::HEADLESS => true, self::INACTIVE => false],
            array_column($status['sales_channels'], 'managed', 'id'),
        );
    }

    #[Test]
    public function enable_with_ids_switches_on_only_those(): void
    {
        $this->maintenance->enable([self::HEADLESS], null, null);

        self::assertFalse($this->repository->channels[self::STOREFRONT]->isMaintenance());
        self::assertTrue($this->repository->channels[self::HEADLESS]->isMaintenance());
    }

    #[Test]
    public function enable_rejects_unknown_ids_without_writing(): void
    {
        try {
            $this->maintenance->enable([self::STOREFRONT, 'ffffffffffffffffffffffffffffffff'], null, null);
            self::fail('Expected UnknownSalesChannelException');
        } catch (UnknownSalesChannelException $e) {
            self::assertSame(['ffffffffffffffffffffffffffffffff'], $e->ids);
        }

        self::assertSame([], $this->repository->updateCalls);
        self::assertArrayNotHasKey(SalesChannelMaintenance::STATE_KEY, $this->config);
    }

    #[Test]
    public function disable_switches_off_only_what_canary_switched_on(): void
    {
        // Put into maintenance by someone else, before Canary.
        $this->repository->channels[self::HEADLESS]->setMaintenance(true);

        $this->maintenance->enable(null, null, null);
        $this->maintenance->disable();

        self::assertFalse($this->repository->channels[self::STOREFRONT]->isMaintenance());
        self::assertTrue($this->repository->channels[self::HEADLESS]->isMaintenance());
        self::assertArrayNotHasKey(SalesChannelMaintenance::STATE_KEY, $this->config);

        $status = $this->maintenance->status();
        self::assertTrue($status['enabled'], 'The channel Canary did not switch on is still in maintenance');
        self::assertNull($status['reason']);
    }

    #[Test]
    public function ip_allowlist_is_replaced_and_restored(): void
    {
        $this->repository->channels[self::STOREFRONT]->setMaintenanceIpAllowlist(['192.0.2.10']);

        $this->maintenance->enable(null, ['203.0.113.0/24'], null);
        self::assertSame(['203.0.113.0/24'], $this->repository->channels[self::STOREFRONT]->getMaintenanceIpAllowlist());
        self::assertSame(['203.0.113.0/24'], $this->repository->channels[self::HEADLESS]->getMaintenanceIpAllowlist());

        // A second enable changes the allowlist again but keeps the original to restore.
        $this->maintenance->enable(null, ['198.51.100.7'], null);
        self::assertSame(['198.51.100.7'], $this->repository->channels[self::STOREFRONT]->getMaintenanceIpAllowlist());

        $this->maintenance->disable();
        self::assertSame(['192.0.2.10'], $this->repository->channels[self::STOREFRONT]->getMaintenanceIpAllowlist());
        self::assertNull($this->repository->channels[self::HEADLESS]->getMaintenanceIpAllowlist());
    }

    #[Test]
    public function allowlist_of_a_channel_canary_did_not_switch_on_is_not_changed(): void
    {
        $this->repository->channels[self::HEADLESS]->setMaintenance(true);
        $this->repository->channels[self::HEADLESS]->setMaintenanceIpAllowlist(['192.0.2.1']);

        $this->maintenance->enable(null, ['203.0.113.5'], null);

        self::assertSame(['192.0.2.1'], $this->repository->channels[self::HEADLESS]->getMaintenanceIpAllowlist());
    }

    #[Test]
    public function reason_falls_back_to_the_default_reason_setting(): void
    {
        $this->config[SalesChannelMaintenance::DEFAULT_REASON_KEY] = 'Scheduled release';

        $this->maintenance->enable(null, null, null);

        self::assertSame('Scheduled release', $this->maintenance->status()['reason']);
    }

    #[Test]
    public function a_later_enable_without_reason_keeps_the_reason(): void
    {
        $this->maintenance->enable([self::STOREFRONT], null, 'Release 4.2');
        $this->maintenance->enable([self::HEADLESS], null, null);

        self::assertSame('Release 4.2', $this->maintenance->status()['reason']);
    }

    #[Test]
    public function disable_removes_the_flag_older_versions_wrote(): void
    {
        $this->config[SalesChannelMaintenance::LEGACY_MODE_KEY] = true;

        $this->maintenance->disable();

        self::assertArrayNotHasKey(SalesChannelMaintenance::LEGACY_MODE_KEY, $this->config);
        self::assertSame([], $this->repository->updateCalls);
    }

    #[Test]
    public function inactive_channels_in_maintenance_do_not_count(): void
    {
        $this->repository->channels[self::INACTIVE]->setMaintenance(true);

        self::assertFalse($this->maintenance->status()['enabled']);
        self::assertSame([], $this->maintenance->activeChannelsInMaintenance());

        $this->repository->channels[self::STOREFRONT]->setMaintenance(true);
        self::assertSame([self::STOREFRONT], $this->maintenance->activeChannelsInMaintenance());
    }

    #[Test]
    public function enable_again_switches_a_managed_channel_back_on(): void
    {
        $this->maintenance->enable([self::STOREFRONT], null, null);
        $this->repository->channels[self::STOREFRONT]->setMaintenance(false); // switched off in the admin

        $this->maintenance->enable([self::STOREFRONT], null, null);

        self::assertTrue($this->repository->channels[self::STOREFRONT]->isMaintenance());
    }

    #[Test]
    public function state_is_saved_before_the_channels_are_written(): void
    {
        $this->repository->failUpdates = true;

        try {
            $this->maintenance->enable(null, null, null);
            self::fail('Expected the update to fail');
        } catch (\RuntimeException) {
        }

        self::assertArrayHasKey(SalesChannelMaintenance::STATE_KEY, $this->config);
    }

    #[Test]
    public function disable_skips_channels_deleted_since(): void
    {
        $this->maintenance->enable(null, null, null);
        unset($this->repository->channels[self::HEADLESS]);

        $this->maintenance->disable();

        self::assertFalse($this->repository->channels[self::STOREFRONT]->isMaintenance());
    }
}
