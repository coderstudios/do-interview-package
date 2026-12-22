<?php

namespace CoderStudios\DoInterview\Debriefs;

use CoderStudios\DoInterview\Voice\Transcript;

/**
 * The transcript as the feedback reads it. The stored transcript is kept as it was recorded; these
 * are copies, made on the way to the feedback.
 *
 * Speech-to-text splits a person's answer wherever the interviewer makes a listening sound, even
 * in the middle of a word ("hands" / "Mm-h" / "on"), marks sounds in brackets ("[inhale]"), and
 * can split a bracket, or a full stop, across two turns ("[chuckle" ... "] Okay", "."). So, for
 * the text the model reads (`prepare()`):
 *
 * - sound tags are repaired and tidied ("[chuckle ]" and an unclosed "[chuckle" become
 *   "[chuckle]", a "]" with no "[" goes), and punctuation stranded at the start of a turn goes;
 * - the interviewer's sounds are taken out; the candidate's are kept, because a "[cry]" or a
 *   "[sigh]" can tell the model the candidate was upset;
 * - an interviewer turn left with nothing but acknowledgements ("mm-hmm", "yeah", "okay", "you're
 *   welcome") is dropped, as is any turn left empty;
 * - the turns that leaves side by side from the same speaker are joined into one.
 *
 * `spoken()` is the same with every sound taken out: only the words. The quote check and the
 * counts in Delivery read that, so a sound is never a word, a quote or a filler.
 *
 * "Um" and "er" are words the person said, and are kept.
 */
final class FeedbackTranscript
{
    /** What may be inside a sound tag: a letter, then letters, spaces, apostrophes or hyphens. */
    private const TAG_WORDS = '\p{L}[\p{L}\s\'’-]{0,30}?';

    /** A listening sound, however it was spelt or cut off: "mm", "hm", "mhm", "mm-hmm", "Mm-h". */
    private const HUM = '/^(?=[mh-]*m)[mh]+(?:-[mh]*)*$/';

    /** Punctuation that belongs to the end of a sentence, stranded at the start of a turn. */
    private const STRANDED = '/^[\s.,;:!?…]+/u';

    /**
     * @param  list<mixed>  $acknowledgements  Words and phrases that make an acknowledgement (config).
     */
    public static function prepare(Transcript $recorded, array $acknowledgements): Transcript
    {
        $phrases = self::phrasePattern($acknowledgements);
        $turns = [];

        foreach ($recorded->turns as $turn) {
            $text = self::tidy($turn['text']);
            if ($turn['speaker'] === 'interviewer') {
                $text = self::withoutSounds($text);
                if (self::onlyAcknowledges($text, $phrases)) {
                    continue;
                }
            }

            if ($text !== '') {
                $turns[] = ['speaker' => $turn['speaker'], 'text' => $text, 'start_ms' => $turn['start_ms'], 'end_ms' => $turn['end_ms']];
            }
        }

        return new Transcript(self::joined($turns));
    }

    /** A prepared transcript with the sounds taken out: only the words that were said. */
    public static function spoken(Transcript $prepared): Transcript
    {
        $turns = [];
        foreach ($prepared->turns as $turn) {
            $text = self::withoutSounds($turn['text']);
            if ($text !== '') {
                $turns[] = ['speaker' => $turn['speaker'], 'text' => $text, 'start_ms' => $turn['start_ms'], 'end_ms' => $turn['end_ms']];
            }
        }

        return new Transcript(self::joined($turns));
    }

