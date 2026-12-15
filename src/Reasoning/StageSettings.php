<?php

namespace CoderStudios\DoInterview\Reasoning;

use CoderStudios\DoInterview\Pipeline\Stage;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * One stage's entry in the active pipeline profile: which driver, which model, how much effort.
 */
final readonly class StageSettings
{
    public const EFFORTS = ['low', 'medium', 'high', 'xhigh', 'max'];

    public function __construct(
        public string $profile,
        public Stage $stage,
        public string $driver,
        public string $model,
        public string $effort,
    ) {}

    public static function fromConfig(Config $config, Stage $stage): self
    {
        $profile = (string) $config->get('do-interview.profile', 'default');
        $entry = $config->get("do-interview.profiles.{$profile}.{$stage->value}");

        if (! is_array($entry) || ! is_string($entry['driver'] ?? null) || $entry['driver'] === '') {
            throw ReasoningException::notConfigured("The pipeline profile \"{$profile}\" names no driver for the {$stage->value} stage.");
        }

        $model = $entry['model'] ?? null;
        $effort = $entry['effort'] ?? null;

        if (! is_string($model) || $model === '') {
            throw ReasoningException::notConfigured("The pipeline profile \"{$profile}\" names no model for the {$stage->value} stage.");
        }
        if (! is_string($effort) || ! in_array($effort, self::EFFORTS, true)) {
            throw ReasoningException::notConfigured("The pipeline profile \"{$profile}\" needs an effort for the {$stage->value} stage: one of ".implode(', ', self::EFFORTS).'.');
        }

        return new self($profile, $stage, $entry['driver'], $model, $effort);
    }
}
