<?php

namespace CoderStudios\DoInterview\Tests\Fixtures;

use CoderStudios\DoInterview\Contracts\DocumentReader;
use RuntimeException;

/**
 * A reader that goes wrong in the way the file tells it to, for the tests of the separate reading
 * process. The file's first line, after the mark that makes it look like a PDF, names the fault.
 */
final class MisbehavingReader implements DocumentReader
{
    public const SECRET = 'DO_INTERVIEW_TEST_SECRET';

    public static function available(): bool
    {
        return true;
    }

    public function text(string $path, int $maxPages, int $maxCharacters): string
    {
        $fault = trim((string) strstr((string) file_get_contents($path), "\n"));

        switch ($fault) {
            case 'hang':
                // Longer than any test's time limit.
                sleep(60);

                return 'Never reached.';
            case 'eat-memory':
                $hoard = [];
                while (true) {
                    $hoard[] = str_repeat('x', 1024 * 1024);
                }
                // no break
            case 'throw':
                throw new RuntimeException('The private words from the file: canal project.');
            case 'chatter':
                echo 'A library printed this, and it is not part of the answer.';
                trigger_error('A warning that quotes the file: canal project.', E_USER_WARNING);

                return 'The words that were read, twenty letters and more.';
            case 'flood':
                return str_repeat('Far more text than was asked for. ', 200000);
            case 'environment':
                return 'The reader saw: ['.getenv(self::SECRET).'] ['.($_ENV[self::SECRET] ?? '').'] ['.($_SERVER[self::SECRET] ?? '').'] and that is all of it.';
            case 'die':
                exit(1);
            default:
                return 'Nothing went wrong with this one, twenty letters and more.';
        }
    }
}
