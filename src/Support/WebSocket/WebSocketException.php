<?php

namespace CoderStudios\DoInterview\Support\WebSocket;

use RuntimeException;

/**
 * A WebSocket could not be opened or used. Messages are safe to log: they never include a request
 * header, so never a key, and never the content of a message.
 */
final class WebSocketException extends RuntimeException
{
    /**
     * @param  int|null  $httpStatus  The server's answer to the opening request, when it refused to upgrade
     */
    public function __construct(string $message, public readonly ?int $httpStatus = null)
    {
        parent::__construct($message);
    }
}
