<?php

namespace CoderStudios\DoInterview\Console;

use Carbon\CarbonImmutable;
use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Sessions\EndReason;
use CoderStudios\DoInterview\Sessions\SessionStopper;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * The backstop of the server-side stop, run every minute by the scheduler. It ends every session
 * that is past its deadline and that the server has not yet seen closed at the provider: one
 * whose job was lost, or one the page reported as over while the provider could not be reached.
 */
final class EndOverdueSessions extends Command
{
    protected $signature = 'do-interview:end-overdue';

    protected $description = 'End voice sessions that have run past their time limit';

    public function handle(SessionStopper $stopper): int
    {
        $now = CarbonImmutable::now();
        $due = $now->subSeconds(SessionStopper::graceSeconds());
        $giveUp = $now->subSeconds(max(60, (int) config('do-interview.stop.give_up_after_seconds', 600)));

        $stopped = 0;
        $failed = 0;

        Session::query()
            ->whereNull('provider_closed_at')
            ->where('must_end_by', '<=', $due)
            ->where(function (Builder $query) use ($giveUp) {
                // A row that is still open is always ended. A row that has ended is only chased
                // while there is a provider session to close, and only until it is time to give up:
                // the provider may simply have no way to say that a session has gone.
                $query->whereNull('ended_at')
                    ->orWhere(fn (Builder $ended) => $ended->whereNotNull('provider_session_id')->where('must_end_by', '>=', $giveUp));
            })
            ->orderBy('must_end_by')
            ->get()
            ->each(function (Session $session) use ($stopper, &$stopped, &$failed) {
                $stopper->stop($session, EndReason::TimeLimit) ? $stopped++ : $failed++;
            });

        $this->info("Ended {$stopped} overdue session(s).".($failed > 0 ? " {$failed} could not be confirmed closed at the provider and will be tried again." : ''));

        return self::SUCCESS;
    }
}
