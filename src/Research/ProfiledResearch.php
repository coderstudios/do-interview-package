<?php

namespace CoderStudios\DoInterview\Research;

use CoderStudios\DoInterview\Contracts\ReasoningProvider;
use CoderStudios\DoInterview\Contracts\ResearchProvider;
use CoderStudios\DoInterview\Pipeline\RunRecorder;
use CoderStudios\DoInterview\Pipeline\RunStatus;
use CoderStudios\DoInterview\Pipeline\Stage;
use CoderStudios\DoInterview\Reasoning\ReasoningException;
use CoderStudios\DoInterview\Reasoning\StageSettings;
use CoderStudios\DoInterview\Reasoning\StructuredPrompt;
use Illuminate\Contracts\Config\Repository as Config;
use Throwable;

/**
 * The ResearchProvider the application gets. Research is two calls, both on the research stage of
 * the pipeline profile and both recorded:
 *
 * 1. The stage's research driver searches the web and writes notes. What comes back is a model's
 *    reading of web pages, which is untrusted text.
 * 2. The notes go to the reasoning provider as material, and it writes the pack in a fixed shape.
 *    A fact's source can only be one of the addresses the search returned: the schema lists them,
 *    and the answer is checked again in code. A fact with no such source is dropped.
 *
 * Only the pack goes any further. The notes are never stored and never reach the brief.
 */
final class ProfiledResearch implements ResearchProvider
{
    public const SEARCH_TEMPLATE = 'research';

    public const PACK_TEMPLATE = 'research-pack';

    public function __construct(
        private readonly ResearchManager $drivers,
        private readonly ReasoningProvider $reasoning,
        private readonly RunRecorder $runs,
        private readonly Config $config,
    ) {}

    public function research(ResearchRequest $request): ResearchPack
    {
        $findings = $this->search($request);

        $urls = array_values(array_unique(array_column($findings->sources, 'url')));
        if ($urls === [] || $findings->notes === '') {
            return new ResearchPack;
        }

        $maxFacts = $this->limit('max_facts', 12);
        $maxFactCharacters = $this->limit('max_fact_characters', 300);
        $maxQuestions = $this->limit('max_questions', 8);

        $answer = $this->reasoning->generate(new StructuredPrompt(
            stage: Stage::Research,
            template: self::PACK_TEMPLATE,
            data: ['scenario' => $request->scenario, 'maxFacts' => $maxFacts, 'maxQuestions' => $maxQuestions],
            material: [
                'notes' => $findings->notes,
                'sources' => implode("\n", array_map(fn (array $source) => $source['url'].($source['title'] === '' ? '' : ' | '.$source['title']), $findings->sources)),
            ],
            rules: ResearchSchema::packRules($maxFacts, $maxFactCharacters, $maxQuestions),
            interviewId: $request->interviewId,
        ), ResearchSchema::schema($urls));

        return ResearchPack::fromAnswer($answer, $urls, $maxFacts, $maxFactCharacters, $maxQuestions);
    }

    /** The most searches one call may make: the configured number, within 1 and 10. */
    public function maxSearches(): int
    {
        return max(1, min(10, (int) $this->config->get('do-interview.research.max_searches', 5)));
    }

    private function search(ResearchRequest $request): SearchFindings
    {
        $settings = StageSettings::fromConfig($this->config, Stage::Research);
        $driver = $this->drivers->driver($settings->driver);
        $maxSearches = $this->maxSearches();

        // The organisation and the role are what a person typed, so they travel as material.
        $prompt = new StructuredPrompt(
            stage: Stage::Research,
            template: self::SEARCH_TEMPLATE,
            data: ['scenario' => $request->scenario, 'maxSearches' => $maxSearches],
            material: ['organisation' => $request->organisation, 'role' => $request->role],
            rules: ResearchSchema::searchRules($maxSearches),
            interviewId: $request->interviewId,
        );

        $started = hrtime(true);

        try {
            $findings = $driver->search($prompt, $settings, $maxSearches, max(10, (int) $this->config->get('do-interview.research.timeout', 90)));
        } catch (Throwable $e) {
            $known = $e instanceof ReasoningException;
            $this->runs->reasoning(
                $prompt,
                $settings,
                $known ? $e->status : RunStatus::Failed,
                self::elapsedMs($started),
                $known ? $e->usage : null,
                $known ? $e->detail : 'error',
                $known ? $e->attempts : 1,
            );

            throw $e;
        }

        // The run's row says how many searches it made.
        $this->runs->reasoning($prompt, $settings, RunStatus::Ok, self::elapsedMs($started), $findings->usage, 'searches_'.max(0, $findings->searches), $findings->usage->attempts);

        return $findings;
    }

    private function limit(string $key, int $default): int
    {
        return max(1, (int) $this->config->get("do-interview.research.{$key}", $default));
    }

    private static function elapsedMs(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
