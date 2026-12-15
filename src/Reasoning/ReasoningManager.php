<?php

namespace CoderStudios\DoInterview\Reasoning;

use CoderStudios\DoInterview\Reasoning\Drivers\ClaudeDriver;
use CoderStudios\DoInterview\Reasoning\Drivers\FakeReasoningDriver;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Manager;

/**
 * Resolves reasoning drivers by name. Which one a call uses comes from the pipeline profile, for
 * the stage the prompt names (see ProfiledReasoning).
 *
 * @method ReasoningDriver driver(string|null $driver = null)
 */
final class ReasoningManager extends Manager
{
    /** The driver of the stage that every host runs: the feedback. */
    public function getDefaultDriver(): string
    {
        $profile = $this->config->get('do-interview.profile', 'default');

        return (string) $this->config->get("do-interview.profiles.{$profile}.debrief.driver", 'claude');
    }

    protected function createClaudeDriver(): ReasoningDriver
    {
        return new ClaudeDriver(
            $this->container->make(Http::class),
            $this->container->make(PromptComposer::class),
            (array) $this->config->get('do-interview.providers.claude', []),
        );
    }

    protected function createFakeDriver(): ReasoningDriver
    {
        return new FakeReasoningDriver;
    }
}
