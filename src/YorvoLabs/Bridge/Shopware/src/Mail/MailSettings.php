<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Mail;

use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

/**
 * The mail settings Shopware uses, read the way its MailSender and MailService do.
 */
final class MailSettings
{
    public const DISABLED_BY_SETTINGS = 'settings';
    public const DISABLED_BY_STAGING  = 'staging';

    private const STAGING_PARAMETER = 'shopware.staging.mailing.disable_delivery';

    public function __construct(
        private readonly SystemConfigService $systemConfig,
        private readonly ParameterBagInterface $parameters,
    ) {}

    /** A value of core.mailerSettings.*; empty when it is not set. */
    public function get(string $name): string
    {
        return $this->read('core.mailerSettings.' . $name);
    }

    /** What stops the shop from sending mail (DISABLED_BY_*), or null when nothing does. */
    public function disabledBy(): string|null
    {
        if ($this->systemConfig->get('core.mailerSettings.disableDelivery')) {
            return self::DISABLED_BY_SETTINGS;
        }

        // Newer Shopware versions stop mails in staging mode, unless configured otherwise.
        $staging = $this->systemConfig->get('core.staging')
            && $this->parameters->has(self::STAGING_PARAMETER)
            && $this->parameters->get(self::STAGING_PARAMETER);

        return $staging ? self::DISABLED_BY_STAGING : null;
    }

    /** The sender of the shop's mails: its email address, else the mailer's sender address. */
    public function sender(): string
    {
        return trim($this->read('core.basicInformation.email')) ?: trim($this->get('senderAddress'));
    }

    private function read(string $key): string
    {
        $value = $this->systemConfig->get($key);

        return is_scalar($value) ? (string) $value : '';
    }
}
