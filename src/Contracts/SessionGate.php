<?php

namespace CoderStudios\DoInterview\Contracts;

use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Sessions\GateResult;

/**
 * Whether a person may have an interview, and for how long (build.md section 9). The host binds
 * its own: credits, a monthly allowance, a plan. Until it does, the engine's binding refuses
 * everyone, so an install that forgets cannot run up a bill.
 *
 * The engine asks for each interview when the person sends the intake form, before any AI call is
 * made, and again when they press Start, straight before `reserve()`. It also asks when the
 * session page is opened, to show a refusal before the microphone is asked for.
 */
interface SessionGate
{
    /**
     * May this person have an interview of this kind, and for how long? This only answers: it
     * must not take anything from the person, because the engine asks more than once and the
     * person may never start.
     */
    public function allow(InterviewUser $user, string $scenario, int $requestedMinutes): GateResult;

    /**
     * A session is about to start: hold whatever it costs. Called once for each session, after
     * its row is written and before the voice provider is asked for anything.
     *
     * Every session reserved here later fires exactly one of SessionCompleted or SessionAbandoned,
     * which is where the host settles or gives back what it held. To refuse at this point (the
     * person's last credit went a moment ago), throw SessionRefused with a reason to show them.
     * Anything thrown here stops the start, and the session is abandoned with the reason `refused`.
     */
    public function reserve(InterviewUser $user, Session $session, GateResult $grant): void;
}
