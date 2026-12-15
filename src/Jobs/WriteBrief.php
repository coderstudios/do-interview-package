<?php

namespace CoderStudios\DoInterview\Jobs;

use CoderStudios\DoInterview\Brief\BriefWriter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Queued when an interview is saved at intake: writes its brief. It carries the interview's id and
 * nothing else. This is the fast path; `do-interview:write-briefs` is the backstop.
 */
final class WriteBrief implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** One attempt per job. The writer counts its own attempts on the interview's row. */
    public int $tries = 1;

    /**
     * Seconds one run may take: the model can be asked twice, and each ask can take minutes. With
     * research on, the time research is allowed is added.
     */
    public int $timeout;

    public function __construct(public readonly string $interviewId)
    {
        $this->onQueue(config('do-interview.queue'));
        $this->timeout = max(60, (int) config('do-interview.brief.job_timeout', 420))
            + (config('do-interview.research.enabled', false) ? max(0, (int) config('do-interview.research.job_seconds', 300)) : 0);
    }

    public function handle(BriefWriter $writer): void
    {
        $writer->write($this->interviewId);
    }
}
