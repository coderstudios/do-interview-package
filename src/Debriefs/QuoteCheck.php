<?php

namespace CoderStudios\DoInterview\Debriefs;

use CoderStudios\DoInterview\Voice\Transcript;

/**
 * Checks that a quote is something the person said. Feedback that puts words in someone's mouth
 * is worse than feedback with no quote, so a quote that is not in the transcript is never shown.
 *
 * The comparison evens out case, spacing and the style of quote marks, and ignores punctuation at
 * the two ends of the quote. The words themselves, and their order, must match exactly.
 */
final class QuoteCheck
{
    private readonly string $said;

    public function __construct(Transcript $transcript)
    {
        $spoken = [];
        foreach ($transcript->turns as $turn) {
            if ($turn['speaker'] === 'user') {
                $spoken[] = $turn['text'];
            }
        }

        $this->said = self::normalise(implode(' ', $spoken));
    }

    public function said(string $quote): bool
    {
        $quote = self::trimEnds(self::normalise($quote));

        return $quote !== '' && str_contains($this->said, $quote);
    }

    /** A quote as it is shown: without the quote marks a model may wrap around it. */
    public static function tidy(string $quote): string
    {
        return trim($quote, " \t\n\r\"'\u{2018}\u{2019}\u{201C}\u{201D}");
    }

    public static function normalise(string $text): string
    {
        $text = str_replace(["\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}"], ["'", "'", '"', '"'], $text);
        $text = (string) preg_replace('/\s+/u', ' ', mb_strtolower($text));

        return trim($text);
    }

    private static function trimEnds(string $quote): string
    {
        return (string) preg_replace('/^[\s"\'.,;:!?\x{2026}-]+|[\s"\'.,;:!?\x{2026}-]+$/u', '', $quote);
    }
}
