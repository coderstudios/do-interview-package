<?php

namespace CoderStudios\DoInterview\Support;

/**
 * Tidies text a person typed or pasted before it is stored.
 */
final class Text
{
    /**
     * Line endings become "\n", control characters other than new lines and tabs are removed
     * (a paste from a PDF or a word processor often carries some), and the ends are trimmed.
     */
    public static function clean(string $text): string
    {
        // Text that is not valid UTF-8 would make the pattern below fail, so mend it first.
        $text = mb_scrub($text, 'UTF-8');
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return trim((string) preg_replace('/[^\P{Cc}\n\t]/u', '', $text));
    }

    /**
     * The same, on one line: every run of white space becomes a single space. With a limit, the
     * text is cut to that many characters.
     */
    public static function oneLine(string $text, ?int $limit = null): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', self::clean($text)));

        return $limit === null ? $text : trim(mb_substr($text, 0, max(0, $limit)));
    }
}
