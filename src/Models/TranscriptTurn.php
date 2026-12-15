<?php

namespace CoderStudios\DoInterview\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One turn of a session's conversation, as the page heard it. The text is what a person said, so
 * it is never logged and never put in a job.
 *
 * @property int $id
 * @property string $session_id
 * @property int $seq
 * @property 'user'|'interviewer' $speaker
 * @property string $text
 * @property int|null $start_ms
 * @property int|null $end_ms
 */
final class TranscriptTurn extends Model
{
    public const SPEAKERS = ['user', 'interviewer'];

    protected $table = 'iv_transcript_turns';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'seq' => 'integer',
            'start_ms' => 'integer',
            'end_ms' => 'integer',
        ];
    }
}
