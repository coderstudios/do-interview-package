<?php

namespace CoderStudios\DoInterview\Events;

use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Sessions\EndReason;
use CoderStudios\DoInterview\Support\Money;
use Illuminate\Queue\SerializesModels;

/**
 * A session ran and is over: the person finished, the time ran out, or the connection dropped.
 * Fired once for a session, and never for one that SessionAbandoned was fired for.
 *
 * Whether this is a session to charge for is the host's decision. The reason and the seconds are
 * here for it: a connection lost after twenty seconds arrives here too. The page can claim
 * `finished` or `connection_lost`, so neither is proof of anything; the seconds are counted on
 * the server.
 */
final class SessionCompleted
{
    use SerializesModels;

    public function __construct(
        public Session $session,
        public EndReason $reason,
        /** Seconds from the provider's start to the end, on the server's clock, never more than the seconds allowed. */
        public int $secondsUsed,
        /**
         * An estimate of what the voice provider will bill for those seconds, or null when the
         * driver could not say. The other stages' costs are in iv_provider_runs.
         */
        public ?Money $providerCost,
    ) {}
}
