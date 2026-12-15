<?php

namespace CoderStudios\DoInterview\Reasoning\Drivers;

use CoderStudios\DoInterview\Reasoning\ReasoningException;
use CoderStudios\DoInterview\Reasoning\RunUsage;
use CoderStudios\DoInterview\Support\Money;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Sleep;

/**
 * The part of talking to Claude's Messages API that every call shares: the key and the version
 * headers, the refusal fallback, one retry after a rate limit or a server error, and reading what
 * a response says it used. The structured-output driver and the web search driver both use it.
 *
 * It uses Laravel's HTTP client, not Anthropic's PHP SDK, so that the package adds no dependency
 * and every request stays under Http::fake() in tests. The cost is that the API version is ours
 * to keep up to date.
 */
final class ClaudeApi
{
    public const NAME = 'claude';

    private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    /**
     * @param  array<string, mixed>  $config  The `do-interview.providers.claude` entry.
     */
    public function __construct(
        private readonly Http $http,
        private readonly array $config,
    ) {}

    /**
     * POST /v1/messages. With `fallbacks` on (the default), Claude's API first retries a declined
     * request on the model Anthropic recommends for that kind of refusal.
     *
     * @param  array<string, mixed>  $body
     * @param  int|null  $timeout  Seconds allowed for the answer, when not the configured one.
     * @return array{Response, int} The response, and how many requests it took.
     *
     * @throws ReasoningException
     */
    public function messages(array $body, ?int $timeout = null): array
    {
        $key = $this->config['api_key'] ?? null;
        if (! is_string($key) || $key === '') {
            throw ReasoningException::missingCredentials(self::NAME);
        }

        $headers = [
            'x-api-key' => $key,
            'anthropic-version' => (string) ($this->config['version'] ?? '2026-10-21'),
        ];
        if ($this->config['fallbacks'] ?? true) {
            $headers['anthropic-beta'] = self::FALLBACK_BETA;
            $body['fallbacks'] = 'default';
        }

        return $this->send($headers, $body, $timeout ?? (int) ($this->config['timeout'] ?? 180));
    }

    /** Whether a key is set. Checked before a prompt is composed, so a missing key is named first. */
    public function hasKey(): bool
    {
        return is_string($this->config['api_key'] ?? null) && $this->config['api_key'] !== '';
    }

    public function maxTokens(): int
    {
        return max(1, (int) ($this->config['max_tokens'] ?? 16000));
    }

    public function currency(): string
    {
        return (string) ($this->config['currency'] ?? 'USD');
    }

    /**
     * Send the request, with one more try after a rate limit or a server error. A request that
     * timed out is not sent again: it may still be running, and billed, at the provider.
     *
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $body
     * @return array{Response, int}
     */
    private function send(array $headers, array $body, int $timeout): array
    {
        $url = rtrim((string) ($this->config['base_url'] ?? 'https://api.anthropic.com/v1'), '/').'/messages';

        for ($attempt = 1; ; $attempt++) {
            try {
                $response = $this->http
                    ->withHeaders($headers)
                    ->acceptJson()
                    ->asJson()
                    ->connectTimeout((int) ($this->config['connect_timeout'] ?? 10))
                    ->timeout(max(1, $timeout))
                    ->post($url, $body);
            } catch (ConnectionException) {
                throw ReasoningException::unreachable(self::NAME, $attempt);
            }

            if ($response->successful()) {
                return [$response, $attempt];
            }

            $status = $response->status();
            if ($attempt === 1 && ($status === 429 || $status >= 500)) {
                Sleep::for($this->retryWait($response))->seconds();

                continue;
            }

            $error = $response->json('error');
            $requestId = $response->json('request_id') ?? $response->header('request-id');

            throw ReasoningException::requestFailed(
                self::NAME,
                $status,
                is_array($error) ? ReasoningException::code($error['type'] ?? null) : null,
                is_string($requestId) && preg_match('/^req_[A-Za-z0-9]{1,64}$/', $requestId) === 1 ? $requestId : null,
                $attempt,
            );
        }
    }

    /** The provider's own `retry-after` when it sends one, within a limit; otherwise a short wait. */
    private function retryWait(Response $response): int
    {
        $asked = $response->header('retry-after');
        $wait = is_numeric($asked) ? (int) ceil((float) $asked) : (int) ($this->config['retry_wait_seconds'] ?? 2);

        return max(0, min($wait, (int) ($this->config['retry_max_wait_seconds'] ?? 20)));
    }

    /**
     * What a response says it used, with an estimate of the cost from the list prices in config.
     *
     * @param  array<array-key, mixed>  $data  The decoded response.
     */
    public function usage(array $data, string $requestedModel, int $attempts): RunUsage
    {
        $model = is_string($data['model'] ?? null) && $data['model'] !== '' ? $data['model'] : $requestedModel;
        $usage = is_array($data['usage'] ?? null) ? $data['usage'] : [];

        $count = fn (string $key): int => max(0, (int) (is_numeric($usage[$key] ?? null) ? $usage[$key] : 0));
        $fresh = $count('input_tokens');
        $written = $count('cache_creation_input_tokens');
        $cached = $count('cache_read_input_tokens');
        $output = $count('output_tokens');
        $input = $fresh + $written + $cached;

        $cost = null;
        if (($price = $this->price($model, $input)) !== null) {
            // A price is in dollars per million tokens, so tokens times price is millionths of a dollar.
            $cost = new Money((int) round(
                $fresh * $price['input'] + $written * $price['cache_write'] + $cached * $price['cache_read'] + $output * $price['output']
            ), $this->currency());
        }

        return new RunUsage($model, $input, $output, $cost, $attempts);
    }

    /**
     * The estimated price list entry for a model, or null when config has none: an unknown model
     * gets no estimate, not a wrong one.
     *
     * @return array{input: float, output: float, cache_write: float, cache_read: float}|null
     */
    private function price(string $model, int $promptTokens): ?array
    {
        $prices = is_array($this->config['prices'] ?? null) ? $this->config['prices'] : [];
        $entry = $prices[$model] ?? null;

        if (! is_array($entry)) {
            // An id with something after the name still gets the name's price; the longest name wins.
            $names = array_filter(array_keys($prices), fn ($name) => is_string($name) && str_starts_with($model, $name.'-'));
            usort($names, fn (string $a, string $b) => strlen($b) <=> strlen($a));
            $entry = $names === [] ? null : $prices[$names[0]];
        }
        if (! is_array($entry)) {
            return null;
        }

        $long = $entry['long_prompt'] ?? null;
        if (is_array($long) && $promptTokens > (int) ($long['over_tokens'] ?? PHP_INT_MAX)) {
            $entry = $long + $entry;
        }

        $input = (float) ($entry['input'] ?? 0);

        return [
            'input' => $input,
            'output' => (float) ($entry['output'] ?? 0),
            'cache_write' => (float) ($entry['cache_write'] ?? $input),
            'cache_read' => (float) ($entry['cache_read'] ?? $input),
        ];
    }
}
