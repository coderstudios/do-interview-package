<?php

namespace CoderStudios\DoInterview\Http\Controllers;

use CoderStudios\DoInterview\Brief\InterviewBrief;
use CoderStudios\DoInterview\Content\ContentRepository;
use CoderStudios\DoInterview\Contracts\VoiceProvider;
use CoderStudios\DoInterview\Sessions\SessionAllowance;
use CoderStudios\DoInterview\Sessions\SessionOwner;
use CoderStudios\DoInterview\Sessions\SessionStarter;
use CoderStudios\DoInterview\Sessions\TimeWarning;
use CoderStudios\DoInterview\Voice\VoiceProviderException;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * M0 voice spike (build.md section 11): a short interview from a fixed brief, to judge
 * whether the voice quality is good enough to continue. Not the product's session flow.
 */
final class SpikeController
{
    public function __construct(
        private readonly ContentRepository $content,
        private readonly SessionAllowance $allowance,
    ) {}

    public function show(VoiceProvider $voice, ViewFactory $views): View
    {
        $brief = $this->brief();

        return $views->make('do-interview::spike', [
            'brief' => $brief,
            'provider' => $voice->name(),
            'voiceName' => config("do-interview.providers.{$voice->name()}.voice"),
            'maxSeconds' => $seconds = $this->allowance->seconds($brief),
            'warning' => TimeWarning::forSession($seconds),
            'pricePerMinute' => $voice->estimateCost(60)->toDecimal(),
        ]);
    }

    public function start(Request $request, VoiceProvider $voice, SessionStarter $starter): JsonResponse
    {
        // Read the offer from the raw body: the host app's TrimStrings middleware would strip the
        // final CRLF, and an SDP whose last line is unterminated can be rejected.
        $raw = json_decode($request->getContent(), true);
        $validated = Validator::make(['sdp' => is_array($raw) ? ($raw['sdp'] ?? null) : null], [
            'sdp' => ['required', 'string', 'max:20000', 'starts_with:v=0'],
        ])->validate();

        $brief = $this->brief();
        $maxSeconds = $this->allowance->seconds($brief);

        try {
            [$record, $session] = $starter->start(
                owner: SessionOwner::fromRequest($request, forNewSession: true),
                brief: $brief,
                scenario: $this->scenarioName(),
                secondsAllowed: $maxSeconds,
                sdpOffer: $validated['sdp'],
            );
        } catch (VoiceProviderException $e) {
            Log::warning('do-interview.spike.start_failed', ['provider' => $voice->name(), 'error' => $e->getMessage()]);

            return response()->json(['message' => 'The voice service could not start a session. Try again in a moment.'], 502);
        }

        // Cost tracking starts here; M1 moves this into provider_runs.
        Log::info('do-interview.spike.session_started', [
            'session' => $record->id,
            'provider' => $session->provider,
            'session_id' => $session->providerSessionId,
            'user_id' => $record->user_id,
            'max_seconds' => $maxSeconds,
            'max_cost_usd' => $voice->estimateCost($maxSeconds)->toDecimal(),
        ]);

        return response()->json([
            ...$session->toBrowser(),
            'id' => $record->id,
            'ended_url' => route('do-interview.spike.ended', ['session' => $record->id]),
            'turns_url' => route('do-interview.spike.turns', ['session' => $record->id]),
            // Where the feedback will be, once the session has ended.
            'feedback_url' => config('do-interview.debrief.enabled', true) ? route('do-interview.spike.feedback', ['session' => $record->id]) : null,
        ], 201);
    }

    private function brief(): InterviewBrief
    {
        return $this->content->scenario($this->scenarioName());
    }

    private function scenarioName(): string
    {
        return (string) config('do-interview.spike.scenario', 'sample-apprenticeship');
    }
}
