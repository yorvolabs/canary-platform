<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Mail;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mime\Email;
use YorvoLabs\Canary\Bridge\Shopware\Mail\MailErrorSummary;
use YorvoLabs\Canary\Bridge\Shopware\Mail\MailResultSubscriber;
use YorvoLabs\Canary\Bridge\Shopware\Mail\MailStateStore;
use YorvoLabs\Canary\Diagnostics\SensitiveValueMasker;

/** Sends through real Symfony transports, so the events are the ones a shop fires. */
final class MailResultSubscriberTest extends TestCase
{
    /** @var list<array{string, array<mixed>}> */
    private array $writes = [];

    private function dispatcher(bool $databaseDown = false): EventDispatcher
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAssociative')->willReturn(false);
        $connection->method('executeStatement')->willReturnCallback(
            function (string $sql, array $params = []) use ($databaseDown): int {
                if ($databaseDown) {
                    throw new \RuntimeException('database down');
                }
                if (str_starts_with($sql, 'INSERT')) {
                    $this->writes[] = [$sql, $params];
                }

                return 1;
            },
        );

        // A logger that throws as well: nothing may reach the caller.
        $logger = new class extends AbstractLogger {
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                throw new \RuntimeException('disk full');
            }
        };

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new MailResultSubscriber(
            new MailStateStore($connection),
            new MailErrorSummary(new SensitiveValueMasker()),
            $logger,
        ));

        return $dispatcher;
    }

    private static function transport(EventDispatcher $dispatcher, \Throwable|null $error = null): AbstractTransport
    {
        return new class ($dispatcher, $error) extends AbstractTransport {
            public function __construct(EventDispatcher $dispatcher, private readonly \Throwable|null $error)
            {
                parent::__construct($dispatcher);
            }

            protected function doSend(SentMessage $message): void
            {
                if ($this->error !== null) {
                    throw $this->error;
                }
            }

            public function __toString(): string
            {
                return 'test://';
            }
        };
    }

    private static function mail(): Email
    {
        return (new Email())
            ->from('shop@example.com')
            ->to('jane.doe@example.com')
            ->subject('Order 10042')
            ->text('Dear Jane Doe');
    }

    #[Test]
    public function it_records_a_sent_mail(): void
    {
        self::transport($this->dispatcher())->send(self::mail());

        self::assertCount(1, $this->writes);
        self::assertStringContainsString('last_success_at', $this->writes[0][0]);
    }

    #[Test]
    public function it_records_a_failed_mail_without_customer_data(): void
    {
        $error = new TransportException('550 <jane.doe@example.com>: rejected');

        try {
            self::transport($this->dispatcher(), $error)->send(self::mail());
            self::fail('Expected the transport error');
        } catch (TransportException $e) {
            self::assertSame($error, $e);
        }

        self::assertCount(1, $this->writes);
        self::assertStringContainsString('last_failure_at', $this->writes[0][0]);
        self::assertDoesNotMatchRegularExpression('/jane|doe|10042/i', (string) json_encode($this->writes));
    }

    #[Test]
    public function it_ignores_mails_the_null_transport_discards(): void
    {
        (new NullTransport($this->dispatcher()))->send(self::mail());

        self::assertCount(0, $this->writes);
    }

    #[Test]
    public function it_records_a_mail_sent_after_a_discarded_one(): void
    {
        $dispatcher = $this->dispatcher();

        (new NullTransport($dispatcher))->send(self::mail());
        self::transport($dispatcher)->send(self::mail());

        self::assertCount(1, $this->writes);
    }

    #[Test]
    public function it_never_disturbs_sending(): void
    {
        self::assertNotNull(self::transport($this->dispatcher(databaseDown: true))->send(self::mail()));

        $this->expectExceptionMessage('smtp down');
        self::transport($this->dispatcher(databaseDown: true), new TransportException('smtp down'))->send(self::mail());
    }
}
