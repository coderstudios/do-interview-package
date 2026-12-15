<?php

namespace CoderStudios\DoInterview\Documents\Readers;

use CoderStudios\DoInterview\Contracts\DocumentReader;
use CoderStudios\DoInterview\Documents\DocumentRefused;
use CoderStudios\DoInterview\Documents\Refusal;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Throwable;

/**
 * Reads the text of a PDF with the `smalot/pdfparser` library, which a host installs if it wants
 * PDF upload (it is not one of this package's own requirements).
 *
 * The library is written in PHP, so the worst a crafted PDF can do is waste time and memory, and
 * the process this runs in has a limit on both. It has needed fixes for exactly that, which is
 * why this package's composer.json refuses versions before 2.15.
 */
final class PdfParserReader implements DocumentReader
{
    /** The most one compressed stream inside the PDF may unpack to. */
    private const MAX_STREAM_BYTES = 32 * 1024 * 1024;

    /** How deep the lists and dictionaries inside one object may nest. A real CV is nowhere near. */
    private const MAX_NESTING = 500;

    public static function available(): bool
    {
        return class_exists(Parser::class) && class_exists(Config::class);
    }

    public function text(string $path, int $maxPages, int $maxCharacters): string
    {
        $config = new Config;
        $config->setRetainImageContent(false);
        $config->setDecodeMemoryLimit(self::MAX_STREAM_BYTES);
        $config->setMaxNestingDepth(self::MAX_NESTING);

        try {
            $pages = (new Parser([], $config))->parseFile($path)->getPages();
        } catch (Throwable $e) {
            // The library's own words for a PDF locked with a password. Its message is not kept.
            throw new DocumentRefused(str_starts_with($e->getMessage(), 'Secured pdf') ? Refusal::Locked : Refusal::Unreadable);
        }

        if (count($pages) > $maxPages) {
            throw new DocumentRefused(Refusal::TooManyPages);
        }

        // Bytes, not characters: a character is at most four bytes, so this is never too strict.
        $most = $maxCharacters * 4 + 1024;
        $text = '';

        foreach ($pages as $page) {
            try {
                $text .= trim($page->getText())."\n\n";
            } catch (Throwable) {
                throw new DocumentRefused(Refusal::Unreadable);
            }
            if (strlen($text) > $most) {
                throw new DocumentRefused(Refusal::TooLong);
            }
        }

        return $text;
    }
}
