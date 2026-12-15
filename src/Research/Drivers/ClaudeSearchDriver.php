<?php

namespace CoderStudios\DoInterview\Research\Drivers;

use CoderStudios\DoInterview\Reasoning\Drivers\ClaudeApi;
use CoderStudios\DoInterview\Reasoning\PromptComposer;
use CoderStudios\DoInterview\Reasoning\ReasoningException;
use CoderStudios\DoInterview\Reasoning\ReasoningRefused;
use CoderStudios\DoInterview\Reasoning\RunUsage;
use CoderStudios\DoInterview\Reasoning\StageSettings;
use CoderStudios\DoInterview\Reasoning\StructuredPrompt;
use CoderStudios\DoInterview\Research\ResearchDriver;
use CoderStudios\DoInterview\Research\ResearchPack;
use CoderStudios\DoInterview\Research\SearchFindings;
use CoderStudios\DoInterview\Support\Money;
use CoderStudios\DoInterview\Support\Text;
use stdClass;

/**
 * Claude's web search tool (platform.claude.com/docs/en/agents-and-tools/tool-use/web-search-tool,
 * read 15 December 2026). The search runs on Anthropic's servers: the request names the tool, and
 * the answer comes back with the searches, their results and the model's notes in one response.
 *
 * What the documentation settles, and how it is used here:
 * - `max_uses` on the tool is the most searches one request may make. A search that fails still
 *   counts. Every request is sent with what is left of the limit, so a call never goes over it.
 * - `allowed_callers: ["direct"]` is sent with the newer tool versions. Without it they run the
 *   search from a code sandbox ("dynamic filtering"), which is a different data path.
 * - A long turn can stop with stop_reason "pause_turn". The assistant's content is then sent back
 *   as it came and the request made again, a limited number of times.
 * - A search that fails arrives inside an HTTP 200, as a result holding an error code.
 * - `usage.server_tool_use.web_search_requests` is the number of searches billed.
 *
 * What it does not settle: whether web search can be combined with structured outputs. Structured
 * outputs reject citations and web search always cites, so this call asks for plain notes and a
 * second call (ProfiledResearch) turns the notes into the pack.
 */
final class ClaudeSearchDriver implements ResearchDriver
{
    /** The first version of the tool takes no `allowed_callers`: it always searches directly. */
    private const BASIC_TOOL = 'web_search_20250305';

    /** The most pages passed on from one call. */
    private const MAX_SOURCES = 40;

    /**
     * @param  array<string, mixed>  $config  The `do-interview.providers.claude` entry.
     */
    public function __construct(
        private readonly ClaudeApi $api,
        private readonly PromptComposer $composer,
        private readonly array $config,
    ) {}

    public function name(): string
    {
        return ClaudeApi::NAME;
    }

    public function search(StructuredPrompt $prompt, StageSettings $settings, int $maxSearches, int $timeout): SearchFindings
    {
        if (! $this->api->hasKey()) {
            throw ReasoningException::missingCredentials($this->name());
        }

        $composed = $this->composer->compose($this->name(), $prompt);
        $maxSearches = max(1, $maxSearches);
        $deadline = microtime(true) + max(1, $timeout);

        $messages = [['role' => 'user', 'content' => $composed->message]];
        $container = null;

        $notes = [];
        $cited = [];
        $returned = [];
        $errors = [];
        $searches = 0;
        $usage = null;
        $resumes = 0;

        while (true) {
            $body = [
                'model' => $settings->model,
                'max_tokens' => $this->api->maxTokens(),
                'system' => $composed->instructions,
                'messages' => $messages,
                'tools' => [$this->tool($maxSearches - $searches)],
                'output_config' => ['effort' => $settings->effort],
            ];
            if ($container !== null) {
                $body['container'] = $container;
            }

            [$response, $attempts] = $this->api->messages($body, max(1, (int) ceil($deadline - microtime(true))));

            $data = $response->json();
            if (! is_array($data)) {
                throw ReasoningException::unexpectedResponse($this->name(), 'a JSON body', $usage, $attempts);
            }

            $usage = $this->add($usage, $data, $settings->model, $attempts);
            $stop = $data['stop_reason'] ?? null;

            // Before anything is read from the content: a declined request has none worth reading.
            if ($stop === 'refusal') {
                $category = is_array($data['stop_details'] ?? null) ? ReasoningException::code($data['stop_details']['category'] ?? null) : null;

                throw ReasoningRefused::byProvider($this->name(), $category, $usage, $usage->attempts);
            }
            if ($stop === 'max_tokens') {
                throw ReasoningException::truncated($this->name(), $usage, $usage->attempts);
            }
            if ($stop !== 'end_turn' && $stop !== 'pause_turn') {
                throw ReasoningException::unexpectedResponse($this->name(), 'a finished answer', $usage, $usage->attempts);
            }

            foreach ((array) ($data['content'] ?? []) as $block) {
                if (! is_array($block)) {
                    continue;
                }

                $type = $block['type'] ?? null;
                if ($type === 'server_tool_use' && ($block['name'] ?? null) === 'web_search') {
                    $searches++;
                } elseif ($type === 'web_search_tool_result') {
                    $this->readResults($block['content'] ?? null, $returned, $errors);
                } elseif ($type === 'text' && is_string($block['text'] ?? null)) {
                    $notes[] = $this->note($block, $cited);
                }
            }

            if ($stop === 'end_turn') {
                break;
            }

            // Paused: the turn is carried on from where it stopped, with the content sent back
            // exactly as it came. Not when the searches are used up, the allowed number of
            // resumes has been made, or the time has gone: then what was found so far is used.
            $content = $this->rawContent($response->body());
            if ($content === null || $searches >= $maxSearches || $resumes >= $this->maxResumes() || $deadline - microtime(true) < 5) {
                break;
            }

            $resumes++;
            $messages[] = ['role' => 'assistant', 'content' => $content];
            if (is_array($data['container'] ?? null) && is_string($data['container']['id'] ?? null)) {
                $container = $data['container']['id'];
            }
        }

        $sources = array_slice(array_values($cited + $returned), 0, self::MAX_SOURCES);

        // Nothing came back and a search said why: that is a failure, not an organisation nobody
        // has written about.
        if ($sources === [] && $errors !== []) {
            throw ReasoningException::searchFailed($this->name(), $errors[0], $usage, $usage->attempts);
        }

        return new SearchFindings(trim(implode('', $notes)), $sources, $searches, $usage);
    }

