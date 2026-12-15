<?php

namespace CoderStudios\DoInterview\Costs;

use CoderStudios\DoInterview\Support\Money;

/**
 * One line of a cost report: everything recorded for a stage, a profile, a month, or the whole
 * period. Every figure is built from the AI calls that fall in the line and nothing else.
 */
final readonly class CostLine
{
    public function __construct(
        /** The stage, the profile, the month as YYYY-MM, or `all`. */
        public string $label,
        /** AI calls recorded, whatever became of them. */
        public int $runs,
        /** Calls that failed. */
        public int $failed,
        /** Calls that were answered but have no cost, because the model has no price in config. With any of these, the totals are too low. */
        public int $unpriced,
        /** Interviews with at least one costed call in this line. A session with no interview counts as one. */
        public int $interviews,
        /** Voice sessions that ran. */
        public int $sessions,
        public Money $total,
        /** The total divided by the interviews. Null when there are none. */
        public ?Money $average,
        /** The most any one interview cost in this line. */
        public ?Money $worst,
        /** Which interview (or session with no interview) that was. */
        public ?string $worstId,
    ) {}

    /**
     * @return array<string, int|float|string|null>
     */
    public function toArray(): array
    {
        return [
            'label' => $this->label,
            'runs' => $this->runs,
            'failed' => $this->failed,
            'unpriced' => $this->unpriced,
            'interviews' => $this->interviews,
            'sessions' => $this->sessions,
            'total' => $this->total->toDecimal(),
            'average' => $this->average?->toDecimal(),
            'worst' => $this->worst?->toDecimal(),
            'worst_id' => $this->worstId,
        ];
    }
}
