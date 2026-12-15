<?php

namespace CoderStudios\DoInterview\Events;

use CoderStudios\DoInterview\Models\Session;
use Illuminate\Queue\SerializesModels;

/**
 * The feedback on a session is written and its page shows it.
 */
final class DebriefReady
{
    use SerializesModels;

    public function __construct(public Session $session) {}
}
