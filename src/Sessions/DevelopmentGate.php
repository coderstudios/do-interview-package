<?php

namespace CoderStudios\DoInterview\Sessions;

use CoderStudios\DoInterview\Contracts\InterviewUser;
use CoderStudios\DoInterview\Contracts\SessionGate;
use CoderStudios\DoInterview\Models\Session;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Log;

/**
 * A gate for a developer's own machine and for tests: anyone may have an interview, for the
 * minutes asked for, and nothing is held. It counts nothing, so it is no limit on spending, and it
 * refuses everyone in production for that reason.
 */
final class DevelopmentGate implements SessionGate
{
    public function __construct(private readonly Application $app) {}

    public function allow(InterviewUser $user, string $scenario, int $requestedMinutes): GateResult
    {
        if ($this->app->environment('production')) {
            Log::warning('do-interview.gate.development_in_production', ['hint' => 'DevelopmentGate refuses every interview in production. Bind a gate of your own.']);

            return GateResult::deny(DenyAllGate::REASON);
        }

        return GateResult::allow(max(1, $requestedMinutes) * 60);
    }

    public function reserve(InterviewUser $user, Session $session, GateResult $grant): void
    {
        if ($this->app->environment('production')) {
            throw new SessionRefused(DenyAllGate::REASON);
        }
    }
}
