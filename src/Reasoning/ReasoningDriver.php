<?php

namespace CoderStudios\DoInterview\Reasoning;

/**
 * One vendor's way of doing structured generation. Application code never calls a driver: it asks
 * for the ReasoningProvider contract, which picks the driver from the pipeline profile and records
 * the call.
 */
interface ReasoningDriver
{
    public function name(): string;

    /**
     * @param  array<string, mixed>  $schema
     *
     * @throws ReasoningException
     */
    public function complete(StructuredPrompt $prompt, array $schema, StageSettings $settings): ReasoningResult;
}
