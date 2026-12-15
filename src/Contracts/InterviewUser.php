<?php

namespace CoderStudios\DoInterview\Contracts;

/**
 * Who the user is, as far as the engine needs to know (build.md section 9). A host's user model
 * may implement this. When it doesn't, the engine falls back to the model's auth identifier.
 */
interface InterviewUser
{
    /** A stable id for this person. It is stored on their sessions as a string. */
    public function interviewUserId(): string;

    public function interviewDisplayName(): string;

    /** Null when the host doesn't know. */
    public function isAdult(): ?bool;
}
