<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * The single row that holds the last mail results. See MailStateStore.
 */
final class Migration1798070400CreateMailState extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1798070400;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `yorvolabs_canary_mail_state` (
                `id` TINYINT UNSIGNED NOT NULL,
                `last_success_at` DATETIME NULL,
                `last_failure_at` DATETIME NULL,
                `failures_since_success` INT UNSIGNED NOT NULL DEFAULT 0,
                `last_error` VARCHAR(255) NULL,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function updateDestructive(Connection $connection): void {}
}
