<?php

namespace CoderStudios\DoInterview\Sessions;

use CoderStudios\DoInterview\Contracts\InterviewUser;
use CoderStudios\DoInterview\Contracts\SessionGate;
use CoderStudios\DoInterview\Models\Session;
use Illuminate\Support\Facades\Log;

/**
 * The gate an install has until its host binds one: nobody may have an interview. Every interview
 * costs money, so the engine does not guess who should get one.
 */
final class DenyAllGate implements SessionGate
{
    public const REASON = 'Interviews are not available here yet.';

    public function allow(InterviewUser $user, string $scenario, int $requestedMinutes): GateResult
    {
        // For whoever set the site up: the person is only told that interviews are not available.
        Log::warning('do-interview.gate.not_bound', ['hint' => 'No SessionGate is bound, so every interview is refused. Bind one in a service provider (see the README).']);

        return GateResult::deny(self::REASON);
    }

    public function reserve(InterviewUser $user, Session $session, GateResult $grant): void
    {
        throw new SessionRefused(self::REASON);
    }
}
