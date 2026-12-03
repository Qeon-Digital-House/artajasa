<?php

namespace Rrq\ArtaJasa\Events;

/**
 * Fired after every call to the ArtaJasa gateway, answered or not.
 *
 * Carries what a request log needs: the body as sent and what came back.
 * The headers (timestamp, signature, acquirerId) are never included, because
 * a signature can be replayed with its timestamp. The body does hold the
 * customer number and, in billInfo, the customer name: store it accordingly.
 */
class RequestCompleted
{
    public function __construct(
        public readonly string $api,
        public readonly string $url,
        public readonly array $body,
        public readonly ?int $statusCode,
        public readonly ?array $response,
        public readonly ?string $error,
        public readonly bool $timeout,
        public readonly int $durationMs,
    ) {}

    public function respCode(): ?string
    {
        $code = $this->response['transId']['respCode'] ?? null;

        return $code === null ? null : (string) $code;
    }
}
