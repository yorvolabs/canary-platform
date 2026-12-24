<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Diagnostics;

/**
 * Replaces values whose keys contain sensitive-sounding substrings with [REDACTED].
 *
 * Operates on flat and nested arrays. Non-scalar values under a sensitive key
 * are also redacted — structure must not be revealed either.
 */
final class SensitiveValueMasker
{
    private const DEFAULT_PATTERNS = [
        'token', 'password', 'pass', 'secret', 'key', 'dsn',
        'auth', 'credential', 'private', 'jwt',
        'recipient', // personal data: CANARY_MAIL_TEST_RECIPIENT
    ];

    private const REDACTED = '[REDACTED]';

    /** Patterns applied by maskText() to scrub PII from free-text log content. */
    private const TEXT_PATTERNS = [
        '/[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}/' => '[EMAIL]',
        '/\b\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}\b/'           => '[IP]',
    ];

    /**
     * Candidate IPv6 addresses: hex groups and colons (at least two colons),
     * optionally ending in an embedded IPv4 address or a zone ID (%eth0). Not
     * next to a letter, digit, underscore, colon or dot, so PHP's `Foo::bar`
     * and `App\Kernel::handle` are never candidates. Each candidate is then
     * checked with filter_var(), which rules out times (10:15:30) and MAC
     * addresses.
     */
    private const IPV6_CANDIDATE = '/(?<![\w:.])(?:[0-9A-Fa-f]{0,4}:){2,7}(?:\d{1,3}(?:\.\d{1,3}){3}|[0-9A-Fa-f]{0,4})(?:%[0-9A-Za-z._-]+)?(?![\w:.])/';

    /** @var list<string> */
    private readonly array $patterns;

    /** @param list<string> $additionalPatterns */
    public function __construct(array $additionalPatterns = [])
    {
        $this->patterns = array_values(array_unique([
            ...self::DEFAULT_PATTERNS,
            ...array_map('strtolower', $additionalPatterns),
        ]));
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function mask(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            if ($this->isSensitiveKey((string) $key)) {
                $result[$key] = self::REDACTED;
            } elseif (is_array($value)) {
                $result[$key] = $this->mask($value);
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    public function isSensitiveKey(string $key): bool
    {
        $lower = strtolower($key);

        foreach ($this->patterns as $pattern) {
            if (str_contains($lower, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /** Scrubs PII patterns (emails, IPv6 and IPv4 addresses) from free-text log content. */
    public function maskText(string $text): string
    {
        // IPv6 first, so an IPv4-mapped address (::ffff:192.0.2.1) is masked whole.
        $text = preg_replace_callback(
            self::IPV6_CANDIDATE,
            static function (array $match): string {
                $address = explode('%', $match[0], 2)[0];

                return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? '[IP]' : $match[0];
            },
            $text,
        ) ?? $text;

        foreach (self::TEXT_PATTERNS as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }

        return $text;
    }
}
