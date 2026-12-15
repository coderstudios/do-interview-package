<?php

namespace CoderStudios\DoInterview\Reasoning\Drivers;

use CoderStudios\DoInterview\Reasoning\PromptComposer;
use CoderStudios\DoInterview\Reasoning\ReasoningDriver;
use CoderStudios\DoInterview\Reasoning\ReasoningException;
use CoderStudios\DoInterview\Reasoning\ReasoningRefused;
use CoderStudios\DoInterview\Reasoning\ReasoningResult;
use CoderStudios\DoInterview\Reasoning\StageSettings;
use CoderStudios\DoInterview\Reasoning\StructuredPrompt;
use Illuminate\Http\Client\Factory as Http;

/**
 * Claude's Messages API, with structured outputs (platform.claude.com/docs, read 14 December 2026).
 *
 * One request per call, not streamed: POST /v1/messages with the schema in output_config.format,
 * so the answer is held to the schema as it is written, and the effort in output_config.effort.
 * `thinking` is left out on purpose: the current models think as much as the effort calls for, and
 * two of them reject a request that tries to turn thinking off.
 *
 * A refusal arrives as an ordinary HTTP 200 with stop_reason "refusal", so the stop reason is
 * checked before anything is read from the content. With `fallbacks` on (the default), Claude's
 * API first retries a declined request on the model Anthropic recommends for that kind of refusal;
 * the response's own `model` says which model answered, and that is the one recorded and priced.
 *
 * The request itself, its retry and the reading of what it used are in ClaudeApi.
 */
final class ClaudeDriver implements ReasoningDriver
{
    private readonly ClaudeApi $api;

    /**
     * @param  array<string, mixed>  $config  The `do-interview.providers.claude` entry.
     */
    public function __construct(Http $http, private readonly PromptComposer $composer, array $config)
    {
        $this->api = new ClaudeApi($http, $config);
    }

    public function name(): string
    {
        return ClaudeApi::NAME;
    }

    public function complete(StructuredPrompt $prompt, array $schema, StageSettings $settings): ReasoningResult
    {
        if (! $this->api->hasKey()) {
            throw ReasoningException::missingCredentials($this->name());
        }

        $composed = $this->composer->compose($this->name(), $prompt);

        $body = [
            'model' => $settings->model,
            'max_tokens' => $this->api->maxTokens(),
            'system' => $composed->instructions,
            'messages' => [['role' => 'user', 'content' => $composed->message]],
            'output_config' => [
                'effort' => $settings->effort,
                'format' => ['type' => 'json_schema', 'schema' => $schema],
            ],
        ];

        [$response, $attempts] = $this->api->messages($body);

        $data = $response->json();
        if (! is_array($data)) {
            throw ReasoningException::unexpectedResponse($this->name(), 'a JSON body', null, $attempts);
        }

        $usage = $this->api->usage($data, $settings->model, $attempts);
        $stop = $data['stop_reason'] ?? null;

        // Before anything is read from the content: a declined request has none worth reading.
        if ($stop === 'refusal') {
            $category = is_array($data['stop_details'] ?? null) ? ReasoningException::code($data['stop_details']['category'] ?? null) : null;

            throw ReasoningRefused::byProvider($this->name(), $category, $usage, $attempts);
        }
        if ($stop === 'max_tokens') {
            throw ReasoningException::truncated($this->name(), $usage, $attempts);
        }
        if ($stop !== 'end_turn') {
            throw ReasoningException::unexpectedResponse($this->name(), 'a finished answer', $usage, $attempts);
        }

        foreach ((array) ($data['content'] ?? []) as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $output = json_decode($block['text'], true);
                if (is_array($output)) {
                    return new ReasoningResult($output, $usage);
                }
                break;
            }
        }

        throw ReasoningException::unexpectedResponse($this->name(), 'an answer in the shape of the schema', $usage, $attempts);
    }
}
