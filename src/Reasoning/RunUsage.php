<?php

namespace CoderStudios\DoInterview\Reasoning;

use CoderStudios\DoInterview\Support\Money;

/**
 * What one AI call used, as the provider reported it. No content.
 */
final readonly class RunUsage
{
    /**
     * @param  string  $model  The model that wrote the answer, which a fallback can make different from the one asked for.
     * @param  int  $inputTokens  Every token read, cached or not.
     * @param  Money|null  $estimatedCost  Null when there is no price for the model in config.
     * @param  int  $attempts  Requests made, counting a retry.
     */
    public function __construct(
        public string $model,
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public ?Money $estimatedCost = null,
        public int $attempts = 1,
    ) {}
}
