<?php

namespace CoderStudios\DoInterview\Retention;

use Carbon\CarbonImmutable;
use CoderStudios\DoInterview\Debriefs\DebriefStatus;
use CoderStudios\DoInterview\Jobs\CloseProviderSession;
use CoderStudios\DoInterview\Models\AllowanceUse;
use CoderStudios\DoInterview\Models\Brief;
use CoderStudios\DoInterview\Models\CachedResearch;
use CoderStudios\DoInterview\Models\Debrief;
use CoderStudios\DoInterview\Models\Interview;
use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Models\TranscriptTurn;
use CoderStudios\DoInterview\Sessions\EndReason;
use CoderStudios\DoInterview\Sessions\SessionOwner;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Removes what a person typed and said, and what was written from it: the organisation, the role,
 * the advert, the CV, the worries, the brief, the transcript and the feedback report.
 *
 * What stays is a bare record with no content: the interview and session rows (who, which
 * scenario, the host's reference, the times, the seconds used, how each session ended), what the
 * person agreed to, and the cost rows in `iv_provider_runs`. A host's own books rest on that record.
 *
 * Nothing here logs content: a log line carries an id and a short word for why.
 */
final class ContentRemover
{
    /**
     * Interviews whose date has passed. One with a session still running waits until it ends,
     * which moves the date on.
     *
     * @return Builder<Interview>
     */
    public function dueInterviews(): Builder
    {
        return Interview::query()
            ->whereNull('content_deleted_at')
            ->where('delete_after', '<=', CarbonImmutable::now())
            ->whereDoesntHave('sessions', fn (Builder $query) => $query->whereNull('ended_at'));
    }

    /**
     * Sessions that belong to no interview (the spike's) and ended longer ago than an unsaved
     * interview is kept. Nobody can ask to save one of these.
     *
     * @return Builder<Session>
     */
    public function dueSessions(): Builder
    {
        return Session::query()
            ->whereNull('interview_id')
            ->whereNull('content_deleted_at')
            ->where('ended_at', '<=', CarbonImmutable::now()->subHours(Interview::unsavedHours()));
    }

    /**
     * Remove an interview's content now. A session still running is ended first. Returns false
     * when the content had already gone.
     */
    public function removeInterview(Interview $interview): bool
    {
        $this->endOpenSessions(Session::query()->where('interview_id', $interview->id));

        $removed = DB::transaction(function () use ($interview) {
            $now = CarbonImmutable::now();

            // The interview is marked first: from here no brief is written for it and no session starts.
            $removed = Interview::query()->whereKey($interview->getKey())->whereNull('content_deleted_at')->update([
                'organisation' => null,
                'role' => null,
                'advert' => null,
                'cv' => null,
                'worries' => null,
                // The link to what research found. The pack itself is shared and holds nothing
                // about this person; it goes when it expires (removeExpiredResearch).
                'research_pack_id' => null,
                'content_deleted_at' => $now,
                'updated_at' => $now,
            ]) === 1;

            Brief::query()->where('interview_id', $interview->id)->delete();
            $this->clearSessions(Session::query()->where('interview_id', $interview->id)->pluck('id')->all(), $now);

            return $removed;
        });

        $interview->refresh();

        return $removed;
    }

    /**
     * Remove the transcript and the feedback of a session that belongs to no interview. Returns
     * false when they had already gone, or when the session belongs to an interview: that
     * session's content goes with its interview.
     */
    public function removeSession(Session $session): bool
    {
        if ($session->interview_id !== null || $session->content_deleted_at !== null) {
            return false;
        }

        $this->endOpenSessions(Session::query()->whereKey($session->getKey()));
        DB::transaction(fn () => $this->clearSessions([$session->id], CarbonImmutable::now()));
        $session->refresh();

        return true;
    }

    /**
     * Remove all of one person's interview content at once: every interview of theirs, and every
     * session of theirs that belongs to no interview. For a host that is deleting an account. Give
     * the user, or the id their interviews are stored under. Returns how many interviews and loose
     * sessions lost their content.
     */
    public function removeForUser(Authenticatable|string|int $user): int
    {
        $userId = $user instanceof Authenticatable ? SessionOwner::userIdOf($user) : (string) $user;

        if ($userId === null || $userId === '') {
            return 0;
        }

        $removed = 0;

        // By id, not by page: each removal takes its row out of the set being read.
        Interview::query()->where('user_id', $userId)->whereNull('content_deleted_at')
            ->eachById(function (Interview $interview) use (&$removed) {
                $removed += (int) $this->removeInterview($interview);
            });

        Session::query()->where('user_id', $userId)->whereNull('interview_id')->whereNull('content_deleted_at')
            ->eachById(function (Session $session) use (&$removed) {
                $removed += (int) $this->removeSession($session);
            });

        // The count of free sessions they have used goes with the account.
        AllowanceUse::query()->where('user_id', $userId)->delete();

        Log::info('do-interview.content.deleted', ['user' => $userId, 'why' => 'account', 'count' => $removed]);

        return $removed;
    }

    /**
     * Delete the research packs that have expired and that no interview still points at. A pack
     * holds facts about an organisation from public pages, and nothing about a person. Returns
     * how many went.
     */
    public function removeExpiredResearch(): int
    {
        return (int) CachedResearch::query()
            ->where('expires_at', '<=', CarbonImmutable::now())
            ->whereNotIn('id', Interview::query()->select('research_pack_id')->whereNotNull('research_pack_id'))
            ->delete();
    }

    /**
     * Clear up after a race. Content can be written in the instant its interview is deleted: a
     * brief by a worker that was already writing it, a turn by a page that was already posting it,
     * a session that was already starting. Each scheduled run removes whatever slipped through.
     * Returns how many rows it found.
     */
    public function sweep(): int
    {
        $now = CarbonImmutable::now();

        // A session that started as its interview was being deleted, and has since ended.
        $late = Session::query()
            ->whereNull('content_deleted_at')
            ->whereNotNull('ended_at')
            ->whereHas('interview', fn (Builder $query) => $query->whereNotNull('content_deleted_at'))
            ->pluck('id')
            ->all();

        $deletedSessions = Session::query()->select('id')->whereNotNull('content_deleted_at');

        return DB::transaction(function () use ($late, $deletedSessions, $now) {
            $this->clearSessions($late, $now);

            return count($late)
                + (int) TranscriptTurn::query()->whereIn('session_id', $deletedSessions)->delete()
                + Debrief::query()->whereIn('session_id', $deletedSessions)->whereNotNull('report')->update(['report' => null, 'updated_at' => $now])
                + (int) Brief::query()->whereIn('interview_id', Interview::query()->select('id')->whereNotNull('content_deleted_at'))->delete()
                + Interview::query()->whereNotNull('content_deleted_at')->whereNotNull('research_pack_id')->update(['research_pack_id' => null]);
        });
    }

    /**
     * End the sessions that are still running, and have the provider's own session closed.
     *
     * @param  Builder<Session>  $sessions
     */
    private function endOpenSessions(Builder $sessions): void
    {
        foreach ($sessions->whereNull('ended_at')->get() as $session) {
            if ($session->end(EndReason::Deleted) && $session->mayBeRunningAtProvider()) {
                try {
                    CloseProviderSession::dispatch($session->id);
                } catch (Throwable $e) {
                    // The scheduled command closes it at the deadline instead.
                    Log::error('do-interview.stop.not_queued', ['session' => $session->id, 'error' => $e::class]);
                }
            }
        }
    }

    /**
     * Take the transcript and the report from these sessions, and mark each as cleared. Feedback
     * that was still owed is no longer owed: its row is closed, so a worker that is writing the
     * report at this moment has nowhere to put it.
     *
     * @param  list<string>  $sessionIds
     */
    private function clearSessions(array $sessionIds, CarbonImmutable $now): void
    {
        if ($sessionIds === []) {
            return;
        }

        // Marked first: from here the session takes no more turns.
        Session::query()->whereIn('id', $sessionIds)->whereNull('content_deleted_at')->update(['content_deleted_at' => $now]);
        TranscriptTurn::query()->whereIn('session_id', $sessionIds)->delete();

        Debrief::query()->whereIn('session_id', $sessionIds)->where('status', DebriefStatus::Pending->value)
            ->update(['status' => DebriefStatus::Failed->value, 'detail' => 'deleted', 'report' => null, 'updated_at' => $now]);
        Debrief::query()->whereIn('session_id', $sessionIds)->whereNotNull('report')
            ->update(['report' => null, 'updated_at' => $now]);
    }
}
