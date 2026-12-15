<?php

namespace CoderStudios\DoInterview\Events;

use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Sessions\EndReason;
use CoderStudios\DoInterview\Support\Money;
use Illuminate\Queue\SerializesModels;

/**
 * A session is over without having been an interview: the gate would not reserve it, the provider
 * never started it, the same person started another, or its interview was deleted while it ran.
 * Fired once for a session, and never for one that SessionCompleted was fired for. No feedback
 * is written for it.
 *
 * It arrives for every session row, so a host that gives back what `reserve()` held must cope
 * with a session it never reserved (its own `reserve()` threw). A session that was replaced or
 * deleted did run, and cost money: `secondsUsed` says for how long.
 */
final class SessionAbandoned
{
    use SerializesModels;

    public function __construct(
        public Session $session,
        public EndReason $reason,
        /** Zero when the session never started. */
        public int $secondsUsed,
        /** An estimate of what the voice provider will bill. Null when it never started or the driver could not say. */
        public ?Money $providerCost,
    ) {}
}
