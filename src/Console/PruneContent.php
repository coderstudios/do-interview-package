<?php

namespace CoderStudios\DoInterview\Console;

use CoderStudios\DoInterview\Retention\ContentRemover;
use CoderStudios\DoInterview\Sessions\MonthlyAllowanceGate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Deletes interview content on time, run every ten minutes by the scheduler. It removes the
 * content of every interview past its `delete_after`, and of every session with no interview that
 * ended longer ago than an unsaved interview is kept. The bare records and the cost rows stay.
 * Research packs that have expired, and that no interview still uses, go too.
 */
final class PruneContent extends Command
{
    protected $signature = 'do-interview:prune {--limit=500 : The most interviews, and the most sessions, to clear in one run}';

    protected $description = 'Delete the content of interviews that are past their date';

    public function handle(ContentRemover $remover): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $failed = 0;

        // One that fails must not hold up the rest. Its id is logged, and the next run tries again.
        $attempt = function (callable $remove, string $kind, string $id) use (&$failed): bool {
            try {
                return (bool) $remove();
            } catch (Throwable $e) {
                $failed++;
                Log::error('do-interview.prune.failed', [$kind => $id, 'error' => $e::class]);

                return false;
            }
        };

        $interviews = 0;
        foreach ($remover->dueInterviews()->orderBy('delete_after')->limit($limit)->get() as $interview) {
            $interviews += (int) $attempt(fn () => $remover->removeInterview($interview), 'interview', $interview->id);
        }

        $sessions = 0;
        foreach ($remover->dueSessions()->orderBy('ended_at')->limit($limit)->get() as $session) {
            $sessions += (int) $attempt(fn () => $remover->removeSession($session), 'session', $session->id);
        }

        $swept = (int) $attempt(fn () => $remover->sweep(), 'sweep', 'all');
        $attempt(fn () => $remover->removeExpiredResearch(), 'research', 'expired');
        // The monthly allowance gate's count is needed for this month only. Last month's is kept too.
        $attempt(fn () => MonthlyAllowanceGate::forgetOldMonths(), 'allowance', 'old');

        $this->info("Deleted the content of {$interviews} interview(s) and {$sessions} session(s) with no interview."
            .($swept > 0 ? ' Cleared up after a deletion that raced with a write.' : '')
            .($failed > 0 ? " {$failed} failed and will be tried again." : ''));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
