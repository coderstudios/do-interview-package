<?php

namespace CoderStudios\DoInterview\Sessions;

use CoderStudios\DoInterview\Contracts\InterviewUser;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The person a gate is asked about. A host whose user model implements InterviewUser gets that
 * model itself. Any other signed-in user is wrapped in this, which knows the id and nothing else;
 * the host's own model is in `$user`.
 */
final readonly class GateUser implements InterviewUser
{
    private function __construct(public Authenticatable $user) {}

    /**
     * Null for a guest: a gate is only ever asked about somebody.
     */
    public static function from(mixed $user): ?InterviewUser
    {
        if (SessionOwner::userIdOf($user) === null) {
            return null;
        }

        return match (true) {
            $user instanceof InterviewUser => $user,
            $user instanceof Authenticatable => new self($user),
            default => null,
        };
    }

    public function interviewUserId(): string
    {
        return (string) $this->user->getAuthIdentifier();
    }

    public function interviewDisplayName(): string
    {
        return '';
    }

    public function isAdult(): ?bool
    {
        return null;
    }
}
