<?php

namespace CoderStudios\DoInterview\Brief;

use InvalidArgumentException;

/**
 * The product's own, provider-neutral description of one interview (build.md section 4).
 * Each voice driver renders it into that provider's instructions.
 */
final readonly class InterviewBrief
{
    /** The version of the JSON shape, kept beside a stored brief. */
    public const VERSION = 1;

    /** The language an interview is held in when its scenario names none. */
    public const DEFAULT_LANGUAGE = 'British English';

    /**
     * @param  array{name: string, style: string}  $persona
     * @param  list<array{id: string, text: string, probes: list<string>, rubric_tags: list<string>}>  $questions
     * @param  list<array{tag: string, levels: array<string, string>}>  $rubric
     * @param  list<string>  $boundaries
     * @param  list<array{title: string, url: string}>  $sources
     * @param  string  $language  The language the whole interview is held in, from the scenario
     */
    public function __construct(
        public string $scenario,
        public string $organisation,
        public string $role,
        public array $persona,
        public string $disclosure,
        public int $durationMinutes,
        public array $questions,
        public array $rubric = [],
        public array $boundaries = [],
        public array $sources = [],
        public string $language = self::DEFAULT_LANGUAGE,
    ) {
        if ($this->durationMinutes < 1) {
            throw new InvalidArgumentException('An interview brief needs a duration of at least one minute.');
        }
        if ($this->questions === []) {
            throw new InvalidArgumentException('An interview brief needs at least one question.');
        }
        if (trim($this->disclosure) === '') {
            throw new InvalidArgumentException('An interview brief needs an AI disclosure (build.md design principle 5).');
        }
        if (trim($this->language) === '' || preg_match('/[\r\n]/', $this->language) === 1 || mb_strlen($this->language) > 60) {
            throw new InvalidArgumentException('An interview brief\'s language must be a short name on one line, such as "British English".');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['scenario', 'organisation', 'role', 'persona', 'disclosure', 'duration_minutes', 'questions'] as $key) {
            if (! array_key_exists($key, $data)) {
                throw new InvalidArgumentException("An interview brief is missing \"{$key}\".");
            }
        }

        $questions = [];
        foreach ((array) $data['questions'] as $i => $q) {
            if (! is_array($q) || ! isset($q['text']) || ! is_string($q['text'])) {
                throw new InvalidArgumentException("Question {$i} in the interview brief has no text.");
            }
            $questions[] = [
                'id' => (string) ($q['id'] ?? 'q'.($i + 1)),
                'text' => $q['text'],
                'probes' => array_values(array_map('strval', (array) ($q['probes'] ?? []))),
                'rubric_tags' => array_values(array_map('strval', (array) ($q['rubric_tags'] ?? []))),
            ];
        }

        $rubric = [];
        foreach ((array) ($data['rubric'] ?? []) as $i => $entry) {
            if (! is_array($entry) || ! is_string($entry['tag'] ?? null) || $entry['tag'] === '') {
                throw new InvalidArgumentException("Rubric entry {$i} in the interview brief has no tag.");
            }
            $levels = [];
            foreach ((array) ($entry['levels'] ?? []) as $level => $meaning) {
                $levels[(string) $level] = (string) $meaning;
            }
            $rubric[] = ['tag' => $entry['tag'], 'levels' => $levels];
        }

        $persona = (array) $data['persona'];

        return new self(
            scenario: (string) $data['scenario'],
            organisation: (string) $data['organisation'],
            role: (string) $data['role'],
            persona: ['name' => (string) ($persona['name'] ?? 'the interviewer'), 'style' => (string) ($persona['style'] ?? 'friendly')],
            disclosure: (string) $data['disclosure'],
            durationMinutes: (int) $data['duration_minutes'],
            questions: $questions,
            rubric: $rubric,
            boundaries: array_values(array_map('strval', (array) ($data['boundaries'] ?? []))),
            sources: array_values((array) ($data['sources'] ?? [])),
            // Optional: a brief stored before languages were named is in the default.
            language: is_string($data['language'] ?? null) && trim($data['language']) !== '' ? trim($data['language']) : self::DEFAULT_LANGUAGE,
        );
    }

    /**
     * The same shape fromArray() reads.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'scenario' => $this->scenario,
            'organisation' => $this->organisation,
            'role' => $this->role,
            'persona' => $this->persona,
            'disclosure' => $this->disclosure,
            'duration_minutes' => $this->durationMinutes,
            'questions' => $this->questions,
            'rubric' => $this->rubric,
            'boundaries' => $this->boundaries,
            'sources' => $this->sources,
            'language' => $this->language,
        ];
    }

    public static function fromJsonFile(string $path): self
    {
        if (! is_file($path)) {
            throw new InvalidArgumentException("No interview brief at {$path}.");
        }

        $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($data)) {
            throw new InvalidArgumentException("The interview brief at {$path} is not a JSON object.");
        }

        return self::fromArray($data);
    }
}
