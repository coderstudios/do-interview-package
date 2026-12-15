<?php

namespace CoderStudios\DoInterview\Documents;

use CoderStudios\DoInterview\Contracts\DocumentReader;
use Composer\Autoload\ClassLoader;
use ReflectionClass;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Runs a reader on an uploaded file in a PHP process of its own.
 *
 * The file comes from a stranger, and a library that reads PDFs can be made to loop for ever or to
 * run out of memory by a crafted one. PHP cannot catch running out of memory, so inside the web
 * request that would be an error page and a tied-up worker. Here it costs one short-lived process:
 * it has a time limit and a memory limit, it is given none of the application's environment (so no
 * keys), and whatever goes wrong in it comes back as "unreadable".
 */
final class ReaderProcess
{
    /** Environment values the PHP binary itself may need. Everything else is withheld. */
    private const KEPT_ENVIRONMENT = ['PATH', 'SYSTEMROOT', 'SYSTEMDRIVE', 'WINDIR', 'TEMP', 'TMP', 'TMPDIR', 'LD_LIBRARY_PATH', 'PHPRC', 'PHP_INI_SCAN_DIR'];

    public function __construct(
        private readonly ?string $php = null,
        private readonly float $seconds = 15.0,
        private readonly string $memory = '256M',
    ) {}

    /** Whether a process can be started here at all. Some shared hosting switches that off. */
    public function usable(): bool
    {
        return function_exists('proc_open') && $this->binary() !== null && self::autoloader() !== null;
    }

    /**
     * @param  class-string<DocumentReader>  $reader
     *
     * @throws DocumentRefused
     */
    public function read(string $reader, string $path, int $maxPages, int $maxCharacters): string
    {
        $php = $this->binary();
        $autoloader = self::autoloader();
        if ($php === null || $autoloader === null) {
            throw new DocumentRefused(Refusal::Unreadable);
        }

        $process = new Process([
            $php,
            '-d', 'memory_limit='.$this->memory,
            // Nothing a library says about the file goes to a screen or into a log.
            '-d', 'display_errors=0',
            '-d', 'log_errors=0',
            '-d', 'allow_url_fopen=0',
            dirname(__DIR__, 2).'/bin/read-document.php',
            $autoloader, $reader, $path, (string) $maxPages, (string) $maxCharacters,
        ], sys_get_temp_dir(), self::environment(), null, max(1.0, $this->seconds));

        // The answer is the text within its limit, as JSON. Anything much bigger is not an answer.
        $most = $maxCharacters * 8 + 65536;
        $size = 0;

        try {
            $process->run(function (string $type, string $output) use ($process, &$size, $most): void {
                $size += strlen($output);
                if ($size > $most) {
                    $process->stop(0);
                }
            });
        } catch (Throwable) {
            // Out of time, most often. The process has been stopped.
            throw new DocumentRefused(Refusal::Unreadable);
        }

        if ($size > $most || $process->getExitCode() !== 0) {
            throw new DocumentRefused(Refusal::Unreadable);
        }

        $answer = json_decode($process->getOutput(), true);
        if (! is_array($answer)) {
            throw new DocumentRefused(Refusal::Unreadable);
        }
        if (is_string($answer['text'] ?? null)) {
            return $answer['text'];
        }

        $why = $answer['refused'] ?? null;

        throw new DocumentRefused((is_string($why) ? Refusal::tryFrom($why) : null) ?? Refusal::Unreadable);
    }

    /** The command-line PHP. Under PHP-FPM the running binary is not it, so it is looked for. */
    private function binary(): ?string
    {
        if ($this->php !== null && $this->php !== '') {
            return $this->php;
        }

        $found = (new PhpExecutableFinder)->find(false);

        return $found === false || $found === '' ? null : $found;
    }

    /** Composer's autoloader for this installation, which sits beside the class that does the loading. */
    private static function autoloader(): ?string
    {
        $loader = (new ReflectionClass(ClassLoader::class))->getFileName();
        $path = $loader === false ? null : dirname($loader, 2).'/autoload.php';

        return $path !== null && is_file($path) ? $path : null;
    }

    /**
     * Every environment value the application has is set to false, which tells the process
     * component not to pass it on. A Laravel app's keys are in its environment.
     *
     * @return array<string, string|false>
     */
    private static function environment(): array
    {
        $environment = [];
        foreach (array_keys(getenv() + $_ENV + $_SERVER) as $name) {
            if (is_string($name) && ! in_array(strtoupper($name), self::KEPT_ENVIRONMENT, true)) {
                $environment[$name] = false;
            }
        }

        return $environment;
    }
}
