<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Tests\Integration\Mail;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Mail\Service\MailService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Messenger\TraceableMessageBus;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use YorvoLabs\Canary\Bridge\Shopware\Mail\MailStateStore;

/**
 * Sends mails through Shopware's mail transport and a real SMTP connection and
 * checks what the mail_delivery check makes of them.
 *
 * In the test environment Shopware's mailer always queues (services_test), so
 * the sending tests call the transport itself, as the queue worker does.
 */
final class MailDeliveryTest extends TestCase
{
    use KernelTestBehaviour;

    private const SETTINGS = ['emailAgent', 'host', 'port', 'encryption', 'username', 'password', 'disableDelivery'];

    /** @var array<string, mixed> */
    private array $previousSettings = [];

    /** @var list<resource> */
    private array $servers = [];

    protected function setUp(): void
    {
        foreach (self::SETTINGS as $name) {
            $this->previousSettings[$name] = $this->systemConfig()->get('core.mailerSettings.' . $name);
        }
        $this->connection()->executeStatement('DELETE FROM ' . MailStateStore::TABLE);
    }

    protected function tearDown(): void
    {
        $this->configure($this->previousSettings);
        $this->connection()->executeStatement('DELETE FROM ' . MailStateStore::TABLE);

        foreach ($this->servers as $server) {
            proc_terminate($server);
            proc_close($server);
        }
    }

    public function testFailedMailsWarnUntilTheNextMailIsSent(): void
    {
        $this->useSmtp(1); // nothing listens on port 1
        self::assertFalse($this->transportSends());
        self::assertSame('pass', $this->check()['status']);
        self::assertFalse($this->transportSends());

        $check = $this->check();
        self::assertSame('warn', $check['status']);
        self::assertSame(2, $check['detail']['failures_since_success']);
        self::assertStringContainsString('Connection could not be established', $check['detail']['last_error']);
        self::assertSame(200, $this->request('/canary/health/ready')->getStatusCode());
        self::assertStringContainsString(
            "\ncanary_health_check_mail_delivery 2\n",
            (string) $this->request('/canary/health/metrics', 'text/plain')->getContent(),
        );

        $this->useSmtp($this->startServer('accept'));
        self::assertTrue($this->transportSends());

        $check = $this->check();
        self::assertSame('pass', $check['status']);
        self::assertSame(0, $check['detail']['failures_since_success']);
        self::assertNotNull($check['detail']['last_success_at']);
        self::assertArrayNotHasKey('last_error', $check['detail']);
    }

    public function testNoCustomerDataIsStoredOrReturned(): void
    {
        $this->useSmtp($this->startServer('reject'));
        self::assertFalse($this->transportSends());
        self::assertFalse($this->transportSends());

        $row = (string) json_encode($this->connection()->fetchAllAssociative('SELECT * FROM ' . MailStateStore::TABLE));
        self::assertStringContainsString('550', $row);
        self::assertStringContainsString('[EMAIL]', $row);

        $output = $row
            . $this->request('/canary/health/ready')->getContent()
            . $this->request('/canary/health/metrics', 'text/plain')->getContent();
        self::assertDoesNotMatchRegularExpression('/jane|doe|10042|customer\.example/i', $output);
    }

    public function testDisabledDeliveryIsNotCounted(): void
    {
        $this->useSmtp(1, ['disableDelivery' => true]);
        $this->mailServiceSends('Hello');

        self::assertSame(0, $this->queuedMails());
        self::assertSame(['no_mail_recorded' => true], $this->check()['detail']);
    }

    public function testTemplateErrorIsNotCounted(): void
    {
        $this->useSmtp(1);
        $this->mailServiceSends('{{ order.broken');

        self::assertSame(0, $this->queuedMails());
        self::assertSame(['no_mail_recorded' => true], $this->check()['detail']);
    }

    private function transportSends(): bool
    {
        $transport = $this->getContainer()->get('mailer.transports');
        self::assertInstanceOf(TransportInterface::class, $transport);

        try {
            $transport->send((new Email())
                ->from('shop@example.com')
                ->to(new Address('jane.doe@customer.example', 'Jane Doe'))
                ->subject('Order 10042')
                ->text('Dear Jane Doe'));

            return true;
        } catch (TransportExceptionInterface) {
            return false;
        }
    }

    private function mailServiceSends(string $content): void
    {
        $mailService = $this->getContainer()->get(MailService::class);
        self::assertInstanceOf(MailService::class, $mailService);

        // @phpstan-ignore argument.type (6.6 needs the salesChannelId key, null included)
        $mailService->send([
            'recipients'     => ['jane.doe@customer.example' => 'Jane Doe'],
            'senderEmail'    => 'shop@example.com',
            'senderName'     => 'Shop',
            'subject'        => 'Order 10042',
            'contentPlain'   => $content,
            'contentHtml'    => $content,
            'salesChannelId' => null,
        ], Context::createDefaultContext());
    }

    /** Mails MailService handed to the mailer. */
    private function queuedMails(): int
    {
        $bus = $this->getContainer()->get('messenger.default_bus');
        self::assertInstanceOf(TraceableMessageBus::class, $bus);

        return count(array_filter(
            $bus->getDispatchedMessages(),
            static fn(array $dispatched): bool => $dispatched['message'] instanceof SendEmailMessage,
        ));
    }

    /** @param array<string, mixed> $extra */
    private function useSmtp(int $port, array $extra = []): void
    {
        $this->configure([
            'emailAgent'      => 'smtp',
            'host'            => '127.0.0.1',
            'port'            => $port,
            'encryption'      => 'null',
            'username'        => null,
            'password'        => null,
            'disableDelivery' => null,
            ...$extra,
        ]);
    }

    /** @param array<string, mixed> $settings */
    private function configure(array $settings): void
    {
        foreach ($settings as $name => $value) {
            $this->systemConfig()->set('core.mailerSettings.' . $name, $value);
        }

        // Shopware builds the mail transport once per kernel.
        KernelLifecycleManager::ensureKernelShutdown();
    }

    private function startServer(string $mode): int
    {
        $server = proc_open([\PHP_BINARY, __DIR__ . '/smtp-server.php', $mode], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($server);
        $this->servers[] = $server;

        return (int) fgets($pipes[1]);
    }

    /** @return array<string, mixed> */
    private function check(): array
    {
        $body = json_decode((string) $this->request('/canary/health/ready')->getContent(), true);

        return array_column($body['checks'], null, 'name')['mail_delivery'];
    }

    private function request(string $path, string $accept = 'application/json'): Response
    {
        $request = Request::create($path);
        $request->headers->set('Authorization', 'Bearer ' . getenv('CANARY_TOKEN_MONITORING'));
        $request->headers->set('Accept', $accept);

        return $this->getKernel()->handle($request, HttpKernelInterface::MAIN_REQUEST, false);
    }

    private function systemConfig(): SystemConfigService
    {
        $service = $this->getContainer()->get(SystemConfigService::class);
        self::assertInstanceOf(SystemConfigService::class, $service);

        return $service;
    }

    private function connection(): Connection
    {
        $service = $this->getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $service);

        return $service;
    }
}
