<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Mail;

use YorvoLabs\Canary\Diagnostics\SensitiveValueMasker;

/**
 * Turns a transport exception into one short line that is safe to store and return.
 *
 * Uses only the exception's class, code and message. Never the debug output,
 * trace or previous exceptions: those can hold the SMTP dialogue and the mail.
 */
final class MailErrorSummary
{
    private const MAX_LENGTH = 200;

    /** Applied in this order, before SensitiveValueMasker::maskText(). */
    private const PATTERNS = [
        // Credentials in a DSN: smtp://user:pass@host
        '~://[^\s/"]*@~u' => '://[REDACTED]@',
        // Symfony: Failed to authenticate on SMTP server with username "..."
        '~\busername "[^"]*"~iu' => 'username "[REDACTED]"',
        // Any address, including non-ASCII ones, which maskText() does not cover.
        '~[^\s<>"\'(),;:\[\]]+@[^\s<>"\'(),;:\[\]]+~u' => '[EMAIL]',
        // API keys and OAuth tokens.
        '~[A-Za-z0-9+_=-]{32,}~' => '[REDACTED]',
    ];

    public function __construct(
        private readonly SensitiveValueMasker $masker,
    ) {}

    public function summarize(\Throwable $error): string
    {
        // Invalid UTF-8 would make the /u patterns fail, and with them the masking.
        $message = mb_scrub($error->getMessage(), 'UTF-8');

        foreach (self::PATTERNS as $pattern => $replacement) {
            $message = preg_replace($pattern, $replacement, $message) ?? '';
        }

        $message = $this->masker->maskText($message);
        $message = trim(preg_replace('~[\s\p{C}]+~u', ' ', $message) ?? '');

        $class = get_debug_type($error);
        $class = substr($class, (int) strrpos('\\' . $class, '\\'));
        $code  = $error->getCode();

        $summary = $class
            . (is_int($code) && $code !== 0 ? ' (' . $code . ')' : '')
            . ($message !== '' ? ': ' . $message : '');

        return mb_strlen($summary, 'UTF-8') > self::MAX_LENGTH
            ? mb_substr($summary, 0, self::MAX_LENGTH - 1, 'UTF-8') . '…'
            : $summary;
    }
}
