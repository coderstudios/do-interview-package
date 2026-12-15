<?php

namespace CoderStudios\DoInterview\Sessions;

use RuntimeException;

/**
 * A gate's `reserve()` throws this to refuse a session it had allowed a moment before. The reason
 * is shown to the person, so write it for them and put nothing private in it.
 */
final class SessionRefused extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('The gate refused to reserve the session.');
    }
}
