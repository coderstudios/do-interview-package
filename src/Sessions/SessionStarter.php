<?php

namespace CoderStudios\DoInterview\Sessions;

use Closure;
use CoderStudios\DoInterview\Brief\InterviewBrief;
use CoderStudios\DoInterview\Contracts\VoiceProvider;
use CoderStudios\DoInterview\Events\SessionStarted;
use CoderStudios\DoInterview\Jobs\CloseProviderSession;
use CoderStudios\DoInterview\Jobs\EndSessionAtDeadline;
use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Support\HostEvents;
use CoderStudios\DoInterview\Voice\ClientSession;
use CoderStudios\DoInterview\Voice\SessionOptions;
use CoderStudios\DoInterview\Voice\VoiceProviderException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Starts a voice session and makes sure the server can stop it: the row is written before the
 * provider is asked for anything, and the stop is queued as soon as the provider answers.
 */
final class SessionStarter
{
    public function __construct(private readonly VoiceProvider $voice) {}

    /**
     * @param  (Closure(Session): void)|null  $reserve  The gate's `reserve()`, for a session a gate
     *                                                  allowed. It runs once, after the row is
     *                                                  written and before the provider is asked.
     * @return array{Session, ClientSession}
     *
     * @throws VoiceProviderException when the provider would not start a session. The row is then
     *                                recorded as failed_to_start.
     * @throws Throwable whatever `$reserve` threw. The row is then recorded as refused.
     */
    public function start(SessionOwner $owner, InterviewBrief $brief, string $scenario, int $secondsAllowed, string $sdpOffer, ?string $hostReference = null, ?string $interviewId = null, ?Closure $reserve = null): array
    {
        // One open session per person: starting another ends the one before it.
        foreach (Session::query()->openFor($owner)->get() as $previous) {
            if ($previous->end(EndReason::Replaced)) {
                $this->queue(fn () => CloseProviderSession::dispatch($previous->id), $previous);
            }
        }

        // The row comes first, so no paid session can exist without a record and a deadline.
        $record = Session::open(
            owner: $owner,
            scenario: $scenario,
            provider: $this->voice->name(),
            profile: (string) config('do-interview.profile', 'default'),
            secondsAllowed: $secondsAllowed,
            hostReference: $hostReference,
            interviewId: $interviewId,
        );

        // The host holds what the session costs before the provider is asked for anything. Ending
        // the row tells the host it was abandoned, which is where it gives back what it held.
        if ($reserve !== null) {
            try {
                $reserve($record);
            } catch (Throwable $e) {
                $record->end(EndReason::Refused);

                throw $e;
            }
        }

        try {
            $session = $this->voice->startSession($brief, new SessionOptions(maxSeconds: $secondsAllowed, sdpOffer: $sdpOffer));
        } catch (Throwable $e) {
            $record->end(EndReason::FailedToStart);

            throw $e;
        }

        $record->markStarted($session->providerSessionId);

        // The fast path of the stop. If the queue can't take the job, the scheduled command still
        // ends the session, up to a minute later.
        $this->queue(
            fn () => EndSessionAtDeadline::dispatch($record->id)->delay($record->must_end_by->addSeconds(SessionStopper::graceSeconds())),
            $record,
        );

        // The host is told once the stop is in place.
        HostEvents::fire($record, new SessionStarted($record->withoutRelations()));

        return [$record, $session];
    }

    /**
     * @param  callable(): mixed  $dispatch
     */
    private function queue(callable $dispatch, Session $session): void
    {
        try {
            $dispatch();
        } catch (Throwable $e) {
            Log::error('do-interview.stop.not_queued', ['session' => $session->id, 'error' => $e::class]);
        }
    }
}
