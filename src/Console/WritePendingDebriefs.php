<?php

namespace CoderStudios\DoInterview\Console;

use CoderStudios\DoInterview\Debriefs\DebriefWriter;
use Illuminate\Console\Command;

/**
 * The backstop for feedback, run every minute by the scheduler. It writes the debriefs that are
 * still owed: one whose job was lost or ran too early (a queue that can't delay), or one whose
 * first attempt failed. With a working queue it usually finds nothing to do.
 */
final class WritePendingDebriefs extends Command
{
    protected $signature = 'do-interview:write-debriefs {--limit=3 : The most debriefs to write in one run}';

    protected $description = 'Write the feedback that is still owed on ended sessions';

    public function handle(DebriefWriter $writer): int
    {
        $abandoned = $writer->failAbandoned();

        // Each one can take minutes, so a run takes only a few and leaves the rest for the next.
        $sessions = $writer->due()
            ->where('attempts', '<', $writer->maxAttempts())
            ->orderBy('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->pluck('session_id');

        foreach ($sessions as $sessionId) {
            $writer->write($sessionId);
        }

        $this->info("Looked at {$sessions->count()} pending debrief(s).".($abandoned > 0 ? " {$abandoned} abandoned and marked as failed." : ''));

        return self::SUCCESS;
    }
}
