<?php

namespace CoderStudios\DoInterview\Voice;

use RuntimeException;

/**
 * The transcript could not be saved. A database error quotes the values it was given, and here
 * those are a person's words, so this exception stands in for it and carries none of them.
 */
final class TranscriptStorageException extends RuntimeException
{
    public static function couldNotSave(string $sessionId, string|int|null $code): self
    {
        return new self("Could not save transcript turns for session {$sessionId} (database error {$code}).");
    }
}
