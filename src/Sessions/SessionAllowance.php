<?php

namespace CoderStudios\DoInterview\Sessions;

use CoderStudios\DoInterview\Brief\InterviewBrief;
use CoderStudios\DoInterview\Models\Interview;

/**
 * How many seconds a session may run. This is the only place that decides it.
 */
final class SessionAllowance
{
    /**
     * The spike. It asks no gate: it has its own switch, its own middleware and this limit, and it
     * runs a fixed scenario that nobody is charged for.
     */
    public function seconds(InterviewBrief $brief): int
    {
        $limit = (int) config('do-interview.spike.max_seconds', 300);

        return max(1, min($limit, $brief->durationMinutes * 60));
    }

    /**
     * A session on an interview runs for what the gate granted. It is never longer than the
     * minutes the interview's questions were planned for, never longer than the host's ceiling,
     * which no grant can lift, and never shorter than a minute.
     *
     * Without a grant this is the most the session could be, for a page to show before Start.
     */
    public function forInterview(Interview $interview, ?GateResult $grant = null): int
    {
        $ceiling = max(60, (int) config('do-interview.session.max_seconds', 1800));
        $seconds = min($ceiling, $interview->minutes * 60);

        return max(60, $grant === null ? $seconds : min($seconds, $grant->seconds));
    }

    /**
     * The minutes an interview is set up with, from what the gate granted at intake: the brief is
     * planned for this length. Never more than was asked for.
     */
    public function minutes(int $requestedMinutes, GateResult $grant): int
    {
        return max(1, min($requestedMinutes, (int) ceil($grant->seconds / 60)));
    }
}
