<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Bridge\Shopware\Queue;

use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * Counts the messages in every Symfony Messenger transport, the way
 * `bin/console messenger:stats` does, so it works for any transport that can
 * count (Doctrine, Redis, AMQP, ...), not only the Doctrine table.
 *
 * Pending = messages ready to be consumed in every transport except the
 * failure transport; failed = messages in the failure transport (Shopware:
 * "failed"). Transports that cannot count (e.g. sync://) are listed with
 * a count of null and add nothing.
 *
 * collect() throws QueueStatsUnavailableException when a transport cannot be
 * read: callers must not treat that as an empty queue.
 */
class MessengerQueueStats
{
    private const TRANSPORT_SERVICE_PREFIX = 'messenger.transport.';

    /**
     * @param ServiceProviderInterface<mixed> $receiverLocator  messenger.receiver_locator
     * @param object|null                     $failureTransport messenger.failure_transports.default, if configured
     */
    public function __construct(
        private readonly ServiceProviderInterface $receiverLocator,
        private readonly object|null $failureTransport = null,
    ) {}

    /**
     * @throws QueueStatsUnavailableException
     */
    public function collect(): QueueSnapshot
    {
        $transports = [];
        $failureName = null;
        $pending = 0;
        $failed = 0;

        foreach ($this->receiverNames() as $name) {
            try {
                $receiver = $this->receiverLocator->get($name);
                $count = $receiver instanceof MessageCountAwareInterface ? $receiver->getMessageCount() : null;
            } catch (\Throwable $e) {
                throw new QueueStatsUnavailableException(sprintf('Transport "%s" cannot be read: %s', $name, $e->getMessage()), $e);
            }

            $isFailure = $this->failureTransport !== null ? $receiver === $this->failureTransport : $name === 'failed';
            if ($isFailure) {
                $failureName = $name;
            }

            $transports[$name] = $count;
            if ($count === null) {
                continue;
            }
            if ($isFailure) {
                $failed += $count;
            } else {
                $pending += $count;
            }
        }

        return new QueueSnapshot($pending, $failed, $transports, $failureName);
    }

    /**
     * The locator holds every transport twice: under its name ("async") and its
     * service ID ("messenger.transport.async"). Keep the name.
     *
     * @return list<string>
     */
    private function receiverNames(): array
    {
        $keys  = array_map('strval', array_keys($this->receiverLocator->getProvidedServices()));
        $names = [];

        foreach ($keys as $key) {
            if (str_starts_with($key, self::TRANSPORT_SERVICE_PREFIX)
                && in_array(substr($key, strlen(self::TRANSPORT_SERVICE_PREFIX)), $keys, true)) {
                continue;
            }
            $names[] = $key;
        }

        sort($names);

        return $names;
    }
}
