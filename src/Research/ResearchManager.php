<?php

namespace CoderStudios\DoInterview\Research;

use CoderStudios\DoInterview\Reasoning\Drivers\ClaudeApi;
use CoderStudios\DoInterview\Reasoning\PromptComposer;
use CoderStudios\DoInterview\Research\Drivers\ClaudeSearchDriver;
use CoderStudios\DoInterview\Research\Drivers\FakeResearchDriver;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Manager;

/**
 * Resolves research drivers by name. Which one a call uses comes from the research stage of the
 * pipeline profile (see ProfiledResearch).
 *
 * @method ResearchDriver driver(string|null $driver = null)
 */
final class ResearchManager extends Manager
{
    public function getDefaultDriver(): string
    {
        $profile = $this->config->get('do-interview.profile', 'default');

        return (string) $this->config->get("do-interview.profiles.{$profile}.research.driver", 'claude');
    }

    protected function createClaudeDriver(): ResearchDriver
    {
        $config = (array) $this->config->get('do-interview.providers.claude', []);

        return new ClaudeSearchDriver(new ClaudeApi($this->container->make(Http::class), $config), $this->container->make(PromptComposer::class), $config);
    }

    protected function createFakeDriver(): ResearchDriver
    {
        return new FakeResearchDriver;
    }
}
