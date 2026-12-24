<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Controller\Mail;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Attribute\Route;
use YorvoLabs\Canary\Bridge\Shopware\Mail\MailErrorSummary;
use YorvoLabs\Canary\Bridge\Shopware\Mail\MailSettings;
use YorvoLabs\Canary\Bridge\Shopware\Mail\MailTestQuota;
use YorvoLabs\Canary\Bridge\Shopware\Mail\TestMailSender;
use YorvoLabs\Canary\Configuration\Options;
use YorvoLabs\Canary\Response\ResponseFactory;
use YorvoLabs\Canary\Util\Stopwatch;

/**
 * POST {prefix}/mail/test
 *
 * Sends one fixed mail to CANARY_MAIL_TEST_RECIPIENT and reports the result:
 *   sent (200), failed (503), disabled, discarded or not_configured (409).
 * At most MailTestQuota::LIMIT per hour for the whole shop, else 429.
 *
 * Takes nothing from the request: recipient, sender and content cannot be
 * influenced by the caller, so the endpoint cannot be used to send spam. The
 * response never contains an address.
 *
 * Requires MAIL scope token.
 */
#[Route(
    '/mail/test',
    name: 'canary.mail.test',
    methods: ['POST'],
    defaults: ['_routeScope' => ['api'], 'auth_required' => false]
)]
final class TestMailController
{
    public function __construct(
        private readonly ResponseFactory $responseFactory,
        private readonly Options $options,
        private readonly MailSettings $settings,
        private readonly MailTestQuota $quota,
        private readonly TestMailSender $sender,
        private readonly MailErrorSummary $errorSummary,
    ) {}

    public function __invoke(Request $request): Response
    {
        $requestId = $request->attributes->getString('_canary_request_id') ?: $this->responseFactory->generateRequestId();

        try {
            $disabledBy = $this->settings->disabledBy();
            $sender     = $this->settings->sender();
        } catch (\Throwable) {
            return $this->responseFactory->serviceUnavailable('The mailer settings cannot be read', $requestId);
        }

        $to = self::address($this->options->getMailTestRecipient());
        if ($to === null) {
            return $this->result('not_configured', 409, $requestId, 'CANARY_MAIL_TEST_RECIPIENT is not set or is not one valid address');
        }

        if ($disabledBy !== null) {
            return $this->result('disabled', 409, $requestId, $disabledBy === MailSettings::DISABLED_BY_STAGING
                ? 'Mail delivery is disabled because the shop is in staging mode'
                : 'Mail delivery is disabled in the mailer settings');
        }

        $from = self::address($sender);
        if ($from === null) {
            return $this->result('not_configured', 409, $requestId, 'The shop has no valid email address in its basic information or mailer settings');
        }

        try {
            $wait = $this->quota->take();
        } catch (\Throwable) {
            return $this->responseFactory->serviceUnavailable(
                'Test mails cannot be counted, so none is sent. Run bin/console plugin:update YorvoLabsCanary if the plugin was just updated',
                $requestId,
            );
        }

        if ($wait !== null) {
            return $this->responseFactory->tooManyRequests($wait, $requestId);
        }

        $start = Stopwatch::start();

        try {
            $delivered = $this->sender->send($from, $to, $requestId);
        } catch (\Throwable $e) {
            return $this->result('failed', 503, $requestId, $this->errorSummary->summarize($e), Stopwatch::elapsedMs($start));
        }

        return $delivered
            ? $this->result('sent', 200, $requestId, null, Stopwatch::elapsedMs($start))
            : $this->result('discarded', 409, $requestId, 'The shop uses a null:// mail transport, which throws mails away');
    }

    private function result(string $result, int $status, string $requestId, string|null $message, int|null $sendMs = null): Response
    {
        $data = ['result' => $result];
        if ($message !== null) {
            $data['message'] = $message;
        }
        if ($sendMs !== null) {
            $data['send_ms'] = $sendMs;
        }

        return $this->responseFactory->result($data, $status, $requestId);
    }

    private static function address(string $value): Address|null
    {
        try {
            return $value === '' ? null : new Address($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
