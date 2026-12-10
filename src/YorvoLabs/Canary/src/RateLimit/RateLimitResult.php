<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\RateLimit;

/**
 * Result of a single rate limit check.
 *
 * $shared is true when the request was counted in a bucket shared by several
 * callers (FileBasedRateLimiter's overflow bucket for a group at its cap),
 * not in the caller's own bucket. The guard then gives a caller with a valid
 * token a bucket of its own; see RequestGuardSubscriber.
 */
final class RateLimitResult
{
    public function __construct(
        public readonly bool $allowed,
        public readonly int $remaining,
        public readonly int $retryAfterSeconds,
        public readonly bool $shared = false,
    ) {}

    public static function allow(int $remaining, bool $shared = false): self
    {
        return new self(true, $remaining, 0, $shared);
    }

    public static function deny(int $retryAfterSeconds, bool $shared = false): self
    {
        return new self(false, 0, $retryAfterSeconds, $shared);
    }
}
