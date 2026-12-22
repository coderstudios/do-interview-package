<?php

namespace CoderStudios\DoInterview\Sessions;

/**
 * The note the interviewer is given shortly before a session's time runs out, so that it lets the
 * candidate finish, asks nothing new and closes the interview before the hard stop.
 *
 * The page sends it once, as silent context: the interviewer is not asked to say it. A session no
 * longer than the lead time gets no warning, because it would arrive at the start.
 */
final class TimeWarning
{
    private function __construct(
        public readonly int $secondsBeforeEnd,
        public readonly string $message,
    ) {}

    /** The warning for a session of this many seconds, or null when it gets none. */
    public static function forSession(int $sessionSeconds): ?self
    {
        $lead = max(0, (int) config('do-interview.session.warn_seconds_before_end', 60));

        if ($lead === 0 || $sessionSeconds <= $lead) {
            return null;
        }

        return new self($lead, self::message($lead));
    }

    /** @return array{seconds_before_end: int, message: string} */
    public function toArray(): array
    {
        return ['seconds_before_end' => $this->secondsBeforeEnd, 'message' => $this->message];
    }

    private static function message(int $lead): string
    {
        $left = match (true) {
            $lead === 60 => 'one minute',
            $lead % 60 === 0 => intdiv($lead, 60).' minutes',
            default => $lead.' seconds',
        };

        return "About {$left} of the interview is left. Let the candidate finish the answer they are giving now, without interrupting them. "
            .'Do not ask another main question or a follow-up. When they have finished, go straight to your closing and end the interview.';
    }
}
