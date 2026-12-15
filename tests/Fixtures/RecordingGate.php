<?php

namespace CoderStudios\DoInterview\Tests\Fixtures;

use Closure;
use CoderStudios\DoInterview\Contracts\InterviewUser;
use CoderStudios\DoInterview\Contracts\SessionGate;
use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Sessions\GateResult;

/**
 * A host's gate, for tests: it answers what the test told it to, and remembers what it was asked.
 */
final class RecordingGate implements SessionGate
{
    /** @var list<array{user: InterviewUser, scenario: string, minutes: int}> */
    public array $asked = [];

    /** @var list<array{user: InterviewUser, session: Session, grant: GateResult, open: bool, at_provider: bool}> */
    public array $reserved = [];

    public GateResult $answer;

    /** Run inside reserve(), after it is recorded. A test throws from here to refuse. */
    public ?Closure $onReserve = null;

    public function __construct()
    {
        $this->answer = GateResult::allow(360);
    }

    public function allow(InterviewUser $user, string $scenario, int $requestedMinutes): GateResult
    {
        $this->asked[] = ['user' => $user, 'scenario' => $scenario, 'minutes' => $requestedMinutes];

        return $this->answer;
    }

    public function reserve(InterviewUser $user, Session $session, GateResult $grant): void
    {
        $this->reserved[] = [
            'user' => $user,
            'session' => $session,
            'grant' => $grant,
            // How the row stood at the moment of the call.
            'open' => $session->isOpen(),
            'at_provider' => $session->provider_session_id !== null,
        ];

        if ($this->onReserve !== null) {
            ($this->onReserve)($session);
        }
    }
}
