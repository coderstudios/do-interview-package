<?php

namespace CoderStudios\DoInterview\Tests\Fixtures;

use CoderStudios\DoInterview\Contracts\DocumentReader;

/**
 * A reader whose library is not installed, as the PDF reader is until a host adds the library.
 */
final class MissingReader implements DocumentReader
{
    public static function available(): bool
    {
        return false;
    }

    public function text(string $path, int $maxPages, int $maxCharacters): string
    {
        return 'This reader should never have been run.';
    }
}
