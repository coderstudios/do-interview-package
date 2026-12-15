<?php

namespace CoderStudios\DoInterview\Research;

use CoderStudios\DoInterview\Reasoning\ReasoningException;
use CoderStudios\DoInterview\Reasoning\StageSettings;
use CoderStudios\DoInterview\Reasoning\StructuredPrompt;

/**
 * One vendor's way of searching the web. Application code never calls a driver: it asks for the
 * ResearchProvider contract, which picks the driver from the pipeline profile, records the call
 * and checks what comes back.
 */
interface ResearchDriver
{
    public function name(): string;

    /**
     * Search the web as the prompt asks and write notes on what was found.
     *
     * @param  int  $maxSearches  The most searches this call may make.
     * @param  int  $timeout  Seconds allowed for each request.
     *
     * @throws ReasoningException
     */
    public function search(StructuredPrompt $prompt, StageSettings $settings, int $maxSearches, int $timeout): SearchFindings;
}
