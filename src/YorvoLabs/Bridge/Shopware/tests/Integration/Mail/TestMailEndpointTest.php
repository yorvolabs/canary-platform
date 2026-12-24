<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Tests\Integration\Mail;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use YorvoLabs\Canary\Bridge\Shopware\Mail\MailStateStore;
use YorvoLabs\Canary\Bridge\Shopware\Mail\MailTestQuota;

/**
 * POST {prefix}/mail/test against a real SMTP connection and the real limit.
 *
 * Shopware's test environment always queues mails, so these tests also show
 * that the endpoint sends itself instead of queueing.
 */
final class TestMailEndpointTest extends TestCase
{
    use KernelTestBehaviour;

    private const RECIPIENT = 'ops@recipient.example';

    private const SETTINGS = [
        'core.mailerSettings.emailAgent', 'core.mailerSettings.host', 'core.mailerSettings.port',
        'core.mailerSettings.encryption', 'core.mailerSettings.username', 'core.mailerSettings.password',
        'core.mailerSettings.disableDelivery', 'core.basicInformation.email',
        'YorvoLabsCanary.config.mailTestRecipient',
    ];

    /** @var array<string, mixed> */
    private array $previous = [];

    /** @var list<resource> */
    private array $servers = [];

    private string $log;

    protected function setUp(): void
    {
        foreach (self::SETTINGS as $key) {
            $this->previous[$key] = $this->systemConfig()->get($key);
        }
        $this->log = (string) tempnam(sys_get_temp_dir(), 'smtp');
        $this->reset();
    }

    protected function tearDown(): void
    {
        $this->configure($this->previous);
        $this->reset();
        foreach ($this->servers as $server) {
            proc_terminate($server);
            proc_close($server);
        }
        unlink($this->log);
    }

    public function testItSendsOnlyToTheConfiguredRecipient(): void
    {
        $this->useSmtp($this->startServer('accept'));

        $evil     = ['recipient' => 'evil@attacker.example', 'to' => 'evil@attacker.example', 'subject' => 'evil'];
        $response = $this->post('/canary/mail/test?' . http_build_query($evil), json_encode($evil, JSON_THROW_ON_ERROR));

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('sent', self::data($response)['result']);
        self::assertStringNotContainsString('.example', (string) $response->getContent());

        $smtp = (string) file_get_contents($this->log);
        self::assertSame(1, preg_match_all('/^RCPT TO:/m', $smtp));
        self::assertStringContainsString('RCPT TO:<' . self::RECIPIENT . '>', $smtp);
        self::assertStringContainsString('MAIL FROM:<shop@sender.example>', $smtp);
        self::assertStringNotContainsString('evil', $smtp);
        self::assertSame(0, $this->failures());
    }

    public function testFailuresAreReportedAndCountForMailDelivery(): void
    {
        $this->useSmtp($this->startServer('reject'));

        foreach ([1, 2] as $failures) {
            $response = $this->post();
            self::assertSame(503, $response->getStatusCode());
            self::assertSame('failed', self::data($response)['result']);
            self::assertStringContainsString('550', self::data($response)['message']);
            self::assertStringNotContainsString('recipient.example', (string) $response->getContent());
            self::assertSame($failures, $this->failures());
        }

        $this->useSmtp($this->startServer('accept'));
        self::assertSame(200, $this->post()->getStatusCode());
        self::assertSame(0, $this->failures());
    }

    public function testInvalidMailerSettingsAreAFailureAndNotAnError500(): void
    {
        $this->useSmtp(1, ['core.mailerSettings.emailAgent' => 'pigeon']);
        $response = $this->post();

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('failed', self::data($response)['result']);
    }

    public function testNothingIsSentWhenDisabledOrNotConfigured(): void
    {
        $port = $this->startServer('accept');

        $this->useSmtp($port, ['core.mailerSettings.disableDelivery' => true]);
        self::assertSame([409, 'disabled'], $this->outcome());

        $this->useSmtp($port, ['YorvoLabsCanary.config.mailTestRecipient' => null]);
        self::assertSame([409, 'not_configured'], $this->outcome());

        self::assertSame('', file_get_contents($this->log));
        self::assertFalse($this->connection()->fetchOne('SELECT sent FROM ' . MailTestQuota::TABLE));
    }

    public function testNullTransportIsReportedAsDiscarded(): void
    {
        if (!str_starts_with((string) getenv('MAILER_DSN'), 'null://')) {
            self::markTestSkipped('Needs MAILER_DSN=null://null');
        }

        $this->useSmtp(1, ['core.mailerSettings.emailAgent' => null]);
        self::assertSame([409, 'discarded'], $this->outcome());
    }

