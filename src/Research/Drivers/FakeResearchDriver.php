<?php

namespace CoderStudios\DoInterview\Research\Drivers;

use CoderStudios\DoInterview\Reasoning\ReasoningException;
use CoderStudios\DoInterview\Reasoning\RunUsage;
use CoderStudios\DoInterview\Reasoning\StageSettings;
use CoderStudios\DoInterview\Reasoning\StructuredPrompt;
use CoderStudios\DoInterview\Research\ResearchDriver;
use CoderStudios\DoInterview\Research\SearchFindings;

/**
 * A research driver that searches nothing, for tests and offline development. Queue findings with
 * respondWith(). With nothing queued it returns plain notes and two example pages, so the pages
 * that show sources can be looked at without spending anything.
 */
final class FakeResearchDriver implements ResearchDriver
{
    /** @var list<array{prompt: StructuredPrompt, settings: StageSettings, maxSearches: int, timeout: int}> */
    public array $calls = [];

    /** @var list<SearchFindings|ReasoningException> */
    private array $queued = [];

    public function name(): string
    {
        return 'fake';
    }

    /**
     * The next call returns these findings, or throws this exception.
     */
    public function respondWith(SearchFindings|ReasoningException $findings): self
    {
        $this->queued[] = $findings;

        return $this;
    }

    public function search(StructuredPrompt $prompt, StageSettings $settings, int $maxSearches, int $timeout): SearchFindings
    {
        $this->calls[] = ['prompt' => $prompt, 'settings' => $settings, 'maxSearches' => $maxSearches, 'timeout' => $timeout];

        $findings = array_shift($this->queued) ?? new SearchFindings(
            "Example note: the organisation describes its work on its own site. https://example.com/about\nExample note: its careers page says how it interviews. https://example.org/careers",
            [['url' => 'https://example.com/about', 'title' => 'About us'], ['url' => 'https://example.org/careers', 'title' => 'Careers']],
            1,
            new RunUsage($settings->model),
        );

        if ($findings instanceof ReasoningException) {
            throw $findings;
        }

        return $findings;
    }
}
