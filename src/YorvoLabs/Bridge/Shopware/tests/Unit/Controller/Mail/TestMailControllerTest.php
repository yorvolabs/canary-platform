<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Controller\Mail;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use YorvoLabs\Canary\Bridge\Shopware\Controller\Mail\TestMailController;
use YorvoLabs\Canary\Bridge\Shopware\Mail\MailErrorSummary;
use YorvoLabs\Canary\Bridge\Shopware\Mail\MailResultSubscriber;
use YorvoLabs\Canary\Bridge\Shopware\Mail\MailSettings;
use YorvoLabs\Canary\Bridge\Shopware\Mail\MailStateStore;
use YorvoLabs\Canary\Bridge\Shopware\Mail\MailTestQuota;
use YorvoLabs\Canary\Bridge\Shopware\Mail\TestMailSender;
use YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Maintenance\InMemorySystemConfigTrait;
use YorvoLabs\Canary\Configuration\Options;
use YorvoLabs\Canary\Diagnostics\SensitiveValueMasker;
use YorvoLabs\Canary\Response\ResponseFactory;

final class TestMailControllerTest extends TestCase
{
    use InMemorySystemConfigTrait;

    private const RECIPIENT = 'ops@recipient.example';

    /** @var list<SentMessage> */
    private array $sent = [];

    private int $transportsBuilt = 0;

    private int|string $timeoutWhileSending = 0;

    /** @var array<string, mixed> */
    private array $config = ['core.basicInformation.email' => 'shop@sender.example'];

    private string $recipient = self::RECIPIENT;

    private int $quotaRows = 1;

    private \Throwable|null $quotaError = null;

    /** @param \Closure(EventDispatcher): TransportInterface|null $transport */
    private function call(\Closure|null $transport = null, Request|null $request = null): Response
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(fn(): int => $this->quotaError !== null ? throw $this->quotaError : $this->quotaRows);
        $connection->method('fetchOne')->willReturn('1200');
        $connection->method('fetchAssociative')->willReturn(false);

        $summary    = new MailErrorSummary(new SensitiveValueMasker());
        $results    = new MailResultSubscriber(new MailStateStore($connection), $summary, new NullLogger());
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($results);

        $transport ??= fn(EventDispatcher $dispatcher): TransportInterface => $this->transport($dispatcher);
        $build = function () use ($transport, $dispatcher): TransportInterface {
            ++$this->transportsBuilt;

            return $transport($dispatcher);
        };

        $controller = new TestMailController(
            new ResponseFactory(),
            Options::fromArray(['CANARY_MAIL_TEST_RECIPIENT' => $this->recipient]),
            new MailSettings($this->inMemorySystemConfig($this->config), new ParameterBag()),
            new MailTestQuota($connection),
            new TestMailSender($build, $results),
            $summary,
        );

        $request ??= Request::create('/canary/mail/test', 'POST');
        $request->attributes->set('_canary_request_id', 'canary-abc');

