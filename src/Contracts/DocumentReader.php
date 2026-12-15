<?php

namespace CoderStudios\DoInterview\Contracts;

use CoderStudios\DoInterview\Documents\DocumentRefused;

/**
 * Reads the text out of one kind of file a person uploaded, such as a PDF.
 *
 * The file comes from a stranger. A reader is never run inside the web request: the engine starts
 * a separate PHP process for it with a time limit and a memory limit (see ReaderProcess), so a
 * file that makes a reader hang or run out of memory costs that process and nothing else. Because
 * of that a reader is made with no arguments and outside Laravel: it has no container, no config
 * and no facades. It reads the file and returns text, and that is all it does.
 */
interface DocumentReader
{
    /** Whether this reader can work here: the library or the PHP extensions it needs are installed. */
    public static function available(): bool;

    /**
     * The file's text. Stop and refuse with `TooManyPages` or `TooLong` as soon as a limit is
     * passed, without reading the rest.
     *
     * @param  string  $path  Where the uploaded file is. Read it; never move, copy or keep it.
     * @param  int  $maxPages  The most pages a file may have.
     * @param  int  $maxCharacters  The most characters of text that will be accepted.
     *
     * @throws DocumentRefused
     */
    public function text(string $path, int $maxPages, int $maxCharacters): string;
}
