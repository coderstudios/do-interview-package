<?php

namespace CoderStudios\DoInterview\Voice;

use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Models\TranscriptTurn;

final readonly class Transcript
{
    /**
     * @param  list<array{speaker: 'user'|'interviewer', text: string, start_ms: int|null, end_ms: int|null}>  $turns
     */
    public function __construct(
        public array $turns,
    ) {}

    /**
     * The transcript the page posted for a session, in the order it was spoken.
     */
    public static function forSession(Session $session): self
    {
        return new self(array_values($session->turns()->get()->map(fn (TranscriptTurn $turn) => [
            'speaker' => $turn->speaker,
            'text' => $turn->text,
            'start_ms' => $turn->start_ms,
            'end_ms' => $turn->end_ms,
        ])->all()));
    }

    public function isEmpty(): bool
    {
        return $this->turns === [];
    }
}
