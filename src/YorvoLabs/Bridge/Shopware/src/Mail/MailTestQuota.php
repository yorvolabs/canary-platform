<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Mail;

use Doctrine\DBAL\Connection;

/**
 * Limits test mails to LIMIT per hour for the whole shop. Kept in the database,
 * so the limit holds across web servers and IP addresses, unlike the request
 * rate limit. Uses the database's clock only.
 *
 * Throws on database errors: no test mail may be sent uncounted.
 */
final class MailTestQuota
{
    public const TABLE = 'yorvolabs_canary_mail_test';
    public const LIMIT = 6;

    public function __construct(private readonly Connection $connection) {}

    /** Counts one test mail. Returns null when it may be sent, else the seconds to wait. */
    public function take(): int|null
    {
        $this->connection->executeStatement(
            'INSERT IGNORE INTO ' . self::TABLE . ' (id, window_started_at, sent) VALUES (1, UTC_TIMESTAMP(), 0)',
        );

        // One statement, so parallel requests cannot both take the last place.
        // The limit is in WHERE: a row that is found always changes.
        $taken = $this->connection->executeStatement(
            'UPDATE ' . self::TABLE
            . ' SET sent = IF(window_started_at <= UTC_TIMESTAMP() - INTERVAL 1 HOUR, 1, sent + 1),'
            . ' window_started_at = IF(window_started_at <= UTC_TIMESTAMP() - INTERVAL 1 HOUR, UTC_TIMESTAMP(), window_started_at)'
            . ' WHERE id = 1 AND (window_started_at <= UTC_TIMESTAMP() - INTERVAL 1 HOUR OR sent < ' . self::LIMIT . ')',
        );

        if ((int) $taken > 0) {
            return null;
        }

        $wait = $this->connection->fetchOne(
            'SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), window_started_at + INTERVAL 1 HOUR) FROM ' . self::TABLE . ' WHERE id = 1',
        );

        return max(1, is_numeric($wait) ? (int) $wait : 1);
    }
}
