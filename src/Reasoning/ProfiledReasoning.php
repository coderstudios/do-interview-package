<?php

namespace CoderStudios\DoInterview\Reasoning;

use CoderStudios\DoInterview\Contracts\ReasoningProvider;
use CoderStudios\DoInterview\Pipeline\RunRecorder;
use CoderStudios\DoInterview\Pipeline\RunStatus;
use Illuminate\Contracts\Config\Repository as Config;
use Throwable;

/**
 * The ReasoningProvider the application gets. It reads the prompt's stage from the pipeline
 * profile, hands the call to that stage's driver, and records the run whether it worked or not.
 * Recording lives here, not in the drivers, so that no driver can forget a failed call.
 */
final class ProfiledReasoning implements ReasoningProvider
{
    public function __construct(
        private readonly ReasoningManager $drivers,
        private readonly RunRecorder $runs,
        private readonly Config $config,
    ) {}

    public function generate(StructuredPrompt $prompt, array $schema): array
    {
        // A mistake in the schema or the profile is the programmer's, and no call is made for it.
        SchemaCheck::assertUsable($schema);
        $settings = StageSettings::fromConfig($this->config, $prompt->stage);
        $driver = $this->drivers->driver($settings->driver);

        $started = hrtime(true);

        try {
            $result = $driver->complete($prompt, $schema, $settings);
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

        $this->runs->reasoning($prompt, $settings, RunStatus::Ok, self::elapsedMs($started), $result->usage, null, $result->usage->attempts);

        return $result->output;
    }

    private static function elapsedMs(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
