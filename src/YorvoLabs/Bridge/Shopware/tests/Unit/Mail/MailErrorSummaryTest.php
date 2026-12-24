<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Mail;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Exception\TransportException;
use YorvoLabs\Canary\Bridge\Shopware\Mail\MailErrorSummary;
use YorvoLabs\Canary\Diagnostics\SensitiveValueMasker;

final class MailErrorSummaryTest extends TestCase
{
    private static function summarize(\Throwable $error): string
    {
        return (new MailErrorSummary(new SensitiveValueMasker()))->summarize($error);
    }

    #[Test]
    public function it_keeps_the_cause(): void
    {
        self::assertSame(
            'TransportException: Process failed with exit code 75: postdrop: Permission denied',
            self::summarize(new TransportException("Process failed with exit code 75:\n postdrop:\tPermission denied\n")),
        );
        self::assertSame('RuntimeException (535): x', self::summarize(new \RuntimeException('x', 535)));
    }

    /** @return iterable<string, array{string, string}> */
    public static function secrets(): iterable
    {
        yield 'recipient' => ['550 <jane.doe@example.com>: User unknown', 'jane'];
        yield 'non-ASCII recipient' => ['550 <jürgen@bücher.example>: User unknown', 'jürgen'];
        yield 'non-ASCII domain' => ['550 <jane@bücher.example>: User unknown', 'cher'];
        yield 'invalid UTF-8' => ["550 \xff <jane@example.com>", 'jane'];
        yield 'SMTP username' => ['Failed to authenticate on SMTP server with username "shop-user" using', 'shop-user'];
        yield 'DSN password' => ['Cannot parse smtp://user:p@ss@mail.example.com:25', 'ss@'];
        yield 'DSN user' => ['Cannot parse smtp://user:secret@mail.example.com:25', 'user'];
        yield 'token' => ['oauth failed: ' . str_repeat('aB3-', 10), 'aB3-aB3-'];
        yield 'IP' => ['Connection to 192.0.2.10 refused', '192.0.2.10'];
    }

    #[Test]
    #[DataProvider('secrets')]
    public function it_masks(string $message, string $secret): void
    {
        self::assertStringNotContainsString($secret, self::summarize(new TransportException($message)));
    }

    #[Test]
    public function it_never_uses_the_debug_output_or_previous_exceptions(): void
    {
        $error = new TransportException('failed', 0, new \RuntimeException('Jane Doe'));
        $error->appendDebug('RCPT TO: Jane Doe');

        self::assertSame('TransportException: failed', self::summarize($error));
    }

    #[Test]
    public function it_limits_the_length(): void
    {
        self::assertSame(200, mb_strlen(self::summarize(new TransportException(str_repeat('ä ', 500)))));
    }
}
