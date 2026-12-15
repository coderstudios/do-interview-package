<?php

namespace CoderStudios\DoInterview\Events;

use CoderStudios\DoInterview\Models\Session;
use Illuminate\Queue\SerializesModels;

/**
 * The voice provider has opened the session and its clock is running. Exactly one of
 * SessionCompleted or SessionAbandoned follows.
 */
final class SessionStarted
{
    use SerializesModels;

    public function __construct(public Session $session) {}
}
