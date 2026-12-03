<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Maintenance;

use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * SystemConfigService stub backed by an array (get/set/delete only).
 * For TestCase classes.
 */
trait InMemorySystemConfigTrait
{
    /**
     * @param array<string, mixed> $values changed in place by set() and delete()
     */
    private function inMemorySystemConfig(array &$values): SystemConfigService
    {
        $stub = $this->createStub(SystemConfigService::class);

        $stub->method('get')->willReturnCallback(static function (string $key) use (&$values): mixed {
            return $values[$key] ?? null;
        });
        $stub->method('set')->willReturnCallback(static function (string $key, mixed $value) use (&$values): void {
            $values[$key] = $value;
        });
        $stub->method('delete')->willReturnCallback(static function (string $key) use (&$values): void {
            unset($values[$key]);
        });

        return $stub;
    }
}
