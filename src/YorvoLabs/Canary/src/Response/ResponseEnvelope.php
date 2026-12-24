<?php

declare(strict_types=1);

namespace YorvoLabs\Canary\Response;

/**
 * Standard success envelope for all Canary responses.
 *
 * Wire shape:
 * {
 *   "ok": true,
 *   "data": { ... },
 *   "meta": {
 *     "request_id": "canary-3f2a9c1b7e4d8a60",
 *     "duration_ms": 12
 *   }
 * }
 */
final class ResponseEnvelope
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        public readonly array $data,
        public readonly string $requestId,
        public readonly int $durationMs,
        public readonly bool $ok = true,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'ok' => $this->ok,
            'data' => $this->data,
            'meta' => [
                'request_id' => $this->requestId,
                'duration_ms' => $this->durationMs,
            ],
        ];
    }
}
