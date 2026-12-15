<?php

namespace CoderStudios\DoInterview\Console;

use CoderStudios\DoInterview\Brief\BriefWriter;
use Illuminate\Console\Command;

/**
 * The backstop for briefs, run every minute by the scheduler. It writes the briefs that are still
 * owed: one whose job was lost, or every one where the queue runs jobs inline (the sync driver).
 * An interview whose workers all died gets the scenario's own questions.
 */
final class WritePendingBriefs extends Command
{
    protected $signature = 'do-interview:write-briefs {--limit=3 : The most briefs to write in one run}';

    protected $description = 'Write the interview questions that are still owed';

    public function handle(BriefWriter $writer): int
    {
        $abandoned = $writer->rescueAbandoned();

        // Each one can take minutes, so a run takes only a few and leaves the rest for the next.
        $interviews = $writer->due()->orderBy('id')->limit(max(1, (int) $this->option('limit')))->pluck('id');

        foreach ($interviews as $interviewId) {
            $writer->write($interviewId);
        }

        $this->info("Looked at {$interviews->count()} interview(s) waiting for questions.".($abandoned > 0 ? " {$abandoned} abandoned and given the general questions." : ''));

        return self::SUCCESS;
    }
}
