<?php

namespace CoderStudios\DoInterview\Models;

use CoderStudios\DoInterview\Brief\BriefSource;
use CoderStudios\DoInterview\Brief\InterviewBrief;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The stored brief of one interview. Questions written from a CV are personal, so the brief is
 * never logged and stays out of arrays and JSON made from the model.
 *
 * @property int $id
 * @property string $interview_id
 * @property array<string, mixed> $brief
 * @property int $version
 * @property BriefSource $source
 * @property string|null $detail
 */
final class Brief extends Model
{
    protected $table = 'iv_briefs';

    protected $guarded = [];

    protected $hidden = ['brief'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'brief' => 'array',
            'version' => 'integer',
            'source' => BriefSource::class,
        ];
    }

    /**
     * @return BelongsTo<Interview, $this>
     */
    public function interview(): BelongsTo
    {
        return $this->belongsTo(Interview::class, 'interview_id');
    }

    public function interviewBrief(): InterviewBrief
    {
        return InterviewBrief::fromArray($this->brief);
    }
}
