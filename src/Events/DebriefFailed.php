<?php

namespace CoderStudios\DoInterview\Events;

use CoderStudios\DoInterview\Debriefs\DebriefStatus;
use CoderStudios\DoInterview\Models\Session;
use Illuminate\Queue\SerializesModels;

/**
 * No feedback will be written for a session that completed. Either the writing failed for good
 * (every attempt is spent, or the model declined), or the person said too little to judge.
 * Those are different things to a host that gives a credit back, so check `tooShort()`.
 */
final class DebriefFailed
{
    use SerializesModels;

    public function __construct(
        public Session $session,
        /** `failed` or `too_short`. */
        public DebriefStatus $status,
        /** A short code for why it failed, such as `refused` or `gave_up`. Never any content. */
        public ?string $detail,
    ) {}

    public function tooShort(): bool
    {
        return $this->status === DebriefStatus::TooShort;
    }
}
