<?php

namespace CoderStudios\DoInterview\Reasoning;

use CoderStudios\DoInterview\Pipeline\RunStatus;
use RuntimeException;

/**
 * A reasoning provider could not give an answer. Messages are safe to log: they never include
 * credentials, the prompt, the material or anything the provider wrote. That is why a provider's
 * own error text is left out and only its error type and request id are kept.
 */
class ReasoningException extends RuntimeException
{
    /** How the run is recorded. */
    public RunStatus $status = RunStatus::Failed;

    /** A short code for the run's row, such as "rate_limit_error" or "http_500". */
    public ?string $detail = null;

    /** What the call used, when the provider said. A refused or cut-off answer can still be billed. */
    public ?RunUsage $usage = null;

    /** Requests made, counting a retry. */
    public int $attempts = 1;

    final public function __construct(string $message)
    {
        parent::__construct($message);
    }

    public static function notConfigured(string $message): self
    {
        return self::make($message, 'not_configured', attempts: 0);
    }

    public static function missingCredentials(string $provider): self
    {
        return self::make("The {$provider} reasoning provider has no API key configured.", 'missing_credentials', attempts: 0);
    }

    public static function missingTemplate(string $provider, string $template): self
    {
        return self::make("No prompt template prompts/{$provider}/{$template}.blade.php was found in the content paths.", 'missing_template', attempts: 0);
    }

    public static function unreachable(string $provider, int $attempts): self
    {
        return self::make("The {$provider} reasoning provider could not be reached, or did not answer in time.", 'unreachable', attempts: $attempts);
    }

    public static function requestFailed(string $provider, int $status, ?string $errorType, ?string $requestId, int $attempts): self
    {
        $message = "The {$provider} reasoning provider rejected the request (HTTP {$status}"
            .($errorType !== null ? ", {$errorType}" : '').')'
            .($requestId !== null ? ", request {$requestId}" : '').'.';

        return self::make($message, $errorType ?? "http_{$status}", attempts: $attempts);
    }

    public static function truncated(string $provider, ?RunUsage $usage, int $attempts): self
    {
        $e = self::make("The {$provider} reasoning provider reached its output limit before finishing the answer.", 'max_tokens', $usage, $attempts);
        $e->status = RunStatus::Truncated;

        return $e;
    }

    public static function unexpectedResponse(string $provider, string $what, ?RunUsage $usage, int $attempts): self
    {
        return self::make("The {$provider} reasoning provider returned a response without {$what}.", 'unexpected_response', $usage, $attempts);
    }

    /**
     * A web search came back with nothing but an error. The code is the provider's own, such as
     * "too_many_requests", already cut down by code().
     */
    public static function searchFailed(string $provider, string $code, ?RunUsage $usage, int $attempts): self
    {
        return self::make("The {$provider} provider's web search failed ({$code}).", "search_{$code}", $usage, $attempts);
    }

    /**
     * Provider-supplied codes are cut down to a safe alphabet and length before they are kept.
     */
    public static function code(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $clean = substr((string) preg_replace('/[^a-z0-9_.-]/', '', strtolower($value)), 0, 48);

        return $clean === '' ? null : $clean;
    }

    protected static function make(string $message, ?string $detail, ?RunUsage $usage = null, int $attempts = 1): static
    {
        $e = new static($message);
        $e->detail = $detail;
        $e->usage = $usage;
        $e->attempts = $attempts;

        return $e;
    }
}
