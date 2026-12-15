<?php

namespace CoderStudios\DoInterview\Costs;

use Carbon\CarbonImmutable;

/**
 * What the AI calls in a period cost, from iv_provider_runs. Every figure is an estimate from the
 * list prices in config, in one currency, and the report holds ids and numbers only.
 */
final readonly class CostReport
{
    /**
     * @param  list<CostLine>  $byStage  In the order of the pipeline.
     * @param  list<CostLine>  $byProfile
     * @param  list<CostLine>  $byMonth  Oldest first. A month is the month of the call, in the app's timezone.
     * @param  list<InterviewCost>  $interviews  Dearest first.
     */
    public function __construct(
        /** The first moment in the period, or null for no start. */
        public ?CarbonImmutable $from,
        /** The first moment after the period, or null for no end. */
        public ?CarbonImmutable $to,
        public ?string $profile,
        public string $currency,
        public CostLine $all,
        public array $byStage,
        public array $byProfile,
        public array $byMonth,
        public array $interviews,
        /** Costed calls that belong to no interview and no session. They are in the totals, and in no average. */
        public int $unattachedRuns,
    ) {}

    public function isEmpty(): bool
    {
        return $this->all->runs === 0;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(bool $withInterviews = false): array
    {
        $lines = fn (array $lines): array => array_map(fn (CostLine $line) => $line->toArray(), $lines);

        return [
            'from' => $this->from?->toIso8601String(),
            'to' => $this->to?->toIso8601String(),
            'profile' => $this->profile,
            'currency' => $this->currency,
            'estimate' => true,
            'all' => $this->all->toArray(),
            'by_stage' => $lines($this->byStage),
            'by_profile' => $lines($this->byProfile),
            'by_month' => $lines($this->byMonth),
            'unattached_runs' => $this->unattachedRuns,
        ] + ($withInterviews ? ['interviews' => array_map(fn (InterviewCost $cost) => $cost->toArray(), $this->interviews)] : []);
    }
}
