<?php

namespace CoderStudios\DoInterview\Research;

use CoderStudios\DoInterview\Support\Text;

/**
 * What research found: facts, each with the address of the page it came from; how this kind of
 * interview usually runs; and questions that are typically asked. Every part was written by a
 * model from web pages, so it is background for the brief and is never shown as fact.
 *
 * A fact with no source is not a fact here: it is dropped when the pack is made.
 */
final readonly class ResearchPack
{
    /**
     * @param  list<array{text: string, source: string}>  $facts
     * @param  list<string>  $questions
     */
    public function __construct(
        public array $facts = [],
        public string $format = '',
        public array $questions = [],
    ) {}

    /**
     * Build a pack from a model's answer, keeping only what passes the checks: a fact needs text
     * and a source, and the source must be one of the addresses the search really returned.
     *
     * @param  array<array-key, mixed>  $answer
     * @param  list<string>  $foundUrls  The addresses the search returned.
     */
    public static function fromAnswer(array $answer, array $foundUrls, int $maxFacts = 12, int $maxFactCharacters = 300, int $maxQuestions = 8): self
    {
        $found = array_fill_keys($foundUrls, true);
        $facts = [];

        foreach (is_array($answer['facts'] ?? null) ? $answer['facts'] : [] as $fact) {
            if (count($facts) >= $maxFacts) {
                break;
            }
            if (! is_array($fact) || ! is_string($fact['text'] ?? null) || ! is_string($fact['source'] ?? null)) {
                continue;
            }

            $text = Text::oneLine($fact['text'], $maxFactCharacters);
            $source = self::cleanUrl($fact['source']);

            if ($text === '' || $source === null || ! isset($found[$source]) || isset($facts[$text])) {
                continue;
            }

            $facts[$text] = ['text' => $text, 'source' => $source];
        }

        $questions = [];
        foreach (is_array($answer['questions'] ?? null) ? $answer['questions'] : [] as $question) {
            $question = is_string($question) ? Text::oneLine($question, 200) : '';
            if ($question !== '' && count($questions) < $maxQuestions && ! in_array($question, $questions, true)) {
                $questions[] = $question;
            }
        }

        return new self(
            array_values($facts),
            is_string($answer['format'] ?? null) ? Text::oneLine($answer['format'], 400) : '',
            $questions,
        );
    }

    /**
     * A stored pack. Anything that is not in the pack's shape is left out.
     */
    public static function fromArray(mixed $stored): self
    {
        if (! is_array($stored)) {
            return new self;
        }

        $facts = [];
        foreach (is_array($stored['facts'] ?? null) ? $stored['facts'] : [] as $fact) {
            $source = is_array($fact) && is_string($fact['source'] ?? null) ? self::cleanUrl($fact['source']) : null;
            if ($source !== null && is_string($fact['text'] ?? null) && $fact['text'] !== '') {
                $facts[] = ['text' => $fact['text'], 'source' => $source];
            }
        }

        return new self(
            $facts,
            is_string($stored['format'] ?? null) ? $stored['format'] : '',
            array_values(array_filter(is_array($stored['questions'] ?? null) ? $stored['questions'] : [], fn ($question) => is_string($question) && $question !== '')),
        );
    }

    /**
     * An address as it is kept: http or https, of a sensible length, with nothing but an address
     * in it. Anything else is no source.
     */
    public static function cleanUrl(string $url): ?string
    {
        $url = trim($url);

        if ($url === '' || strlen($url) > 500 || preg_match('/[\s<>"\'\x00-\x1f\x7f]/', $url) === 1
            || preg_match('#^https?://#i', $url) !== 1 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $url : null;
    }

    /** There is nothing to use: no fact kept its source. */
    public function isEmpty(): bool
    {
        return $this->facts === [];
    }

    /**
     * The pages the facts came from, each once: the address, and a short form of it for showing
     * (the site's name and the start of the path). A page's own title is never shown: it is
     * whatever the page's author chose to write.
     *
     * @return list<array{url: string, site: string}>
     */
    public function sources(): array
    {
        $sources = [];
        foreach ($this->facts as $fact) {
            $host = (string) preg_replace('/^www\./i', '', mb_strtolower((string) parse_url($fact['source'], PHP_URL_HOST)));
            $path = rtrim((string) parse_url($fact['source'], PHP_URL_PATH), '/');
            $sources[$fact['source']] = ['url' => $fact['source'], 'site' => $host.(mb_strlen($path) > 40 ? mb_substr($path, 0, 40).'…' : $path)];
        }

        return array_values($sources);
    }

    /**
     * @return array{facts: list<array{text: string, source: string}>, format: string, questions: list<string>}
     */
    public function toArray(): array
    {
        return ['facts' => $this->facts, 'format' => $this->format, 'questions' => $this->questions];
    }
}
