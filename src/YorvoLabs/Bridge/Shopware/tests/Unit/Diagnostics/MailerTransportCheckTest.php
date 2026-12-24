<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Diagnostics;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use YorvoLabs\Canary\Bridge\Shopware\Diagnostics\MailerTransportCheck;
use YorvoLabs\Canary\Bridge\Shopware\Mail\MailSettings;
use YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Maintenance\InMemorySystemConfigTrait;
use YorvoLabs\Canary\Diagnostics\DiagnosticsResult;

final class MailerTransportCheckTest extends TestCase
{
    use InMemorySystemConfigTrait;

    private const DSN = 'smtp://dsn-user:dsn-pass@dsn-host.example:587';

    private const OAUTH = [
        'emailAgent'    => 'smtp+oauth',
        'host'          => 'agent-host.example',
        'oauthUrl'      => 'https://agent-login.example/token',
        'clientId'      => 'agent-client',
        'clientSecret'  => 'agent-secret',
        'senderAddress' => 'agent@shop.example',
    ];

    /**
     * @param array<string, mixed> $mailer     core.mailerSettings.*
     * @param array<string, mixed> $config     other system config
     * @param array<string, bool>  $parameters
     */
    private function check(string $dsn, array $mailer = [], array $config = [], array $parameters = []): DiagnosticsResult
    {
        foreach ($mailer as $key => $value) {
            $config['core.mailerSettings.' . $key] = $value;
        }

        return (new MailerTransportCheck($dsn, new MailSettings($this->inMemorySystemConfig($config), new ParameterBag($parameters))))->execute();
    }

    #[Test]
    public function it_has_a_stable_name(): void
    {
        self::assertSame('mailer_transport', $this->check('')->name);
    }

    /** @return iterable<string, array{string, string}> */
    public static function usableDsns(): iterable
    {
        yield 'smtp' => [self::DSN, 'smtp'];
        yield 'sendmail' => ['sendmail://default', 'sendmail'];
        yield 'provider' => ['ses+api://key:secret@default', 'ses+api'];
        yield 'failover' => ['failover(smtp://a:b@one.example smtp://c:d@two.example)', 'failover'];
    }

    #[Test]
    #[DataProvider('usableDsns')]
    public function it_passes_with_a_usable_dsn_when_no_agent_is_set(string $dsn, string $transport): void
    {
        $result = $this->check($dsn);

        self::assertTrue($result->pass);
        self::assertSame(['source' => 'env', 'transport' => $transport], $result->detail);
        self::assertStringContainsString('does not test sending', (string) $result->message);
    }

    /** @return iterable<string, array{string}> */
    public static function unusableDsns(): iterable
    {
        yield 'empty' => [''];
        yield 'null' => ['null://null'];
        yield 'null with another host' => ['null://default'];
        yield 'no scheme' => ['secret-host.example'];
    }

    #[Test]
    #[DataProvider('unusableDsns')]
    public function it_fails_with_an_unusable_dsn_when_no_agent_is_set(string $dsn): void
    {
        $result = $this->check($dsn);

        self::assertFalse($result->pass);
        self::assertStringNotContainsString('secret', json_encode($result->toArray(), JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function usableAgents(): iterable
    {
        yield 'local' => [['emailAgent' => 'local'], 'local'];
        yield 'local with options' => [['emailAgent' => 'local', 'sendMailOptions' => '-t  -i'], 'local'];
        yield 'smtp' => [['emailAgent' => 'smtp', 'host' => 'mail.example'], 'smtp'];
        yield 'oauth' => [self::OAUTH, 'smtp+oauth'];
    }

    /** @param array<string, mixed> $mailer */
    #[Test]
    #[DataProvider('usableAgents')]
    public function it_uses_the_admin_agent_instead_of_the_dsn(array $mailer, string $agent): void
    {
        $result = $this->check('null://null', $mailer);

        self::assertTrue($result->pass);
        self::assertSame(['source' => 'admin', 'transport' => $agent], $result->detail);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function unusableAgents(): iterable
    {
        yield 'unknown agent' => [['emailAgent' => 'pigeon']];
        yield 'invalid sendmail option' => [['emailAgent' => 'local', 'sendMailOptions' => '-t -X/tmp/log']];
        yield 'smtp without host' => [['emailAgent' => 'smtp']];
        yield 'oauth without host' => [['host' => ''] + self::OAUTH];
        yield 'oauth without token url' => [['oauthUrl' => ''] + self::OAUTH];
        yield 'oauth without client id' => [['clientId' => ''] + self::OAUTH];
        yield 'oauth without client secret' => [['clientSecret' => ''] + self::OAUTH];
        yield 'oauth without sender address' => [['senderAddress' => ' '] + self::OAUTH];
    }

    /** @param array<string, mixed> $mailer */
    #[Test]
    #[DataProvider('unusableAgents')]
    public function it_fails_with_an_unusable_admin_agent_although_the_dsn_is_fine(array $mailer): void
    {
        self::assertFalse($this->check(self::DSN, $mailer)->pass);
    }

    #[Test]
    public function it_names_the_missing_oauth_settings_but_no_values(): void
    {
        $result = $this->check(self::DSN, ['oauthUrl' => '', 'senderAddress' => ''] + self::OAUTH);

        self::assertStringEndsWith('missing: oauthUrl, senderAddress', (string) $result->message);
        self::assertStringNotContainsString('agent', json_encode($result->toArray(), JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function it_fails_when_delivery_is_disabled(): void
    {
        $result = $this->check(self::DSN, ['disableDelivery' => true]);

        self::assertFalse($result->pass);
        self::assertStringContainsString('disabled', (string) $result->message);
    }

    #[Test]
    public function it_fails_in_staging_mode_only_when_shopware_stops_mails_there(): void
    {
        $staging   = ['core.staging' => true];
        $parameter = 'shopware.staging.mailing.disable_delivery';

        self::assertFalse($this->check(self::DSN, config: $staging, parameters: [$parameter => true])->pass);
        self::assertTrue($this->check(self::DSN, config: $staging, parameters: [$parameter => false])->pass);
        self::assertTrue($this->check(self::DSN, config: $staging)->pass);
        self::assertTrue($this->check(self::DSN, parameters: [$parameter => true])->pass);
    }

    #[Test]
    public function it_never_returns_settings(): void
    {
        $result = $this->check(self::DSN, [
            'emailAgent' => 'smtp',
            'host'       => 'agent-host.example',
            'username'   => 'agent-user',
            'password'   => 'agent-pass',
        ]);
        $output = json_encode([$result->toArray(), $this->check(self::DSN)->toArray()], JSON_THROW_ON_ERROR);

        foreach (['dsn-', 'agent-', 'example'] as $secret) {
            self::assertStringNotContainsString($secret, $output);
        }
    }

    #[Test]
    public function it_fails_without_details_when_the_settings_cannot_be_read(): void
    {
        $config = $this->createStub(SystemConfigService::class);
        $config->method('get')->willThrowException(new \RuntimeException('db-secret'));

        $result = (new MailerTransportCheck(self::DSN, new MailSettings($config, new ParameterBag())))->execute();

        self::assertFalse($result->pass);
        self::assertStringNotContainsString('db-secret', (string) $result->message);
    }
}
