<?php

namespace CoderStudios\DoInterview\Debriefs;

use CoderStudios\DoInterview\Voice\Transcript;

/**
 * How the person spoke, counted in code from the saved turns: how much they said, how fast, and
 * how many filler words. The model is told these numbers; it never counts them itself.
 */
final readonly class Delivery
{
    /** Below this much timed speech a pace would be a guess, so none is given. */
    private const MIN_TIMED_MS = 10_000;

    /**
     * @param  int|null  $speakingSeconds  Time spent speaking, from the turns that carry a start and an end.
     * @param  int|null  $wordsPerMinute  Null when too little of the speech was timed.
     * @param  array<string, int>  $fillers  Each filler that was said, with its count, most used first.
     */
    public function __construct(
        public int $words,
        public ?int $speakingSeconds,
        public ?int $wordsPerMinute,
        public int $fillerCount,
        public array $fillers,
    ) {}

    /**
     * @param  list<mixed>  $fillerList  The words and phrases that count as fillers (config).
     */
    public static function fromTranscript(Transcript $transcript, array $fillerList): self
    {
        $words = 0;
        $timedWords = 0;
        $timedMs = 0;
        $spoken = [];

        foreach ($transcript->turns as $turn) {
            if ($turn['speaker'] !== 'user') {
                continue;
            }

            $count = self::countWords($turn['text']);
            $words += $count;
            $spoken[] = $turn['text'];

            if ($turn['start_ms'] !== null && $turn['end_ms'] !== null && $turn['end_ms'] > $turn['start_ms']) {
                $timedWords += $count;
                $timedMs += $turn['end_ms'] - $turn['start_ms'];
            }
        }

        $text = implode("\n", $spoken);
        $fillers = [];
        foreach ($fillerList as $filler) {
            $filler = is_string($filler) ? trim(mb_strtolower($filler)) : '';
            if ($filler === '' || isset($fillers[$filler])) {
                continue;
            }

            // Whole words only, so "um" is not found inside "umbrella". A phrase may span any spacing.
            $pattern = '/(?<![\p{L}\p{N}])'.implode('\s+', array_map(fn (string $part) => preg_quote($part, '/'), preg_split('/\s+/', $filler) ?: [])).'(?![\p{L}\p{N}])/iu';
            $found = (int) preg_match_all($pattern, $text);
            if ($found > 0) {
                $fillers[$filler] = $found;
            }
        }
        arsort($fillers);

        $timed = $timedMs >= self::MIN_TIMED_MS;

        return new self(
            words: $words,
            speakingSeconds: $timedMs > 0 ? (int) round($timedMs / 1000) : null,
            wordsPerMinute: $timed ? (int) round($timedWords / ($timedMs / 60_000)) : null,
            fillerCount: array_sum($fillers),
            fillers: $fillers,
        );
    }

    public static function countWords(string $text): int
    {
        return (int) preg_match_all('/[\p{L}\p{N}]+(?:[\'’\-][\p{L}\p{N}]+)*/u', $text);
    }

    /**
     * @return array{words: int, speaking_seconds: int|null, words_per_minute: int|null, filler_count: int, fillers: array<string, int>}
     */
    public function toArray(): array
    {
        return [
            'words' => $this->words,
            'speaking_seconds' => $this->speakingSeconds,
            'words_per_minute' => $this->wordsPerMinute,
            'filler_count' => $this->fillerCount,
            'fillers' => $this->fillers,
        ];
    }

    /** The numbers in a sentence, for the model. */
    public function describe(): string
    {
        $parts = ["{$this->words} words spoken"];
        if ($this->wordsPerMinute !== null) {
            $parts[] = "about {$this->wordsPerMinute} words a minute";
        }

        $fillers = [];
        foreach ($this->fillers as $filler => $count) {
            $fillers[] = "\"{$filler}\" {$count}";
        }
        $parts[] = $this->fillerCount === 0 ? 'no filler words' : "{$this->fillerCount} filler words (".implode(', ', $fillers).')';

        return implode(', ', $parts);
    }
}
