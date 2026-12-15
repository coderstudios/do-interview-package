<?php

namespace CoderStudios\DoInterview\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Something a person agreed to at intake, and when. `statement` says what; `version` names the
 * wording they were shown, so a later change of wording can be told apart.
 *
 * @property int $id
 * @property string $user_id
 * @property string|null $interview_id
 * @property string $statement
 * @property string $version
 * @property CarbonImmutable $agreed_at
 */
final class Consent extends Model
{
    /** Their CV and advert are sent to AI providers, which write the questions and the feedback. */
    public const AI_PROVIDERS = 'ai_providers';

    /** The interview is a conversation with an AI, not a person. */
    public const AI_CONVERSATION = 'ai_conversation';

    /** What the intake form's one tick box covers. */
    public const AT_INTAKE = [self::AI_PROVIDERS, self::AI_CONVERSATION];

    protected $table = 'iv_consents';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['agreed_at' => 'immutable_datetime'];
    }
}
