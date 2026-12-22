<?php

namespace CoderStudios\DoInterview\Http\Controllers;

use CoderStudios\DoInterview\Contracts\SessionGate;
use CoderStudios\DoInterview\Contracts\VoiceProvider;
use CoderStudios\DoInterview\Interviews\InterviewStatus;
use CoderStudios\DoInterview\Models\Brief;
use CoderStudios\DoInterview\Models\Interview;
use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Sessions\DenyAllGate;
use CoderStudios\DoInterview\Sessions\GateUser;
use CoderStudios\DoInterview\Sessions\SessionAllowance;
use CoderStudios\DoInterview\Sessions\SessionOwner;
use CoderStudios\DoInterview\Sessions\SessionRefused;
use CoderStudios\DoInterview\Sessions\SessionStarter;
use CoderStudios\DoInterview\Sessions\TimeWarning;
use CoderStudios\DoInterview\Voice\VoiceProviderException;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * The interview itself: the page a person talks to the interviewer on, and the address that page
 * posts its offer to when they press Start. A session always runs from the interview's own stored
 * brief, and only when the host's gate allows it, for the time the gate grants.
 */
final class SessionController
{
    public function __construct(
        private readonly SessionAllowance $allowance,
        private readonly SessionGate $gate,
    ) {}

    public function show(Request $request, string $interview, VoiceProvider $voice, ViewFactory $views): Response|RedirectResponse
    {
        $record = $this->find($interview);
        $brief = $this->briefOf($record);

        // Not ready, or deleted: the interview's own page says which.
        if ($brief === null) {
            return redirect()->route($this->routeName($request, 'interviews.show'), ['interview' => $record->id]);
        }

        // Asked here as well, so that a person the gate will refuse is told before the page asks
        // for their microphone. Start asks again: this answer is only for what the page shows.
        $user = GateUser::from($request->user());
        $grant = $user === null ? null : $this->gate->allow($user, $record->scenario, $record->minutes);

        $page = $views->make('do-interview::session', [
            'interview' => $record,
            'interviewer' => $brief->interviewBrief()->persona['name'],
            'questionCount' => count($brief->interviewBrief()->questions),
            'refusal' => $grant?->allowed === true ? null : ($grant->reason ?? DenyAllGate::REASON),
            'seconds' => $seconds = $this->allowance->forInterview($record, $grant?->allowed === true ? $grant : null),
            // Start sends the warning again, for the length the gate grants then.
            'warning' => TimeWarning::forSession($seconds),
            'startUrl' => route($this->routeName($request, 'interviews.session.start'), ['interview' => $record->id]),
            'interviewUrl' => route($this->routeName($request, 'interviews.show'), ['interview' => $record->id]),
            // The page must open the provider's events channel before it makes its offer.
            'dataChannel' => $voice->capabilities()->dataChannel,
            // Whether the page records the interview in the browser, for the person to download.
            'audioDownload' => (bool) config('do-interview.audio.download', false),
        ]);

        return response($page)->header('Cache-Control', 'no-store, private');
    }

    public function start(Request $request, string $interview, VoiceProvider $voice, SessionStarter $starter): JsonResponse
    {
        $record = $this->find($interview);
        $brief = $this->briefOf($record);

        if ($brief === null) {
            return response()->json(['message' => 'This interview is not ready to start.'], 409);
        }

        // Read the offer from the raw body: the host app's TrimStrings middleware would strip the
        // final CRLF, and an SDP whose last line is unterminated can be rejected.
        $raw = json_decode($request->getContent(), true);
        $validated = Validator::make(['sdp' => is_array($raw) ? ($raw['sdp'] ?? null) : null], [
            'sdp' => ['required', 'string', 'max:20000', 'starts_with:v=0'],
        ])->validate();

        // The gate is asked again here, however long ago intake was: whoever presses Start is the
        // one it answers for, and what it grants now is how long this session runs.
        $user = GateUser::from($request->user());
        abort_if($user === null, 403);

        $grant = $this->gate->allow($user, $record->scenario, $record->minutes);
        if (! $grant->allowed) {
            Log::info('do-interview.session.not_allowed', ['interview' => $record->id]);

            return $this->refused($grant->reason);
        }

        $seconds = $this->allowance->forInterview($record, $grant);

        try {
            [$session, $client] = $starter->start(
                owner: SessionOwner::fromRequest($request, forNewSession: true),
                brief: $brief->interviewBrief(),
                scenario: $record->scenario,
                secondsAllowed: $seconds,
                sdpOffer: $validated['sdp'],
                hostReference: $grant->hostReference ?? $record->host_reference,
                interviewId: $record->id,
                reserve: fn (Session $session) => $this->gate->reserve($user, $session, $grant),
            );
        } catch (SessionRefused $e) {
            Log::info('do-interview.session.not_reserved', ['interview' => $record->id]);

            return $this->refused($e->reason);
        } catch (VoiceProviderException $e) {
            // Not the message: the provider's own words could quote the brief, which was written
            // from a person's CV.
            Log::warning('do-interview.session.start_failed', ['interview' => $record->id, 'provider' => $voice->name(), 'error' => $e::class, 'status' => $e->status]);

            return response()->json(['message' => 'The interview could not start. Try again in a moment.'], 502);
        }

        Log::info('do-interview.session.started', [
            'session' => $session->id,
            'interview' => $record->id,
            'provider' => $client->provider,
            'max_seconds' => $seconds,
        ]);

        $feedback = $this->routeName($request, 'feedback');

        return response()->json([
            ...$client->toBrowser(),
            'id' => $session->id,
            'seconds_allowed' => $seconds,
            // When to tell the interviewer that time is nearly up, for this session's length. Null: never.
            'warning' => TimeWarning::forSession($seconds)?->toArray(),
            'ended_url' => route($this->routeName($request, 'sessions.ended'), ['session' => $session->id]),
            'turns_url' => route($this->routeName($request, 'sessions.turns'), ['session' => $session->id]),
            // Where the feedback will be, once the session has ended.
            'feedback_url' => config('do-interview.debrief.enabled', true) && Route::has($feedback) ? route($feedback, ['session' => $session->id]) : null,
        ], 201);
    }

    /** The gate said no. Its reason is the host's own words, written for the person. */
    private function refused(?string $reason): JsonResponse
    {
        return response()->json(['message' => $reason ?? DenyAllGate::REASON, 'refused' => true], 403);
    }

    private function find(string $interview): Interview
    {
        // Looked up here, not by route binding, so it works whatever middleware the host has set.
        $record = Interview::query()->find($interview);
        abort_if($record === null, 404);
        abort_unless(Gate::allows('do-interview.view', $record), 403);

        return $record;
    }

    /** The interview's brief, if a session may be run from it now. */
    private function briefOf(Interview $record): ?Brief
    {
        if ($record->content_deleted_at !== null || $record->status !== InterviewStatus::Ready) {
            return null;
        }

        return $record->brief;
    }

    /** A route in the same group as the current one, so the controller works under any name prefix. */
    private function routeName(Request $request, string $name): string
    {
        return Str::beforeLast((string) $request->route()?->getName(), 'interviews.').$name;
    }
}