    /**
     * @return array<string, mixed>
     */
    private function tool(int $searchesLeft): array
    {
        $type = (string) ($this->config['web_search']['type'] ?? 'web_search_20260318');
        $tool = ['type' => $type, 'name' => 'web_search', 'max_uses' => max(1, $searchesLeft)];

        if ($type !== self::BASIC_TOOL) {
            $tool['allowed_callers'] = ['direct'];
        }

        return $tool;
    }

    private function maxResumes(): int
    {
        return max(0, (int) ($this->config['web_search']['max_resumes'] ?? 3));
    }

    /**
     * One search's results: a list of pages, or an error.
     *
     * @param  array<string, array{url: string, title: string}>  $returned
     * @param  list<string>  $errors
     */
    private function readResults(mixed $content, array &$returned, array &$errors): void
    {
        if (! is_array($content)) {
            return;
        }

        if (($content['type'] ?? null) === 'web_search_tool_result_error') {
            $errors[] = ReasoningException::code($content['error_code'] ?? null) ?? 'unknown';

            return;
        }

        foreach ($content as $result) {
            if (is_array($result) && ($result['type'] ?? null) === 'web_search_result') {
                $this->keep($result, $returned);
            }
        }
    }

    /**
     * A piece of the model's notes, followed by the addresses of the pages it cited for it, so the
     * step that reads the notes can tie each claim to a page.
     *
     * @param  array<array-key, mixed>  $block
     * @param  array<string, array{url: string, title: string}>  $cited
     */
    private function note(array $block, array &$cited): string
    {
        $urls = [];
        foreach (is_array($block['citations'] ?? null) ? $block['citations'] : [] as $citation) {
            if (is_array($citation) && ($url = $this->keep($citation, $cited)) !== null) {
                $urls[$url] = $url;
            }
        }

        return $block['text'].($urls === [] ? '' : ' ['.implode(' ', $urls).']');
    }

    /**
     * @param  array<array-key, mixed>  $page  Anything with a `url` and perhaps a `title`.
     * @param  array<string, array{url: string, title: string}>  $pages
     */
    private function keep(array $page, array &$pages): ?string
    {
        $url = is_string($page['url'] ?? null) ? ResearchPack::cleanUrl($page['url']) : null;
        if ($url === null) {
            return null;
        }

        $pages[$url] ??= ['url' => $url, 'title' => is_string($page['title'] ?? null) ? Text::oneLine($page['title'], 150) : ''];

        return $url;
    }

    /**
     * The response's content exactly as it was sent, for sending back. It is decoded as objects:
     * decoded as arrays, an empty object would go back as an empty list.
     *
     * @return list<mixed>|null
     */
    private function rawContent(string $body): ?array
    {
        $raw = json_decode($body);

        return $raw instanceof stdClass && is_array($raw->content ?? null) && $raw->content !== [] ? array_values($raw->content) : null;
    }

    /**
     * The running total of what the call has used, with this response added. A search is billed on
     * top of the tokens, so the searches the response says it made are added to the estimate.
     *
     * @param  array<array-key, mixed>  $data
     */
    private function add(?RunUsage $total, array $data, string $requestedModel, int $attempts): RunUsage
    {
        $usage = $this->api->usage($data, $requestedModel, $attempts);
        $cost = $usage->estimatedCost;

        $billed = is_array($data['usage'] ?? null) && is_array($data['usage']['server_tool_use'] ?? null)
            ? max(0, (int) (is_numeric($data['usage']['server_tool_use']['web_search_requests'] ?? null) ? $data['usage']['server_tool_use']['web_search_requests'] : 0))
            : 0;
        if ($cost !== null && $billed > 0) {
            $cost = $cost->plus(Money::fromDecimal($billed * (float) ($this->config['web_search']['price_per_search'] ?? 0.01), $cost->currency));
        }

        if ($total === null) {
            return new RunUsage($usage->model, $usage->inputTokens, $usage->outputTokens, $cost, $attempts);
        }

        return new RunUsage(
            $usage->model,
            $total->inputTokens + $usage->inputTokens,
            $total->outputTokens + $usage->outputTokens,
            $total->estimatedCost !== null && $cost !== null ? $total->estimatedCost->plus($cost) : null,
            $total->attempts + $attempts,
        );
    }
}
