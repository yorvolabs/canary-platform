<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Tests\Unit\Queue;

use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use YorvoLabs\Canary\Bridge\Shopware\Queue\MessengerQueueStats;

/**
 * Builds MessengerQueueStats over fake transports, registered the way
 * Symfony's messenger.receiver_locator holds them (name and service ID).
 */
final class FakeTransports
{
    /**
     * @param array<string, int|\Throwable|null> $transports count, an exception the transport throws, or null for a transport that cannot count
     */
    public static function stats(array $transports, string|null $failureTransport = 'failed'): MessengerQueueStats
    {
        $receivers = [];
        foreach ($transports as $name => $count) {
            $receivers[$name] = self::receiver($count);
        }

        $factories = [];
        foreach ($receivers as $name => $receiver) {
            $factories[$name] = static fn(): ReceiverInterface => $receiver;
            $factories['messenger.transport.' . $name] = static fn(): ReceiverInterface => $receiver;
        }

        return new MessengerQueueStats(
            new ServiceLocator($factories),
            $failureTransport !== null ? $receivers[$failureTransport] : null,
        );
    }

    private static function receiver(int|\Throwable|null $count): ReceiverInterface
    {
        if ($count === null) {
            return new class implements ReceiverInterface {
                public function get(): iterable
                {
                    return [];
                }

                public function ack(Envelope $envelope): void {}

                public function reject(Envelope $envelope): void {}
            };
        }

        return new class ($count) implements ReceiverInterface, MessageCountAwareInterface {
            public function __construct(private readonly int|\Throwable $count) {}

            public function get(): iterable
            {
                return [];
            }

            public function ack(Envelope $envelope): void {}

            public function reject(Envelope $envelope): void {}

            public function getMessageCount(): int
            {
                if ($this->count instanceof \Throwable) {
                    throw $this->count;
                }

                return $this->count;
            }
        };
    }
}
