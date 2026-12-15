<?php

namespace CoderStudios\DoInterview\Voice;

use RuntimeException;

/**
 * A voice provider could not start or serve a session. Messages are safe to log: they never
 * include credentials, and they never include the brief or the user's words.
 */
class VoiceProviderException extends RuntimeException
{
    /**
     * The HTTP status the provider answered a refused start with (0 when it could not be reached).
     * Safe to log, unlike the message, which can carry the provider's own words.
     */
    public ?int $status = null;

    public static function missingCredentials(string $provider): self
    {
        return new self("The {$provider} voice provider has no API key configured.");
    }

    public static function missingOffer(string $provider): self
    {
        return new self("The {$provider} voice provider needs the browser's SDP offer.");
    }

    public static function requestFailed(string $provider, int $status, ?string $detail): self
    {
        $e = new self(trim("The {$provider} voice provider refused the session (HTTP {$status}). ".($detail ?? '')));
        $e->status = $status;

        return $e;
    }

    public static function endFailed(string $provider, string $detail): self
    {
        return new self("The {$provider} voice provider did not confirm that the session ended. {$detail}");
    }

    public static function unexpectedResponse(string $provider): self
    {
        return new self("The {$provider} voice provider returned a response without a session ID or SDP answer.");
    }
}
