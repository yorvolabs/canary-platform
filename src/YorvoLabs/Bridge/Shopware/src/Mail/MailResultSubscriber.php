<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Mail;

use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Mailer\Event\FailedMessageEvent;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\Event\SentMessageEvent;

/**
 * Records whether the mails the shop sends reach the mail server.
 *
 * Uses Symfony's transport events, not Shopware's MailSentEvent and
 * MailErrorEvent. They fire where the mail is handed over, in the web request
 * or in the queue worker, so disabled delivery, mails that are only queued and
 * template errors are never counted.
 *
 * Runs during checkout: it must never throw, and it must not depend on
 * services that can fail to build, such as Options with an invalid setting.
 */
final class MailResultSubscriber implements EventSubscriberInterface
{
    /** Before Shopware's FailedMessageSubscriber, which writes to the database and can throw. */
    private const PRIORITY = 1000;

    /** NullTransport discards the mail but reports it as sent. */
    private bool $discarded = false;

    public function __construct(
        private readonly MailStateStore $store,
        private readonly MailErrorSummary $errorSummary,
        private readonly LoggerInterface $logger,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            MessageEvent::class       => ['onMessage', self::PRIORITY],
            SentMessageEvent::class   => ['onSent', self::PRIORITY],
            FailedMessageEvent::class => ['onFailed', self::PRIORITY],
        ];
    }

    /** Fired by the transport right before it sends; the result events do not name the transport. */
    public function onMessage(MessageEvent $event): void
    {
        if (!$event->isQueued()) {
            $this->discarded = str_starts_with($event->getTransport(), 'null://');
        }
    }

    /** Whether the last mail sent in this process went to null:// and was thrown away. */
    public function lastMailWasDiscarded(): bool
    {
        return $this->discarded;
    }

    public function onSent(SentMessageEvent $event): void
    {
        if ($this->discarded) {
            return;
        }

        $this->guard(fn() => $this->store->recordSuccess());
    }

    public function onFailed(FailedMessageEvent $event): void
    {
        $this->guard(fn() => $this->store->recordFailure($this->errorSummary->summarize($event->getError())));
    }

    /** @param \Closure(): void $record */
    private function guard(\Closure $record): void
    {
        try {
            $record();
        } catch (\Throwable $e) {
            try {
                $this->logger->warning('Canary could not record a mail result.', ['error' => get_debug_type($e)]);
            } catch (\Throwable) {
                // Sending mail matters more than recording it.
            }
        }
    }
}