    public function testTheHourlyLimitHoldsAndEnds(): void
    {
        $this->useSmtp($this->startServer('accept'));

        for ($i = 0; $i < MailTestQuota::LIMIT; ++$i) {
            self::assertSame(200, $this->post()->getStatusCode());
        }

        $response = $this->post();
        self::assertSame(429, $response->getStatusCode());
        self::assertEqualsWithDelta(3600, (int) $response->headers->get('Retry-After'), 60);
        self::assertSame(MailTestQuota::LIMIT, preg_match_all('/^RCPT TO:/m', (string) file_get_contents($this->log)));

        $this->connection()->executeStatement('UPDATE ' . MailTestQuota::TABLE . ' SET window_started_at = UTC_TIMESTAMP() - INTERVAL 1 HOUR');
        self::assertSame(200, $this->post()->getStatusCode());
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT sent FROM ' . MailTestQuota::TABLE));
    }

    public function testOnlyAPostWithTheMailOrAdminTokenIsAccepted(): void
    {
        $this->useSmtp($this->startServer('accept'));

        self::assertSame(401, $this->post(token: '')->getStatusCode());
        foreach (['MONITORING', 'CACHE', 'DEPLOY', 'DIAGNOSTICS'] as $scope) {
            self::assertSame(403, $this->post(token: (string) getenv('CANARY_TOKEN_' . $scope))->getStatusCode(), $scope);
        }
        self::assertSame(403, $this->request('GET', '/canary/diag/logs', (string) getenv('CANARY_TOKEN_MAIL'))->getStatusCode());
        self::assertSame('', file_get_contents($this->log));

        self::assertSame(200, $this->post(token: (string) getenv('CANARY_TOKEN_ADMIN'))->getStatusCode());
    }

    public function testTheRecipientIsMaskedInDiagnostics(): void
    {
        $this->useSmtp(1);
        $body = (string) $this->request('GET', '/canary/diag/config', (string) getenv('CANARY_TOKEN_DIAGNOSTICS'))->getContent();

        self::assertStringContainsString('mailTestRecipient', $body);
        self::assertStringNotContainsString('recipient.example', $body);
    }

    /** @return array{int, string} */
    private function outcome(): array
    {
        $response = $this->post();

        return [$response->getStatusCode(), self::data($response)['result']];
    }

    /** @return array<string, mixed> */
    private static function data(Response $response): array
    {
        return json_decode((string) $response->getContent(), true)['data'];
    }

    private function failures(): int
    {
        return (int) $this->connection()->fetchOne('SELECT failures_since_success FROM ' . MailStateStore::TABLE);
    }

    private function reset(): void
    {
        $this->connection()->executeStatement('DELETE FROM ' . MailStateStore::TABLE);
        $this->connection()->executeStatement('DELETE FROM ' . MailTestQuota::TABLE);
    }

    /** @param array<string, mixed> $extra */
    private function useSmtp(int $port, array $extra = []): void
    {
        $this->configure([
            'core.mailerSettings.emailAgent'           => 'smtp',
            'core.mailerSettings.host'                 => '127.0.0.1',
            'core.mailerSettings.port'                 => $port,
            'core.mailerSettings.encryption'           => 'null',
            'core.mailerSettings.username'             => null,
            'core.mailerSettings.password'             => null,
            'core.mailerSettings.disableDelivery'      => null,
            'core.basicInformation.email'              => 'shop@sender.example',
            'YorvoLabsCanary.config.mailTestRecipient' => self::RECIPIENT,
            ...$extra,
        ]);
    }

    /** @param array<string, mixed> $settings */
    private function configure(array $settings): void
    {
        foreach ($settings as $key => $value) {
            $this->systemConfig()->set($key, $value);
        }

        // Shopware builds the mail transport, and Canary its options, once per kernel.
        KernelLifecycleManager::ensureKernelShutdown();
    }

    private function startServer(string $mode): int
    {
        $server = proc_open([\PHP_BINARY, __DIR__ . '/smtp-server.php', $mode, $this->log], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($server);
        $this->servers[] = $server;

        return (int) fgets($pipes[1]);
    }

    private function post(string $path = '/canary/mail/test', string $content = '', string|null $token = null): Response
    {
        return $this->request('POST', $path, $token ?? (string) getenv('CANARY_TOKEN_MAIL'), $content);
    }

    private function request(string $method, string $path, string $token, string $content = ''): Response
    {
        $request = Request::create($path, $method, content: $content);
        $request->headers->set('Content-Type', 'application/json');
        if ($token !== '') {
            $request->headers->set('Authorization', 'Bearer ' . $token);
        }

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
