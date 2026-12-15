<?php

namespace CoderStudios\DoInterview\Jobs;

use CoderStudios\DoInterview\Debriefs\DebriefWriter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Queued when a session ends, for a few seconds later: writes the feedback on it. It carries the
 * session's id and nothing else. This is the fast path; `do-interview:write-debriefs` is the
 * backstop, and the one that tries again after a failure.
 */
final class WriteDebrief implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** One attempt per job. The writer counts its own attempts on the debrief's row. */
    public int $tries = 1;

    /** Seconds one run may take: the model can be asked twice, and each ask can take minutes. */
    public int $timeout;

    public function __construct(public readonly string $sessionId)
    {
        $this->onQueue(config('do-interview.queue'));
        $this->timeout = max(60, (int) config('do-interview.debrief.job_timeout', 840));
    }

    public function handle(DebriefWriter $writer): void
    {
        $writer->write($this->sessionId);
    }
}