    /**
     * Repairs the brackets of sound tags, tidies their spacing, and drops punctuation stranded at
     * the start of the turn.
     */
    private static function tidy(string $text): string
    {
        $text = (string) preg_replace('/\s+/u', ' ', $text);

        // A "]" that closes nothing is the end of a tag from an earlier turn.
        $depth = 0;
        $kept = '';
        foreach (mb_str_split($text) as $char) {
            if ($char === ']' && $depth === 0) {
                continue;
            }
            $depth += match ($char) {
                '[' => 1,
                ']' => -1,
                default => 0,
            };
            $kept .= $char;
        }

        $text = (string) preg_replace(
            [
                '/\[\s*('.self::TAG_WORDS.')\s*\]/u',     // "[chuckle ]"
                '/\[\s*('.self::TAG_WORDS.')\s*$/u',      // "[chuckle" at the end: its "]" went to a later turn
                '/(?<=[\p{L}\p{N}])\[/u',                  // "weird[laugh]"
                '/\](?=[\p{L}\p{N}])/u',                   // "[laugh]Okay"
            ],
            ['[$1]', '[$1]', ' [', '] '],
            $kept,
        );

        return trim((string) preg_replace([self::STRANDED, '/\s+/u'], ['', ' '], trim($text)));
    }

    private static function withoutSounds(string $text): string
    {
        $text = (string) preg_replace('/\[\s*'.self::TAG_WORDS.'\s*\]/u', ' ', $text);

        return trim((string) preg_replace([self::STRANDED, '/\s+([.,;:!?…])/u', '/\s+/u'], ['', '$1', ' '], trim($text)));
    }

    /**
     * Joins turns side by side from the same speaker.
     *
     * @param  list<array{speaker: 'user'|'interviewer', text: string, start_ms: int|null, end_ms: int|null}>  $turns
     * @return list<array{speaker: 'user'|'interviewer', text: string, start_ms: int|null, end_ms: int|null}>
     */
    private static function joined(array $turns): array
    {
        $joined = [];
        foreach ($turns as $turn) {
            $last = array_key_last($joined);
            if ($last !== null && $joined[$last]['speaker'] === $turn['speaker']) {
                $joined[$last] = [
                    'speaker' => $turn['speaker'],
                    'text' => self::join($joined[$last]['text'], $turn['text']),
                    'start_ms' => $joined[$last]['start_ms'] ?? $turn['start_ms'],
                    'end_ms' => $turn['end_ms'] ?? $joined[$last]['end_ms'],
                ];

                continue;
            }
            $joined[] = $turn;
        }

        return $joined;
    }

    /** Whether a turn says nothing but acknowledgements and listening sounds. */
    private static function onlyAcknowledges(string $text, ?string $phrases): bool
    {
        $text = self::words($text);
        if ($phrases !== null) {
            $text = (string) preg_replace($phrases, ' ', $text);
        }

        foreach (preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (preg_match(self::HUM, trim($word, '-')) !== 1) {
                return false;
            }
        }

        return true;
    }

    /** Lower case, with punctuation (apostrophes included) as spaces, so "You're" is "you re". */
    private static function words(string $text): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}\s-]+/u', ' ', mb_strtolower($text));
    }

    /**
     * One pattern for every configured phrase, as whole words, longest first. A phrase is read
     * the way a turn is, so "you're welcome" matches "You're welcome." and "You’re welcome".
     *
     * @param  list<mixed>  $acknowledgements
     */
    private static function phrasePattern(array $acknowledgements): ?string
    {
        $phrases = [];
        foreach ($acknowledgements as $phrase) {
            $parts = is_string($phrase) ? preg_split('/\s+/u', trim(self::words($phrase)), -1, PREG_SPLIT_NO_EMPTY) : [];
            if ($parts !== [] && $parts !== false) {
                $phrases[] = implode('\s+', array_map(fn (string $part) => preg_quote($part, '/'), $parts));
            }
        }
        if ($phrases === []) {
            return null;
        }
        usort($phrases, fn (string $a, string $b) => strlen($b) <=> strlen($a));

        return '/(?<![\p{L}\p{N}])(?:'.implode('|', $phrases).')(?![\p{L}\p{N}])/u';
    }

    /**
     * Two pieces of one speaker's speech. The host's middleware trims each saved turn, so whether
     * a split fell between words or inside one is lost; a space is assumed, except at a hyphen.
     */
    private static function join(string $before, string $after): string
    {
        return str_ends_with($before, '-') || str_starts_with($after, '-') ? $before.$after : $before.' '.$after;
    }
}
