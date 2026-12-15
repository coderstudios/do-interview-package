<?php

namespace CoderStudios\DoInterview\Debriefs;

use CoderStudios\DoInterview\Brief\InterviewBrief;

/**
 * Turns what the model wrote into the report that is stored and shown. Nothing from the model is
 * trusted as it stands: questions and rubric tags are checked against the brief, quotes against
 * the transcript, and a report that flags distress carries no scores at all.
 *
 * The stored report (version 1):
 *   distressed       bool
 *   message          string|null   the gentle note shown when distressed
 *   summary          string
 *   answers          list of {question_id, question, quote|null, quoted, scores: [{tag, score}], landed, vague}
 *   delivery         {words, speaking_seconds, words_per_minute, filler_count, fillers, comment}
 *   stronger_answer  {question_id, question, text}|null
 *   practise         list of up to three strings
 */
final class DebriefReport
{
    public const VERSION = 1;

    private const MAX_TEXT = 3000;

    /**
     * How many of the model's quotes the person did not say.
     *
     * @param  array<array-key, mixed>  $raw
     */
    public static function quotesNotSaid(array $raw, QuoteCheck $quotes): int
    {
        $missing = 0;
        foreach (self::items($raw['answers'] ?? null) as $answer) {
            $quote = self::text($answer['quote'] ?? null);
            if ($quote !== '' && ! $quotes->said($quote)) {
                $missing++;
            }
        }

        return $missing;
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @return array<string, mixed>
     */
    public static function build(array $raw, InterviewBrief $brief, Delivery $delivery, QuoteCheck $quotes): array
    {
        if (($raw['distress'] ?? false) === true) {
            $message = self::text($raw['distress_message'] ?? null);

            // Safeguard: nothing is scored, whatever else the model wrote.
            return [
                'version' => self::VERSION,
                'distressed' => true,
                'message' => $message !== '' ? $message : DebriefSchema::DISTRESS_MESSAGE,
                'summary' => '',
                'answers' => [],
                'delivery' => $delivery->toArray() + ['comment' => ''],
                'stronger_answer' => null,
                'practise' => [],
            ];
        }

        $questions = [];
        foreach ($brief->questions as $question) {
            $questions[$question['id']] = $question;
        }

        $answers = [];
        foreach (self::items($raw['answers'] ?? null) as $answer) {
            $id = self::text($answer['question_id'] ?? null);
            if (! isset($questions[$id]) || isset($answers[$id])) {
                continue;
            }

            $scores = [];
            foreach (self::items($answer['scores'] ?? null) as $score) {
                $tag = self::text($score['tag'] ?? null);
                $value = $score['score'] ?? null;
                if (in_array($tag, $questions[$id]['rubric_tags'], true) && ! isset($scores[$tag]) && is_int($value) && $value >= 1 && $value <= 5) {
                    $scores[$tag] = ['tag' => $tag, 'score' => $value];
                }
            }

            $quote = QuoteCheck::tidy(self::text($answer['quote'] ?? null));
            $quoted = $quote !== '' && $quotes->said($quote);

            $answers[$id] = [
                'question_id' => $id,
                'question' => $questions[$id]['text'],
                // Never a quote the person did not say.
                'quote' => $quoted ? $quote : null,
                'quoted' => $quoted,
                'scores' => array_values($scores),
                'landed' => self::text($answer['landed'] ?? null),
                'vague' => self::text($answer['vague'] ?? null),
            ];
        }

        $weakest = self::text($raw['weakest_question_id'] ?? null);
        $stronger = self::text($raw['stronger_answer'] ?? null);

        return [
            'version' => self::VERSION,
            'distressed' => false,
            'message' => null,
            'summary' => self::text($raw['summary'] ?? null),
            'answers' => array_values($answers),
            'delivery' => $delivery->toArray() + ['comment' => self::text($raw['delivery_comment'] ?? null)],
            'stronger_answer' => isset($answers[$weakest]) && $stronger !== ''
                ? ['question_id' => $weakest, 'question' => $questions[$weakest]['text'], 'text' => $stronger]
                : null,
            'practise' => array_values(array_filter(array_map(
                fn (string $key) => self::text($raw[$key] ?? null),
                ['practise_first', 'practise_second', 'practise_third'],
            ), fn (string $item) => $item !== '')),
        ];
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private static function items(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? mb_substr(trim($value), 0, self::MAX_TEXT) : '';
    }
}
