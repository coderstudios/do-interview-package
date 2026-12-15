<?php

namespace CoderStudios\DoInterview\Reasoning\Drivers;

use CoderStudios\DoInterview\Reasoning\ReasoningDriver;
use CoderStudios\DoInterview\Reasoning\ReasoningException;
use CoderStudios\DoInterview\Reasoning\ReasoningResult;
use CoderStudios\DoInterview\Reasoning\RunUsage;
use CoderStudios\DoInterview\Reasoning\StageSettings;
use CoderStudios\DoInterview\Reasoning\StructuredPrompt;

/**
 * A reasoning driver that calls nothing, for tests and offline development.
 *
 * Queue answers with respondWith(). With nothing queued it writes a plain answer in the shape of
 * the schema, so a page that shows the result can be looked at without spending anything.
 */
final class FakeReasoningDriver implements ReasoningDriver
{
    /** @var list<array{prompt: StructuredPrompt, schema: array<string, mixed>, settings: StageSettings}> */
    public array $calls = [];

    /** @var list<array<string, mixed>|ReasoningException> */
    private array $queued = [];

    public function name(): string
    {
        return 'fake';
    }

    /**
     * The next call returns this answer, or throws this exception.
     *
     * @param  array<string, mixed>|ReasoningException  $answer
     */
    public function respondWith(array|ReasoningException $answer): self
    {
        $this->queued[] = $answer;

        return $this;
    }

    public function complete(StructuredPrompt $prompt, array $schema, StageSettings $settings): ReasoningResult
    {
        $this->calls[] = ['prompt' => $prompt, 'schema' => $schema, 'settings' => $settings];

        $answer = array_shift($this->queued) ?? (array) self::example($schema);
        if ($answer instanceof ReasoningException) {
            throw $answer;
        }

        return new ReasoningResult($answer, new RunUsage($settings->model));
    }

    /**
     * A plain value in the shape of a schema.
     *
     * @param  array<array-key, mixed>  $schema
     */
    public static function example(array $schema): mixed
    {
        if (array_key_exists('const', $schema)) {
            return $schema['const'];
        }
        if (is_array($schema['enum'] ?? null) && $schema['enum'] !== []) {
            return array_values($schema['enum'])[0];
        }
        foreach (['anyOf', 'allOf'] as $list) {
            if (is_array($schema[$list] ?? null) && is_array($schema[$list][0] ?? null)) {
                return self::example($schema[$list][0]);
            }
        }

        $type = $schema['type'] ?? 'string';
        $type = is_array($type) ? ($type[0] ?? 'string') : $type;

        return match ($type) {
            'object' => array_map(
                fn (mixed $property) => self::example(is_array($property) ? $property : []),
                is_array($schema['properties'] ?? null) ? $schema['properties'] : [],
            ),
            'array' => [self::example(is_array($schema['items'] ?? null) ? $schema['items'] : [])],
            'integer' => 3,
            'number' => 3.0,
            'boolean' => false,
            'null' => null,
            default => 'Example text.',
        };
    }
}
