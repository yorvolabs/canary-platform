<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Mail;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Sends one fixed mail through the shop's mail transport, in this process.
 *
 * Uses the transport, not Shopware's MailSender or the mailer: those only queue
 * the mail when the shop has a message bus for mails, which would look like a
 * success. MailResultSubscriber records the result like that of any other mail.
 */
final class TestMailSender
{
    /** Seconds per network step. PHP's default of 60 would block a PHP worker for minutes. */
    private const SOCKET_TIMEOUT = 10;

    /**
     * @param \Closure(): TransportInterface $transport Built when needed: Shopware throws while building it when the mailer settings are invalid.
     */
    public function __construct(
        private readonly \Closure $transport,
        private readonly MailResultSubscriber $results,
    ) {}

    /**
     * Returns false when the shop's transport throws mails away (null://).
     *
     * @throws \Throwable when the mail cannot be sent
     */
    public function send(Address $from, Address $to, string $requestId): bool
    {
        $mail = (new Email())
            ->from($from)
            ->to($to)
            ->subject('Canary test mail')
            ->text(
                "This is a test mail from the Canary plugin of your shop.\n"
                . "It shows that the shop's mail server accepts mails. You can delete it.\n\n"
                . "Request ID: {$requestId}\n",
            );
        // Keeps out-of-office replies away from the shop's address.
        $mail->getHeaders()->addTextHeader('Auto-Submitted', 'auto-generated');

        $timeout = ini_get('default_socket_timeout');
        ini_set('default_socket_timeout', (string) self::SOCKET_TIMEOUT);

        try {
            $sent = ($this->transport)()->send($mail, new Envelope($from, [$to]));
        } finally {
            ini_set('default_socket_timeout', (string) $timeout);
        }

        if ($sent === null) {
            throw new \RuntimeException('The mail was rejected before it was sent');
        }

        return !$this->results->lastMailWasDiscarded();
    }
}
