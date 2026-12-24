<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Diagnostics;

use YorvoLabs\Canary\Bridge\Shopware\Mail\MailSettings;
use YorvoLabs\Canary\Contract\DiagnosticsInterface;
use YorvoLabs\Canary\Diagnostics\DiagnosticsResult;

/**
 * Checks the mail settings Shopware really uses: the mail agent from the admin
 * (core.mailerSettings.emailAgent) when one is set, MAILER_DSN otherwise. See
 * Shopware's MailerTransportLoader and MailSender.
 *
 * Reads settings only and sends nothing; whether mails go out is reported by
 * the mail_delivery health check. Never returns hosts, user names, passwords
 * or the DSN.
 */
final class MailerTransportCheck implements DiagnosticsInterface
{
    private const AGENTS           = ['local', 'smtp', 'smtp+oauth'];
    /** Without senderAddress, which Shopware uses as the SMTP user, the login is skipped. */
    private const OAUTH_SETTINGS   = ['oauthUrl', 'clientId', 'clientSecret', 'senderAddress'];
    private const SENDMAIL_OPTIONS = ['-bs', '-i', '-t'];
    private const NOT_A_TEST       = 'This does not test sending: see the mail_delivery health check';

    public function __construct(
        private readonly string $mailerDsn,
        private readonly MailSettings $settings,
    ) {}

    public function getName(): string
    {
        return 'mailer_transport';
    }

    public function execute(): DiagnosticsResult
    {
        try {
            $agent      = $this->settings->get('emailAgent');
            $disabledBy = $this->settings->disabledBy();

            if ($disabledBy === MailSettings::DISABLED_BY_SETTINGS) {
                return $this->fail('Mail delivery is disabled in the mailer settings: the shop sends no mail');
            }

            if ($disabledBy !== null) {
                return $this->fail('Mail delivery is disabled because the shop is in staging mode');
            }

            return trim($agent) !== '' ? $this->checkAgent($agent) : $this->checkDsn();
        } catch (\Throwable) {
            return $this->fail('The mailer settings cannot be read');
        }
    }

    private function checkAgent(string $agent): DiagnosticsResult
    {
        if (!in_array($agent, self::AGENTS, true)) {
            return $this->fail('The mail agent in the mailer settings is not valid: the shop cannot send mail', ['source' => 'admin']);
        }

        $detail = ['source' => 'admin', 'transport' => $agent];

        if ($agent === 'local') {
            $options = preg_split('/\s+/', trim($this->settings->get('sendMailOptions')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (array_diff($options, self::SENDMAIL_OPTIONS) !== []) {
                return $this->fail('The sendmail options in the mailer settings are not valid: the shop cannot send mail', $detail);
            }
        } elseif (trim($this->settings->get('host')) === '') {
            return $this->fail('The mailer settings have no SMTP host', $detail);
        } elseif ($agent === 'smtp+oauth') {
            $missing = array_filter(self::OAUTH_SETTINGS, fn(string $name): bool => trim($this->settings->get($name)) === '');
            if ($missing !== []) {
                return $this->fail('The mailer settings are incomplete for OAuth, missing: ' . implode(', ', $missing), $detail);
            }
        }

        return $this->pass("Mail agent \"{$agent}\" is set in the mailer settings; MAILER_DSN is not used.", $detail);
    }

    private function checkDsn(): DiagnosticsResult
    {
        $detail = ['source' => 'env'];

        if ($this->mailerDsn === '') {
            return $this->fail('No mail agent is set in the mailer settings and MAILER_DSN is not set', $detail);
        }

        // Only the scheme is reported: the rest can hold credentials.
        if (preg_match('~^([a-z][a-z0-9+.\-]*)(?:://|\()~i', $this->mailerDsn, $match) !== 1) {
            return $this->fail('MAILER_DSN is not a valid DSN', $detail);
        }

        $detail['transport'] = strtolower($match[1]);

        if ($detail['transport'] === 'null') {
            return $this->fail('MAILER_DSN is a null transport: mails are discarded', $detail);
        }

        return $this->pass("MAILER_DSN is used, with the transport \"{$detail['transport']}\".", $detail);
    }

    /** @param array<string, mixed> $detail */
    private function pass(string $message, array $detail): DiagnosticsResult
    {
        return DiagnosticsResult::pass($this->getName(), $message . ' ' . self::NOT_A_TEST, $detail);
    }

    /** @param array<string, mixed> $detail */
    private function fail(string $message, array $detail = []): DiagnosticsResult
    {
        return DiagnosticsResult::fail($this->getName(), $message, $detail);
    }
}
