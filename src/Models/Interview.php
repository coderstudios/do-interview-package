<?php

namespace CoderStudios\DoInterview\Models;

use Carbon\CarbonImmutable;
use CoderStudios\DoInterview\Interviews\InterviewStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One interview a person asked for, from intake onwards. The organisation, the role, the advert, the
 * CV and the worries are what the person typed: they are never logged, and they are removed after
 * `delete_after` (see ContentRemover), which sets `content_deleted_at` and leaves the rest of the row.
 *
 * @property string $id
 * @property string $user_id
 * @property string $scenario
 * @property string|null $organisation
 * @property string|null $role
 * @property string|null $advert
 * @property string|null $cv
 * @property string|null $worries
 * @property int $minutes
 * @property InterviewStatus $status
 * @property bool $saved
 * @property CarbonImmutable|null $delete_after
 * @property CarbonImmutable|null $content_deleted_at
 * @property string|null $host_reference
 * @property CarbonImmutable|null $preparing_at
 * @property int $prepare_attempts
 * @property string|null $detail
 * @property int|null $research_pack_id
 * @property-read Brief|null $brief
 * @property-read CachedResearch|null $research
 * @property CarbonImmutable $created_at
 */
final class Interview extends Model
{
    use HasUlids;

    protected $table = 'iv_interviews';

    protected $guarded = [];

    protected $attributes = ['status' => 'draft', 'saved' => false, 'prepare_attempts' => 0];

    /** The pasted texts stay out of arrays and JSON made from the model, such as a debug dump. */
    protected $hidden = ['advert', 'cv', 'worries'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'minutes' => 'integer',
            'status' => InterviewStatus::class,
            'saved' => 'boolean',
            'delete_after' => 'immutable_datetime',
            'content_deleted_at' => 'immutable_datetime',
            'preparing_at' => 'immutable_datetime',
            'prepare_attempts' => 'integer',
            'research_pack_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * When an interview's content is due to go: hours for one that isn't saved, days for one that
     * is, counted from the moment given.
     */
    public static function deleteAfterFor(bool $saved, CarbonImmutable $from): CarbonImmutable
    {
        return $saved ? $from->addDays(self::savedDays()) : $from->addHours(self::unsavedHours());
    }

    public static function unsavedHours(): int
    {
        return max(1, (int) config('do-interview.retention.unsaved_hours', 24));
    }

    public static function savedDays(): int
    {
        return max(1, (int) config('do-interview.retention.saved_days', 90));
    }

    /** Every interview has a date, whoever made the row. */
    protected static function booted(): void
    {
        self::creating(function (self $interview) {
            $interview->delete_after ??= self::deleteAfterFor((bool) $interview->saved, CarbonImmutable::now());
        });
    }

    /**
     * Work the date out again: counted from when the interview's last session ended, or from when
     * it was made if it never ran. Called when a session ends and when "saved" changes.
     *
     * @param  CarbonImmutable|null  $notBefore  Count from this moment if it is later.
     */
    public function resetDeleteAfter(?CarbonImmutable $notBefore = null): void
    {
        $last = $this->sessions()->whereNotNull('ended_at')->orderByDesc('ended_at')->first();
        $from = $last === null ? $this->created_at : ($last->ended_at ?? $this->created_at);

        if ($notBefore !== null && $notBefore->greaterThan($from)) {
            $from = $notBefore;
        }

        self::query()->whereKey($this->getKey())->whereNull('content_deleted_at')->update([
            'delete_after' => self::deleteAfterFor($this->saved, $from),
            'updated_at' => CarbonImmutable::now(),
        ]);

        $this->refresh();
    }

    /**
     * The person asks to keep the interview for longer, or changes their mind. Switching it off
     * never deletes anything at once: the shorter period is counted from the switch if that is
     * later than the last session. Deleting now is its own action.
     */
    public function setSaved(bool $saved): void
    {
        $wasSaved = $this->saved;

        self::query()->whereKey($this->getKey())->whereNull('content_deleted_at')->update(['saved' => $saved]);
        $this->refresh();

        $this->resetDeleteAfter($wasSaved && ! $saved ? CarbonImmutable::now() : null);
    }

    /**
     * @return HasMany<Session, $this>
     */
    public function sessions(): HasMany
    {
        return $this->hasMany(Session::class, 'interview_id');
    }

    /**
     * @return HasMany<Consent, $this>
     */
    public function consents(): HasMany
    {
        return $this->hasMany(Consent::class, 'interview_id');
    }

    /**
     * The interview's questions, once they are written.
     *
     * @return HasOne<Brief, $this>
     */
    public function brief(): HasOne
    {
        return $this->hasOne(Brief::class, 'interview_id');
    }

    /**
     * What research found for this interview, if research ran. The pack is shared with everyone
     * who asked about the same job; the link is this interview's own and goes with its content.
     *
     * @return BelongsTo<CachedResearch, $this>
     */
    public function research(): BelongsTo
    {
        return $this->belongsTo(CachedResearch::class, 'research_pack_id');
    }

    public function isOwnedByUser(?string $userId): bool
    {
        return $userId !== null && $userId !== '' && hash_equals($this->user_id, $userId);
    }
}
