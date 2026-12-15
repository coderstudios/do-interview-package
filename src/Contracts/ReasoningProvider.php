<?php

namespace CoderStudios\DoInterview\Contracts;

use CoderStudios\DoInterview\Reasoning\ReasoningException;
use CoderStudios\DoInterview\Reasoning\ReasoningRefused;
use CoderStudios\DoInterview\Reasoning\StructuredPrompt;

/**
 * Structured generation against a JSON schema: the brief and the feedback are written this way.
 * The driver, model and effort come from the pipeline profile, for the stage the prompt names.
 */
interface ReasoningProvider
{
    /**
     * @param  array<string, mixed>  $schema  A JSON schema. The answer is held to it as it is written.
     * @return array<string, mixed> The answer, decoded.
     *
     * @throws ReasoningRefused when the provider declined to answer
     * @throws ReasoningException for every other failure
     */
    public function generate(StructuredPrompt $prompt, array $schema): array;
}
