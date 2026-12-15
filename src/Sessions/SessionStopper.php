<?php

namespace CoderStudios\DoInterview\Sessions;

use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Voice\VoiceManager;
use CoderStudios\DoInterview\Voice\VoiceProviderException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Ends sessions from the server. A session has two things to end: our record of it, and the
 * provider's own session, which is the one that costs money. The record can be ended by the page;
 * the provider's session is only known to be closed when the provider has told the server so.
 */
final class SessionStopper
{
    public function __construct(private readonly VoiceManager $voices) {}

    /** Seconds after a deadline before the server steps in, so the page's own close arrives first. */
    public static function graceSeconds(): int
    {
        return max(0, (int) config('do-interview.stop.grace_seconds', 15));
    }

    /**
     * End the record, if it is still open, and close the provider's session. Returns false when
     * the provider's session could not be confirmed closed, so the caller can try again later.
     */
    public function stop(Session $session, EndReason $reason): bool
    {
        $session->end($reason);

        return $this->closeAtProvider($session);
    }

    /**
     * Close the provider's session, unless it is already known to be closed. Never throws: a
     * failure is logged, and the row is left for the next attempt.
     */
    public function closeAtProvider(Session $session): bool
    {
        if (! $session->mayBeRunningAtProvider()) {
            return true;
        }

        try {
            $this->voices->driver($session->provider)->endSession((string) $session->provider_session_id);
        } catch (Throwable $e) {
            // The message of a provider exception is safe to log. Anything else is named by class only.
            Log::warning('do-interview.stop.failed', [
                'session' => $session->id,
                'provider' => $session->provider,
                'error' => $e instanceof VoiceProviderException ? $e->getMessage() : $e::class,
            ]);

            return false;
        }

        $session->markProviderClosed();

        return true;
    }
}
