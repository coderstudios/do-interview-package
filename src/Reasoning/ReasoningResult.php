<?php

namespace CoderStudios\DoInterview\Reasoning;

/**
 * A driver's answer, with what it used.
 */
final readonly class ReasoningResult
{
    /**
     * @param  array<string, mixed>  $output
     */
    public function __construct(
        public array $output,
        public RunUsage $usage,
    ) {}
}
