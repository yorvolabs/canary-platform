<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Auth;

/**
 * Token permission scopes.
 *
 * The scopes are not a hierarchy: each non-ADMIN scope is matched exactly, so a
 * CACHE token cannot call the diagnostics endpoints and vice versa.
 * ADMIN is the supertoken: it satisfies any scope check.
 */
enum TokenScope: string
{
    case MONITORING = 'monitoring';
    case CACHE = 'cache';
    case DIAGNOSTICS = 'diagnostics';
    case DEPLOY = 'deploy';
    case MAIL = 'mail';
    case ADMIN = 'admin';

    /**
     * Returns true if this scope satisfies a required scope check.
     * ADMIN always returns true. Any other scope must match exactly.
     */
    public function satisfies(self $required): bool
    {
        return $this === self::ADMIN || $this === $required;
    }

    /** Human-readable label for audit logs and CLI output. */
    public function label(): string
    {
        return match ($this) {
            self::MONITORING => 'Monitoring (read-only health & metrics)',
            self::CACHE => 'Cache management',
            self::DIAGNOSTICS => 'Diagnostics (env, logs, queue)',
            self::DEPLOY => 'Deployment lifecycle',
            self::MAIL => 'Mail test (sends one fixed mail)',
            self::ADMIN => 'Admin (all scopes)',
        };
    }

    /** Environment variable name that holds the token for this scope. */
    public function envVar(): string
    {
        return 'CANARY_TOKEN_' . strtoupper($this->value);
    }
}
