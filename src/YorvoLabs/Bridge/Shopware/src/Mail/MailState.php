<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Mail;

/**
 * What Canary knows about the shop's mail delivery. Never holds anything from the mails themselves.
 */
final class MailState
{
    public function __construct(
        public readonly \DateTimeImmutable|null $lastSuccessAt,
        public readonly \DateTimeImmutable|null $lastFailureAt,
        public readonly int $failuresSinceSuccess,
        public readonly string|null $lastError,
    ) {}
}
