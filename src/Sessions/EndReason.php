<?php

namespace CoderStudios\DoInterview\Sessions;

/**
 * Why a session ended. The values are stored as they are and hosts read them, so don't rename one.
 */
enum EndReason: string
{
    /** The person ended it. */
    case Finished = 'finished';

    /** The time allowed ran out. */
    case TimeLimit = 'time_limit';

    case ConnectionLost = 'connection_lost';

    /** The provider never opened a session. */
    case FailedToStart = 'failed_to_start';

    /** The same person started another session, which ended this one. */
    case Replaced = 'replaced';

    /** The interview's content was deleted while the session was running. */
    case Deleted = 'deleted';

    /** The host's gate would not reserve the session, so the provider was never asked for one. */
    case Refused = 'refused';

    /**
     * Whether a session that ended this way was an interview: it ran, and feedback on it is owed.
     * These fire SessionCompleted. Every other reason fires SessionAbandoned.
     */
    public function completed(): bool
    {
        return match ($this) {
            self::Finished, self::TimeLimit, self::ConnectionLost => true,
            self::FailedToStart, self::Replaced, self::Deleted, self::Refused => false,
        };
    }

    /** Whether the provider was never running a session: nothing was used and nothing is billed. */
    public function neverStarted(): bool
    {
        return $this === self::FailedToStart || $this === self::Refused;
    }

    /**
     * The reason a page may give for the end of its own session. A page can say that the person
     * finished or that the connection dropped. Every other reason is decided on the server.
     */
    public static function fromPage(mixed $claimed): self
    {
        return $claimed === self::ConnectionLost->value ? self::ConnectionLost : self::Finished;
    }
}
