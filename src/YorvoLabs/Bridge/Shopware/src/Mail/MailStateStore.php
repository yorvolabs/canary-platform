<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Mail;

use Doctrine\DBAL\Connection;

/**
 * Keeps the last mail results in one database row, so that web and worker
 * processes share them and they survive cache clears and deploys.
 *
 * All methods throw on database errors; the callers handle them.
 */
final class MailStateStore
{
    public const TABLE = 'yorvolabs_canary_mail_state';

    /** While mail works, the success time is written at most this often. */
    private const SUCCESS_INTERVAL_SECONDS = 60;

    /** Longest wait for the row when another transaction holds it. MySQL's default is 50 seconds. */
    private const LOCK_WAIT_SECONDS = 1;

    private const DATE_FORMAT = 'Y-m-d H:i:s';

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /**
     * @param \Closure(): int|null $clock Current Unix time; defaults to time(). For tests.
     */
    public function __construct(
        private readonly Connection $connection,
        \Closure|null $clock = null,
    ) {
        $this->clock = $clock ?? static fn(): int => time();
    }

    /** Null when no mail result has been recorded yet. */
    public function load(): MailState|null
    {
        $row = $this->connection->fetchAssociative(
            'SELECT last_success_at, last_failure_at, failures_since_success, last_error FROM ' . self::TABLE . ' WHERE id = 1',
        );

        if ($row === false) {
            return null;
        }

        return new MailState(
            self::date($row['last_success_at']),
            self::date($row['last_failure_at']),
            (int) $row['failures_since_success'],
            is_string($row['last_error']) ? $row['last_error'] : null,
        );
    }

    public function recordSuccess(): void
    {
        $now   = ($this->clock)();
        $state = $this->load();

        if ($state !== null
            && $state->failuresSinceSuccess === 0
            && $state->lastSuccessAt !== null
            && $now - $state->lastSuccessAt->getTimestamp() < self::SUCCESS_INTERVAL_SECONDS
        ) {
            return;
        }

        $this->write(
            'INSERT INTO ' . self::TABLE . ' (id, last_success_at, failures_since_success, last_error)'
            . ' VALUES (1, :now, 0, NULL)'
            . ' ON DUPLICATE KEY UPDATE last_success_at = VALUES(last_success_at), failures_since_success = 0, last_error = NULL',
            ['now' => gmdate(self::DATE_FORMAT, $now)],
        );
    }

    /** @param string $error Already masked; see MailErrorSummary. */
    public function recordFailure(string $error): void
    {
        $this->write(
            'INSERT INTO ' . self::TABLE . ' (id, last_failure_at, failures_since_success, last_error)'
            . ' VALUES (1, :now, 1, :error)'
            . ' ON DUPLICATE KEY UPDATE last_failure_at = VALUES(last_failure_at),'
            . ' failures_since_success = failures_since_success + 1, last_error = VALUES(last_error)',
            ['now' => gmdate(self::DATE_FORMAT, ($this->clock)()), 'error' => $error],
        );
    }

    /**
     * Writes with a short lock timeout: a mail can be sent inside someone
     * else's long transaction, which then holds the row, and other requests
     * (checkout) must not wait for it.
     *
     * @param array<string, string> $params
     */
    private function write(string $sql, array $params): void
    {
        $this->connection->executeStatement(
            'SET @canary_lock_wait = @@SESSION.innodb_lock_wait_timeout, SESSION innodb_lock_wait_timeout = ' . self::LOCK_WAIT_SECONDS,
        );

        try {
            $this->connection->executeStatement($sql, $params);
        } finally {
            $this->connection->executeStatement('SET SESSION innodb_lock_wait_timeout = @canary_lock_wait');
        }
    }

    private static function date(mixed $value): \DateTimeImmutable|null
    {
        return is_string($value) ? new \DateTimeImmutable($value, new \DateTimeZone('UTC')) : null;
    }
}
