<?php

namespace CoderStudios\DoInterview\Documents;

use RuntimeException;

/**
 * An uploaded file could not be used. It carries the reason and nothing from the file: not its
 * name, not its text and not a library's own error message, which can quote the file.
 */
final class DocumentRefused extends RuntimeException
{
    public function __construct(public readonly Refusal $why)
    {
        parent::__construct('The uploaded file was not used: '.$why->value.'.');
    }
}
