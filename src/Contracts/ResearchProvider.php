<?php

namespace CoderStudios\DoInterview\Contracts;

use CoderStudios\DoInterview\Reasoning\ReasoningException;
use CoderStudios\DoInterview\Research\ResearchPack;
use CoderStudios\DoInterview\Research\ResearchRequest;

/**
 * Research on the web about an organisation and a role, with a source for every fact. The driver,
 * model and effort come from the pipeline profile's research stage.
 */
interface ResearchProvider
{
    /**
     * @return ResearchPack The pack. It is empty when nothing with a source was found.
     *
     * @throws ReasoningException when the provider could not be asked, or failed
     */
    public function research(ResearchRequest $request): ResearchPack;
}
