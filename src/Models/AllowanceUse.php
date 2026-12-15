<?php

namespace CoderStudios\DoInterview\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One session a person has used from their monthly allowance (see MonthlyAllowanceGate).
 *
 * @property int $id
 * @property string $user_id
 * @property string $month
 * @property int $slot
 * @property string|null $session_id
 * @property CarbonImmutable $created_at
 */
final class AllowanceUse extends Model
{
    protected $table = 'iv_allowance_usage';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['slot' => 'integer', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
