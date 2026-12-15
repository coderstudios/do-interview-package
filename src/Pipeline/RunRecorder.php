<?php

namespace CoderStudios\DoInterview\Pipeline;

use CoderStudios\DoInterview\Models\ProviderRun;
use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Reasoning\RunUsage;
use CoderStudios\DoInterview\Reasoning\StageSettings;
use CoderStudios\DoInterview\Reasoning\StructuredPrompt;
use CoderStudios\DoInterview\Sessions\EndReason;
use CoderStudios\DoInterview\Support\Money;
use CoderStudios\DoInterview\Voice\VoiceManager;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes a row in iv_provider_runs for every AI call: what stage it was, which driver and model,
 * how long it took, what it used and roughly what it cost. Never any content.
 *
 * Recording never throws. An answer that was paid for is not thrown away because its cost row
 * could not be written; the failure is logged instead.
 */
final class RunRecorder
{
    public function __construct(
        private readonly Config $config,
        private readonly VoiceManager $voices,
    ) {}

    public function reasoning(StructuredPrompt $prompt, StageSettings $settings, RunStatus $status, int $durationMs, ?RunUsage $usage, ?string $detail, int $attempts): void
    {
        $this->write($prompt->stage, [
            'profile' => $settings->profile,
            'driver' => $settings->driver,
            'model' => $usage->model ?? $settings->model,
            'status' => $status->value,
            'detail' => $detail,
            'attempts' => max(0, $attempts),
            'duration_ms' => max(0, $durationMs),
            'input_tokens' => $usage?->inputTokens,
            'output_tokens' => $usage?->outputTokens,
            'session_id' => $prompt->sessionId,
            'interview_id' => $prompt->interviewId,
        ], $usage?->estimatedCost);
    }

    /**
     * The voice stage's row, written once when a session ends. The time and the cost come from the
     * seconds the server counted, so both are estimates of what the provider will bill. Returns
     * the cost, or null when the session never started or the driver could not say.
     */
    public function voice(Session $session): ?Money
    {
        $seconds = max(0, (int) $session->seconds_used);
        $failed = $session->end_reason === EndReason::FailedToStart;

        try {
            $cost = $failed ? null : $this->voices->driver($session->provider)->estimateCost($seconds);
        } catch (Throwable) {
            $cost = null;
        }

        $model = $this->config->get("do-interview.providers.{$session->provider}.model");

        $this->write(Stage::Voice, [
            'profile' => $session->profile,
            'driver' => $session->provider,
            'model' => is_string($model) ? $model : null,
            'status' => ($failed ? RunStatus::Failed : RunStatus::Ok)->value,
            'detail' => $session->end_reason?->value,
            'attempts' => 1,
            'duration_ms' => $seconds * 1000,
            'session_id' => $session->id,
            // The interview too, so a cost report can add up an interview from this table alone.
            'interview_id' => $session->interview_id,
        ], $cost);

        return $cost;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function write(Stage $stage, array $row, ?Money $cost): void
    {
        try {
            ProviderRun::query()->create($row + [
                'stage' => $stage->value,
                'estimated_cost_micros' => $cost?->micros,
                'currency' => $cost?->currency,
            ]);
        } catch (Throwable $e) {
            // The class only: a database error message can quote the row.
            Log::error('do-interview.run.not_recorded', ['stage' => $stage->value, 'exception' => $e::class]);
        }
    }
}
