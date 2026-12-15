<?php

namespace CoderStudios\DoInterview\Tests\Fixtures;

use CoderStudios\DoInterview\Contracts\InterviewUser;
use Illuminate\Foundation\Auth\User;

/** A host's user model that implements the engine's contract. */
final class HostUser extends User implements InterviewUser
{
    public function interviewUserId(): string
    {
        return 'host-'.$this->getAuthIdentifier();
    }

    public function interviewDisplayName(): string
    {
        return 'Sam';
    }

    public function isAdult(): ?bool
    {
        return null;
    }
}
