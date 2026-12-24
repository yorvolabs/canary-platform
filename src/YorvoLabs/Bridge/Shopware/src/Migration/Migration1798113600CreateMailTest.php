<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * The single row that counts test mails. See MailTestQuota.
 */
final class Migration1798113600CreateMailTest extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1798113600;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `yorvolabs_canary_mail_test` (
                `id` TINYINT UNSIGNED NOT NULL,
                `window_started_at` DATETIME NOT NULL,
                `sent` INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
    }

    public function updateDestructive(Connection $connection): void {}
}
