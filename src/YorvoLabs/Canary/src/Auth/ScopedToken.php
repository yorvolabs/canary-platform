<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Auth;

use YorvoLabs\Canary\Exception\RuntimeException;

/**
 * An immutable pair of (scope, raw token string).
 *
 * Constructed from environment variables by TokenAuthenticator.
 * Never constructed from user input — that goes through authenticate().
 */
final class ScopedToken
{
    public const MIN_LENGTH = 64;

    /**
     * How to make a valid token, for error messages. Framework-neutral on purpose:
     * the core does not name commands that only a bridge provides.
     */
    public const GENERATE_HINT = 'Generate one with a cryptographically secure generator, '
        . "e.g. php -r 'echo bin2hex(random_bytes(32));' "
        . '(see docs/authentication.md#token-requirements).';

    /** SHA-256 of the token, so comparisons always run over 32 bytes. */
    private readonly string $digest;

    private function __construct(
        public readonly TokenScope $scope,
        private readonly string $token,
    ) {
        $this->digest = hash('sha256', $token, true);
    }

    /**
     * @throws RuntimeException if the token is too short
     */
    public static function fromEnv(TokenScope $scope, string $rawToken): self
    {
        if (strlen($rawToken) < self::MIN_LENGTH) {
            throw new RuntimeException(sprintf(
                'Token for scope "%s" is too short (minimum %d characters). %s',
                $scope->value,
                self::MIN_LENGTH,
                self::GENERATE_HINT,
            ));
        }

        return new self($scope, $rawToken);
    }

    /**
     * Parses a token setting that may hold several tokens, separated by commas
     * (e.g. the new and the old token during a rotation). Whitespace around
     * each token and empty entries are ignored.
     *
     * @throws RuntimeException if a token is too short
     * @return list<self> empty when the value holds no token
     */
    public static function listFromEnv(TokenScope $scope, string $rawValue): array
    {
        $tokens = [];
        foreach (explode(',', $rawValue) as $part) {
            $part = trim($part);
            if ($part !== '') {
                $tokens[] = self::fromEnv($scope, $part);
            }
        }

        return $tokens;
    }

    /**
     * Constant-time comparison — never use === for token comparison.
     *
     * Compares SHA-256 digests rather than the raw strings: hash_equals() returns
     * immediately when the lengths differ, which would reveal the configured
     * token's length. Digests are always 32 bytes.
     */
    public function matches(string $candidate): bool
    {
        return hash_equals($this->digest, hash('sha256', $candidate, true));
    }

    /**
     * Whether the token looks hand-made rather than random: fewer than 8
     * distinct characters, or an 8-character sequence that occurs twice (which
     * also catches runs of one character). A random token, e.g. 64 hex
     * characters from random_bytes(32), practically never matches.
     */
    public function looksWeak(): bool
    {
        if (count(count_chars($this->token, 1)) < 8) {
            return true;
        }

        $seen = [];
        for ($i = 0, $n = strlen($this->token) - 7; $i < $n; $i++) {
            $chunk = substr($this->token, $i, 8);
            if (isset($seen[$chunk])) {
                return true;
            }
            $seen[$chunk] = true;
        }

        return false;
    }

    /**
     * Identifies the token in the audit log without revealing it: the first
     * 12 hex characters of its SHA-256 hash. Lets operators see which token a
     * request used, e.g. whether the old one is still in use during rotation.
     */
    public function fingerprint(): string
    {
        return substr(bin2hex($this->digest), 0, 12);
    }

    /**
     * Returns a redacted representation safe for logging.
     * Shows the first 8 chars only: "abcdefgh..."
     */
    public function redacted(): string
    {
        return substr($this->token, 0, 8) . '...';
    }
}
