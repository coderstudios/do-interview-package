<?php

namespace CoderStudios\DoInterview\Reasoning;

use CoderStudios\DoInterview\Pipeline\RunStatus;

/**
 * The provider declined to answer. Its response holds no usable output, so nothing is read from it.
 * Sending the same request again will be declined again: change the prompt, or tell the person.
 */
final class ReasoningRefused extends ReasoningException
{
    /** The provider's category for the refusal, when it gave one. */
    public ?string $category = null;

    public static function byProvider(string $provider, ?string $category, ?RunUsage $usage, int $attempts): self
    {
        $e = self::make(
            "The {$provider} reasoning provider declined the request".($category !== null ? " (category: {$category})" : '').'.',
            $category !== null ? "refusal:{$category}" : 'refusal',
            $usage,
            $attempts,
        );
        $e->status = RunStatus::Refused;
        $e->category = $category;

        return $e;
    }
}
