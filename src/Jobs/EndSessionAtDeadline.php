<?php

namespace CoderStudios\DoInterview\Jobs;

use Carbon\CarbonImmutable;
use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Sessions\EndReason;
use CoderStudios\DoInterview\Sessions\SessionStopper;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Queued when a session starts, for its deadline plus the grace. If the session is still running
 * then, the server ends it. This is the fast path; `do-interview:end-overdue` is the backstop.
 */
final class EndSessionAtDeadline implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** One attempt. The scheduled command picks up whatever this job could not finish. */
    public int $tries = 1;

    public function __construct(public readonly string $sessionId)
    {
        $this->onQueue(config('do-interview.queue'));
    }

    public function handle(SessionStopper $stopper): void
    {
        $session = Session::query()->find($this->sessionId);
        if ($session === null) {
            return;
        }

        // A queue that can't delay a job (the sync driver) runs this as the session starts. Its
        // time isn't up, so leave it to the scheduled command.
        if (CarbonImmutable::now()->lessThan($session->must_end_by->addSeconds(SessionStopper::graceSeconds()))) {
            return;
        }

        // When the page got there first and the provider's session is known to be closed, there
        // is nothing to do, and stop() does nothing.
        $stopper->stop($session, EndReason::TimeLimit);
    }
}