        return $controller($request);
    }

    private function transport(EventDispatcher $dispatcher, \Throwable|null $error = null): TransportInterface
    {
        $onSend = function (SentMessage $message) use ($error): void {
            $this->timeoutWhileSending = (string) ini_get('default_socket_timeout');
            if ($error !== null) {
                throw $error;
            }
            $this->sent[] = $message;
        };

        return new class ($dispatcher, $onSend) extends AbstractTransport {
            /** @param \Closure(SentMessage): void $onSend */
            public function __construct(EventDispatcher $dispatcher, private readonly \Closure $onSend)
            {
                parent::__construct($dispatcher);
            }

            protected function doSend(SentMessage $message): void
            {
                ($this->onSend)($message);
            }

            public function __toString(): string
            {
                return 'test://';
            }
        };
    }

    /** @return array<string, mixed> */
    private static function data(Response $response): array
    {
        return json_decode((string) $response->getContent(), true)['data'];
    }

    #[Test]
    public function it_sends_the_fixed_mail_to_the_configured_recipient(): void
    {
        $response = $this->call();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('sent', self::data($response)['result']);
        self::assertStringNotContainsString('.example', (string) $response->getContent());

        self::assertCount(1, $this->sent);
        self::assertSame('shop@sender.example', $this->sent[0]->getEnvelope()->getSender()->getAddress());
        self::assertSame([self::RECIPIENT], array_map(static fn($a) => $a->getAddress(), $this->sent[0]->getEnvelope()->getRecipients()));
        self::assertStringContainsString('canary-abc', quoted_printable_decode($this->sent[0]->toString()));
        self::assertStringContainsString('Auto-Submitted: auto-generated', $this->sent[0]->toString());
    }

    #[Test]
    public function it_takes_nothing_from_the_request(): void
    {
        $evil    = ['recipient' => 'evil@attacker.example', 'to' => 'evil@attacker.example', 'subject' => 'evil', 'body' => 'evil'];
        $request = Request::create(
            'https://evil.example/canary/mail/test?' . http_build_query($evil),
            'POST',
            $evil,
            server: ['HTTP_TO' => 'evil@attacker.example', 'HTTP_REFERER' => 'https://evil.example', 'HTTP_USER_AGENT' => 'evil'],
            content: json_encode($evil, JSON_THROW_ON_ERROR),
        );

        self::assertSame(200, $this->call(request: $request)->getStatusCode());
        self::assertCount(1, $this->sent);
        self::assertSame([self::RECIPIENT], array_map(static fn($a) => $a->getAddress(), $this->sent[0]->getEnvelope()->getRecipients()));
        self::assertStringNotContainsStringIgnoringCase('evil', quoted_printable_decode($this->sent[0]->toString()));
    }

    #[Test]
    public function it_reports_a_masked_error_when_sending_fails(): void
    {
        $error    = new TransportException('550 ' . self::RECIPIENT . ' refused for user "x" at smtp://u:secret@mail.example');
        $response = $this->call(fn(EventDispatcher $dispatcher) => $this->transport($dispatcher, $error));

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('failed', self::data($response)['result']);
        self::assertStringContainsString('550 [EMAIL]', self::data($response)['message']);
        self::assertStringNotContainsString('recipient.example', (string) $response->getContent());
        self::assertStringNotContainsString('secret', (string) $response->getContent());
    }

    #[Test]
    public function it_reports_invalid_mailer_settings_as_a_failure(): void
    {
        $response = $this->call(static fn() => throw new \RuntimeException('Invalid mail agent given'));

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('failed', self::data($response)['result']);
    }

    #[Test]
    public function it_limits_the_socket_timeout_only_while_sending(): void
    {
        $before = ini_get('default_socket_timeout');
        $this->call();

        self::assertSame('10', $this->timeoutWhileSending);
        self::assertSame($before, ini_get('default_socket_timeout'));
    }

    #[Test]
    public function it_reports_a_null_transport_as_discarded(): void
    {
        $response = $this->call(static fn(EventDispatcher $dispatcher) => new NullTransport($dispatcher));

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('discarded', self::data($response)['result']);
    }

    #[Test]
    public function it_reports_disabled_delivery_and_does_not_send(): void
    {
        $this->config['core.mailerSettings.disableDelivery'] = true;
        $response = $this->call();

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('disabled', self::data($response)['result']);
        self::assertSame(0, $this->transportsBuilt);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidRecipients(): iterable
    {
        yield 'not set' => [''];
        yield 'no address' => ['ops'];
        yield 'two addresses' => ['a@one.example, b@two.example'];
        yield 'header injection' => ["a@one.example\r\nBcc: b@two.example"];
        yield 'with a name' => ['Ops <a@one.example>'];
    }

    #[Test]
    #[DataProvider('invalidRecipients')]
    public function it_sends_nothing_without_one_valid_recipient(string $recipient): void
    {
        $this->recipient = $recipient;
        $response = $this->call();

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('not_configured', self::data($response)['result']);
        self::assertSame(0, $this->transportsBuilt);
        self::assertStringNotContainsString('.example', (string) $response->getContent());
    }

    #[Test]
    public function it_needs_a_sender_and_falls_back_to_the_mailer_sender_address(): void
    {
        $this->config = [];
        self::assertSame('not_configured', self::data($this->call())['result']);

        $this->config = ['core.mailerSettings.senderAddress' => 'mailer@sender.example'];
        self::assertSame('sent', self::data($this->call())['result']);
        self::assertSame('mailer@sender.example', $this->sent[0]->getEnvelope()->getSender()->getAddress());
    }

    #[Test]
    public function it_refuses_when_the_hourly_limit_is_reached(): void
    {
        $this->quotaRows = 0;
        $response = $this->call();

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('1200', $response->headers->get('Retry-After'));
        self::assertSame(0, $this->transportsBuilt);
    }

    #[Test]
    public function it_sends_nothing_when_the_mail_cannot_be_counted(): void
    {
        $this->quotaError = new \RuntimeException('table missing');
        $response = $this->call();

        self::assertSame(503, $response->getStatusCode());
        self::assertSame(0, $this->transportsBuilt);
        self::assertStringNotContainsString('table missing', (string) $response->getContent());
    }
}
