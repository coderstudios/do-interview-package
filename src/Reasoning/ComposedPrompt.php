<?php

namespace CoderStudios\DoInterview\Reasoning;

/**
 * A StructuredPrompt made ready to send: the instructions, and the message that carries the material.
 */
final readonly class ComposedPrompt
{
    public function __construct(
        public string $instructions,
        public string $message,
    ) {}
}
