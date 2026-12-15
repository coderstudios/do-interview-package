<?php

namespace CoderStudios\DoInterview\Costs;

use CoderStudios\DoInterview\Support\Money;

/**
 * What one interview cost in the period of a report: an id and numbers, for a host to set beside
 * its own records. A session that belongs to no interview (one from a fixed scenario) is listed
 * by its own id.
 */
final readonly class InterviewCost
{
    public const INTERVIEW = 'interview';

    public const SESSION = 'session';

    /**
     * @param  array<string, Money>  $stages  The cost of each stage that has one, by the stage's name.
     */
    public function __construct(
        public string $id,
        /** `interview`, or `session` for a session with no interview. */
        public string $kind,
        public Money $total,
        public array $stages,
        /** Voice sessions that ran. */
        public int $sessions,
        /** AI calls recorded. */
        public int $runs,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'total' => $this->total->toDecimal(),
            'stages' => array_map(fn (Money $cost) => $cost->toDecimal(), $this->stages),
            'sessions' => $this->sessions,
            'runs' => $this->runs,
        ];
    }
}
