<?php

/*
| Reads the text out of one uploaded file and prints it as JSON. The engine starts this as a
| separate PHP process (see ReaderProcess) so that a file from a stranger is never read inside
| the web request. It is given the path of Composer's autoloader, the reader's class, the file,
| and the two limits. It loads no framework and no config, and it is not for running by hand.
*/

use CoderStudios\DoInterview\Documents\ReaderRun;

if (PHP_SAPI !== 'cli' || ! isset($argv) || count($argv) !== 6 || ! is_file($argv[1])) {
    exit(2);
}

require $argv[1];

exit(ReaderRun::main(array_slice($argv, 2)));
