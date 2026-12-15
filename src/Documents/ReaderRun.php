<?php

namespace CoderStudios\DoInterview\Documents;

use CoderStudios\DoInterview\Contracts\DocumentReader;
use Throwable;

/**
 * What the separate reading process does (see bin/read-document.php): run one reader on one
 * file and print the answer as one line of JSON, either the text or the reason it was refused.
 */
final class ReaderRun
{
    /**
     * @param  array<int, string>  $arguments  The reader's class, the file, the most pages and the most characters.
     */
    public static function main(array $arguments): int
    {
        [$class, $path, $maxPages, $maxCharacters] = $arguments + ['', '', '0', '0'];

        if (! is_subclass_of($class, DocumentReader::class) || ! is_file($path)) {
            return 2;
        }

        // Whatever a library prints is thrown away. Only the answer below leaves this process.
        ob_start();

        try {
            $answer = ['text' => (new $class)->text($path, (int) $maxPages, (int) $maxCharacters)];
        } catch (DocumentRefused $refused) {
            $answer = ['refused' => $refused->why->value];
        } catch (Throwable) {
            $answer = ['refused' => Refusal::Unreadable->value];
        }

        ob_end_clean();

        $json = json_encode($answer, JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return 3;
        }

        fwrite(STDOUT, $json);

        return 0;
    }
}
