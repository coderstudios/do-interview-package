<?php

namespace CoderStudios\DoInterview\Models;

use Carbon\CarbonImmutable;
use CoderStudios\DoInterview\Debriefs\DebriefStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The feedback on one session: its status and, when ready, the report (see DebriefReport for its
 * shape). The report quotes what a person said, so it is never logged.
 *
 * @property int $id
 * @property string $session_id
 * @property DebriefStatus $status
 * @property string|null $detail
 * @property array<string, mixed>|null $report
 * @property CarbonImmutable|null $started_at
 * @property int $attempts
 * @property-read Session|null $session
 */
final class Debrief extends Model
{
    protected $table = 'iv_debriefs';

    protected $guarded = [];

    protected $attributes = ['status' => 'pending', 'attempts' => 0];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => DebriefStatus::class,
            'report' => 'array',
            'started_at' => 'immutable_datetime',
            'attempts' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Session, $this>
     */
    public function session(): BelongsTo
    {
        return $this->belongsTo(Session::class, 'session_id');
    }
}
