<?php

namespace CoderStudios\DoInterview\Models;

use Carbon\CarbonImmutable;
use CoderStudios\DoInterview\Pipeline\RunStatus;
use CoderStudios\DoInterview\Pipeline\Stage;
use CoderStudios\DoInterview\Support\Money;
use Illuminate\Database\Eloquent\Model;

/**
 * One AI call: its stage, driver and model, how long it took, what it used and an estimate of what
 * it cost. It holds no content. A session's or interview's rows stay when the session is deleted,
 * with the link emptied, so the cost record outlives the personal data.
 *
 * @property int $id
 * @property Stage $stage
 * @property string $profile
 * @property string $driver
 * @property string|null $model
 * @property RunStatus $status
 * @property string|null $detail
 * @property int $attempts
 * @property int|null $duration_ms
 * @property int|null $input_tokens
 * @property int|null $output_tokens
 * @property int|null $estimated_cost_micros
 * @property string|null $currency
 * @property string|null $session_id
 * @property string|null $interview_id
 * @property CarbonImmutable $created_at
 */
final class ProviderRun extends Model
{
    protected $table = 'iv_provider_runs';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'stage' => Stage::class,
            'status' => RunStatus::class,
            'attempts' => 'integer',
            'duration_ms' => 'integer',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'estimated_cost_micros' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** The estimated cost, or null when the model had no price in config. */
    public function estimatedCost(): ?Money
    {
        return $this->estimated_cost_micros === null || $this->currency === null
            ? null
            : new Money($this->estimated_cost_micros, $this->currency);
    }
}
