<?php

namespace CoderStudios\DoInterview\Models;

use Carbon\CarbonImmutable;
use CoderStudios\DoInterview\Debriefs\DebriefWriter;
use CoderStudios\DoInterview\Events\SessionAbandoned;
use CoderStudios\DoInterview\Events\SessionCompleted;
use CoderStudios\DoInterview\Pipeline\RunRecorder;
use CoderStudios\DoInterview\Sessions\EndReason;
use CoderStudios\DoInterview\Sessions\SessionOwner;
use CoderStudios\DoInterview\Support\HostEvents;
use CoderStudios\DoInterview\Voice\Transcript;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One voice session, recorded on the server: who it belongs to, when it started, when it must end
 * and how it ended. It holds no content itself: the transcript and the feedback are in their own
 * tables and are deleted on a date, leaving this row. Every time here comes from the server's own clock.
 *
 * @property string $id
 * @property string|null $interview_id
 * @property string|null $user_id
 * @property string|null $guest_key
 * @property string $scenario
 * @property string $provider
 * @property string|null $provider_session_id
 * @property string $profile
 * @property int $seconds_allowed
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable $must_end_by
 * @property CarbonImmutable|null $ended_at
 * @property EndReason|null $end_reason
 * @property int|null $seconds_used
 * @property CarbonImmutable|null $provider_closed_at
 * @property CarbonImmutable|null $content_deleted_at
 * @property string|null $host_reference
 * @property-read Interview|null $interview
 */
final class Session extends Model
{
    use HasUlids;

