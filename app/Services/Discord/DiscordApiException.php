<?php

namespace App\Services\Discord;

use RuntimeException;
use Throwable;

class DiscordApiException extends RuntimeException
{
    /**
     * @param  bool  $outcomeUnknown  Discord may have acted on the request even though it failed
     * @param  int|null  $retryAfter  seconds to wait when rate limited
     */
    public function __construct(
        string $message,
        public readonly int $status,
        public readonly bool $outcomeUnknown = false,
        public readonly ?int $retryAfter = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $previous);
    }
}
