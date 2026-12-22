<?php

namespace CoderStudios\DoInterview\Brief;

use CoderStudios\DoInterview\Models\Interview;
use CoderStudios\DoInterview\Support\Text;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * Makes an interview's brief from a scenario (the seed) and either a model's answer or nothing.
 *
 * This is where a model's writing is checked. The brief is later rendered into the interviewer's
 * instructions, and the model wrote it after reading a CV and an advert from a stranger, so every
 * field it wrote is held to one line and a length limit, and anything over the limit is dropped,
 * not trimmed. The disclosure, the boundaries and the rubric are always the scenario's own.
 */
final class BriefBuilder
{
    private const MAX_NAME_CHARACTERS = 40;

    private const MAX_STYLE_CHARACTERS = 80;

    /** The organisation and the role were typed by the person, and are read out by the interviewer. */
    private const MAX_LABEL_CHARACTERS = 120;

    public function __construct(private readonly Config $config) {}

    /** How many questions suit an interview of this length. */
    public function questionCount(int $minutes): int
    {
        $each = max(0.5, (float) $this->config->get('do-interview.brief.minutes_per_question', 2));
        $least = max(1, (int) $this->config->get('do-interview.brief.min_questions', 3));
        $most = max($least, (int) $this->config->get('do-interview.brief.max_questions', 12));

        return max($least, min($most, (int) round($minutes / $each)));
    }

    public function maxQuestionCharacters(): int
    {
        return max(40, (int) $this->config->get('do-interview.brief.max_question_characters', 300));
    }

    public function maxProbeCharacters(): int
    {
        return max(20, (int) $this->config->get('do-interview.brief.max_probe_characters', 200));
    }

    public function maxProbes(): int
    {
        return max(0, (int) $this->config->get('do-interview.brief.max_probes', 3));
    }

    /**
     * The scenario's rubric tags.
     *
     * @return list<string>
     */
    public static function tags(InterviewBrief $seed): array
    {
        return array_values(array_unique(array_column($seed->rubric, 'tag')));
    }

    /**
     * A brief from a model's answer, or null when the answer fails the checks: too few of its
     * questions could be used.
     *
     * @param  array<string, mixed>  $raw  The model's answer, in BriefSchema's shape.
     */
    public function generated(array $raw, InterviewBrief $seed, Interview $interview): ?InterviewBrief
    {
        $target = $this->questionCount($interview->minutes);
        $tags = self::tags($seed);
        $questions = [];

        foreach ((array) ($raw['questions'] ?? []) as $question) {
            // One over the number asked for is let through; any more are left out.
            if (count($questions) > $target) {
                break;
            }
            if (! is_array($question) || ! is_string($question['text'] ?? null)) {
                continue;
            }

            $text = Text::oneLine($question['text']);
            if ($text === '' || mb_strlen($text) > $this->maxQuestionCharacters()) {
                continue;
            }

            $questionTags = array_values(array_unique(array_intersect(
                array_filter((array) ($question['rubric_tags'] ?? []), 'is_string'),
                $tags,
            )));
            // With no tag the answer could not be scored.
            if ($tags !== [] && $questionTags === []) {
                continue;
            }

            $probes = [];
            foreach ((array) ($question['follow_ups'] ?? []) as $probe) {
                $probe = is_string($probe) ? Text::oneLine($probe) : '';
                if ($probe !== '' && mb_strlen($probe) <= $this->maxProbeCharacters() && count($probes) < $this->maxProbes()) {
                    $probes[] = $probe;
                }
            }

            $questions[] = ['id' => 'q'.(count($questions) + 1), 'text' => $text, 'probes' => $probes, 'rubric_tags' => $questionTags];
        }

        if (count($questions) < max(2, $target - 1)) {
            return null;
        }

        $name = is_string($raw['interviewer_name'] ?? null) ? Text::oneLine($raw['interviewer_name']) : '';
        $style = is_string($raw['interviewer_style'] ?? null) ? Text::oneLine($raw['interviewer_style']) : '';

        return $this->assemble($seed, $interview, $questions, [
            // A name is letters, with a space, a hyphen or an apostrophe at most.
            'name' => preg_match('/^\p{L}[\p{L} \'’-]*$/u', $name) === 1 && mb_strlen($name) <= self::MAX_NAME_CHARACTERS ? $name : $seed->persona['name'],
            'style' => $style !== '' && mb_strlen($style) <= self::MAX_STYLE_CHARACTERS ? $style : $seed->persona['style'],
        ]);
    }

    /**
     * The scenario's own questions, for this person's organisation, role and minutes.
     */
    public function fallback(InterviewBrief $seed, Interview $interview): InterviewBrief
    {
        return $this->assemble(
            $seed,
            $interview,
            array_slice($seed->questions, 0, $this->questionCount($interview->minutes) + 1),
            $seed->persona,
        );
    }

    /**
     * @param  list<array{id: string, text: string, probes: list<string>, rubric_tags: list<string>}>  $questions
     * @param  array{name: string, style: string}  $persona
     */
    private function assemble(InterviewBrief $seed, Interview $interview, array $questions, array $persona): InterviewBrief
    {
        $organisation = Text::oneLine((string) $interview->organisation, self::MAX_LABEL_CHARACTERS);
        $role = Text::oneLine((string) $interview->role, self::MAX_LABEL_CHARACTERS);

        return new InterviewBrief(
            scenario: $seed->scenario,
            organisation: $organisation !== '' ? $organisation : $seed->organisation,
            role: $role !== '' ? $role : $seed->role,
            persona: $persona,
            disclosure: $seed->disclosure,
            durationMinutes: max(1, $interview->minutes),
            questions: $questions,
            rubric: $seed->rubric,
            boundaries: $seed->boundaries,
            sources: [],
            language: $seed->language,
        );
    }
}