    protected $table = 'iv_sessions';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'seconds_allowed' => 'integer',
            'started_at' => 'immutable_datetime',
            'must_end_by' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'end_reason' => EndReason::class,
            'seconds_used' => 'integer',
            'provider_closed_at' => 'immutable_datetime',
            'content_deleted_at' => 'immutable_datetime',
        ];
    }

    /**
     * Record a session before the provider is asked for one, so that no paid session can exist
     * without a row and a deadline.
     */
    public static function open(SessionOwner $owner, string $scenario, string $provider, string $profile, int $secondsAllowed, ?string $hostReference = null, ?string $interviewId = null): self
    {
        $now = CarbonImmutable::now();

        return self::query()->create([
            'user_id' => $owner->userId,
            // A signed-in user's session belongs to the user, not to the browser they used.
            'guest_key' => $owner->userId === null ? $owner->guestKey : null,
            'scenario' => $scenario,
            'provider' => $provider,
            'profile' => $profile,
            'seconds_allowed' => $secondsAllowed,
            'started_at' => $now,
            'must_end_by' => $now->addSeconds($secondsAllowed),
            'host_reference' => $hostReference,
            'interview_id' => $interviewId,
        ]);
    }

    /**
     * The provider opened its session. The clock starts again from here, so the time spent
     * waiting for the provider isn't taken from the person's time.
     */
    public function markStarted(string $providerSessionId): void
    {
        $now = CarbonImmutable::now();

        $this->forceFill([
            'provider_session_id' => $providerSessionId,
            'started_at' => $now,
            'must_end_by' => $now->addSeconds($this->seconds_allowed),
        ])->save();
    }

    /**
     * End the session, once. The update only matches a session that is still open, so when two
     * callers race (the page and the server's stop) one of them wins and the other changes
     * nothing. Returns whether this call was the one that ended it. That call, and no other, fires
     * the host's event: SessionCompleted or SessionAbandoned, after the database has committed.
     */
    public function end(EndReason $reason): bool
    {
        $now = CarbonImmutable::now();

        $used = $reason->neverStarted()
            ? 0
            : (int) min($this->seconds_allowed, max(0, $now->getTimestamp() - $this->started_at->getTimestamp()));

        $ended = self::query()
            ->whereKey($this->getKey())
            ->whereNull('ended_at')
            ->update(['ended_at' => $now, 'end_reason' => $reason->value, 'seconds_used' => $used]) === 1;

        $this->refresh();

        if ($ended) {
            // The voice stage's cost row, written by the one call that ended the session. A session
            // the gate refused never reached the provider, so it has no row.
            $cost = $reason === EndReason::Refused ? null : app(RunRecorder::class)->voice($this);
            // Feedback is owed from here: a row to say so, and the job that writes it.
            app(DebriefWriter::class)->sessionEnded($this);
            // How long the interview is kept is counted from the end of its last session.
            $this->moveDeleteAfter();
            // Tell the host, once: only the call that ended the session gets here. The event has
            // its own copy of the row, as it was at the end.
            $snapshot = $this->withoutRelations();
            HostEvents::fire($this, $reason->completed()
                ? new SessionCompleted($snapshot, $reason, $used, $cost)
                : new SessionAbandoned($snapshot, $reason, $used, $cost));
        }

        return $ended;
    }

    /** Never throws: if the date can't be moved, the content goes on the earlier date. */
    private function moveDeleteAfter(): void
    {
        if ($this->interview_id === null) {
            return;
        }

        try {
            $this->interview?->resetDeleteAfter();
        } catch (Throwable $e) {
            Log::error('do-interview.retention.date_not_moved', ['session' => $this->id, 'interview' => $this->interview_id, 'error' => $e::class]);
        }
    }

    /**
     * Whether the transcript and the feedback have been deleted: this session's own, or with the
     * interview it belongs to.
     */
    public function contentDeleted(): bool
    {
        return $this->content_deleted_at !== null || $this->interview?->content_deleted_at !== null;
    }

    /**
     * The page says its session is over. The page may say why, but not when: a session that has
     * reached its deadline ended because its time was up, whatever the page reports.
     */
    public function endFromPage(mixed $claimedReason): bool
    {
        $reason = CarbonImmutable::now()->greaterThanOrEqualTo($this->must_end_by)
            ? EndReason::TimeLimit
            : EndReason::fromPage($claimedReason);

        return $this->end($reason);
    }

    /**
     * The provider's own session is known to be closed, so the server has nothing left to stop.
     */
    public function markProviderClosed(): void
    {
        self::query()
            ->whereKey($this->getKey())
            ->whereNull('provider_closed_at')
            ->update(['provider_closed_at' => CarbonImmutable::now()]);

        $this->refresh();
    }

    /**
     * Whether the provider may still be running a session for this row: it opened one, and the
     * server has not yet seen it closed.
     */
    public function mayBeRunningAtProvider(): bool
    {
        return $this->provider_session_id !== null && $this->provider_closed_at === null;
    }

    /**
     * The open sessions that belong to this owner. A session with no owner matches nobody.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOpenFor(Builder $query, SessionOwner $owner): void
    {
        $query->whereNull('ended_at');

        if ($owner->userId !== null) {
            $query->where('user_id', $owner->userId);
        } elseif ($owner->guestKey !== null) {
            $query->whereNull('user_id')->where('guest_key', $owner->guestKey);
        } else {
            $query->whereRaw('1 = 0');
        }
    }

    /**
     * The turns of the conversation, in the order they were spoken.
     *
     * @return HasMany<TranscriptTurn, $this>
     */
    public function turns(): HasMany
    {
        return $this->hasMany(TranscriptTurn::class, 'session_id')->orderBy('seq');
    }

    /**
     * The interview this session belongs to. A session from a fixed scenario has none.
     *
     * @return BelongsTo<Interview, $this>
     */
    public function interview(): BelongsTo
    {
        return $this->belongsTo(Interview::class, 'interview_id');
    }

    /**
     * The feedback on this session, once it has ended.
     *
     * @return HasOne<Debrief, $this>
     */
    public function debrief(): HasOne
    {
        return $this->hasOne(Debrief::class, 'session_id');
    }

    public function transcript(): Transcript
    {
        return Transcript::forSession($this);
    }

    public function isOpen(): bool
    {
        return $this->ended_at === null;
    }

    public function isOwnedBy(SessionOwner $owner): bool
    {
        if ($this->user_id !== null) {
            return $owner->userId !== null && hash_equals($this->user_id, $owner->userId);
        }

        return $this->guest_key !== null && $owner->guestKey !== null && hash_equals($this->guest_key, $owner->guestKey);
    }
}
