<?php

namespace CoderStudios\DoInterview\Documents;

use CoderStudios\DoInterview\Contracts\DocumentReader;
use CoderStudios\DoInterview\Support\Text;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;

/**
 * Turns an uploaded CV into text. Only the text is kept: the file is read where PHP put it, is
 * never moved or stored, and is gone when the request ends.
 *
 * Upload is off unless the host switches it on, and each kind of file is offered only where its
 * reader can work (see config `do-interview.intake.upload`).
 */
final class DocumentText
{
    /** Fewer letters than this and the file is taken to have no text in it: a scan, most often. */
    private const FEWEST_LETTERS = 20;

    public function __construct(private readonly ReaderProcess $process) {}

    /**
     * What the form offers, or null when there is no upload here.
     *
     * @return array{kinds: string, accept: string, max_bytes: int, max_megabytes: string, max_pages: int}|null
     */
    public function offer(): ?array
    {
        $kinds = $this->kinds();
        if ($kinds === []) {
            return null;
        }

        $bytes = $this->maxBytes();

        return [
            'kinds' => implode(' or ', array_map(fn (DocumentKind $kind) => $kind->label(), $kinds)),
            'accept' => implode(',', array_map(fn (DocumentKind $kind) => $kind->ending(), $kinds)),
            'max_bytes' => $bytes,
            'max_megabytes' => rtrim(rtrim(number_format($bytes / 1048576, 1), '0'), '.'),
            'max_pages' => $this->maxPages(),
        ];
    }

    /**
     * The kinds of file that can be read here.
     *
     * @return list<DocumentKind>
     */
    public function kinds(): array
    {
        if (! (bool) config('do-interview.intake.upload.enabled', false) || ! $this->process->usable()) {
            return [];
        }

        return array_values(array_filter(DocumentKind::cases(), fn (DocumentKind $kind) => $this->reader($kind) !== null));
    }

    /**
     * The text of the file sent with the form, or null if none was sent.
     *
     * @param  mixed  $file  What the request holds under the file's name.
     *
     * @throws DocumentRefused
     */
    public function fromUpload(mixed $file, int $maxCharacters): ?string
    {
        if ($file === null) {
            return null;
        }
        if (! $file instanceof UploadedFile) {
            throw new DocumentRefused(Refusal::NotUploaded);
        }
        if (! $file->isValid()) {
            throw new DocumentRefused(in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? Refusal::TooBig : Refusal::NotUploaded);
        }
        if ($file->getSize() > $this->maxBytes()) {
            throw new DocumentRefused(Refusal::TooBig);
        }

        $path = $file->getRealPath();
        if ($path === false) {
            throw new DocumentRefused(Refusal::NotUploaded);
        }

        return $this->read($path, $maxCharacters);
    }

    /**
     * The text of the file at a path.
     *
     * @throws DocumentRefused
     */
    public function read(string $path, int $maxCharacters): string
    {
        $firstBytes = (string) @file_get_contents($path, false, null, 0, 1024);
        $kind = DocumentKind::of($firstBytes);
        $reader = $kind === null ? null : $this->reader($kind);

        if ($kind === null || $reader === null || ! in_array($kind, $this->kinds(), true)) {
            throw new DocumentRefused(DocumentKind::isOldOffice($firstBytes) ? Refusal::OldWord : Refusal::Unsupported);
        }

        try {
            $text = $this->process->read($reader, $path, $this->maxPages(), $maxCharacters);
        } catch (DocumentRefused $refused) {
            // The kind and the reason, and nothing from the file: not its name and not its text.
            Log::info('do-interview.document.refused', ['kind' => $kind->value, 'why' => $refused->why->value]);

            throw $refused;
        }

        $text = self::tidy($text);

        if (preg_match_all('/\p{L}/u', $text) < self::FEWEST_LETTERS) {
            throw new DocumentRefused(Refusal::NoText);
        }
        if (mb_strlen($text) > $maxCharacters) {
            throw new DocumentRefused(Refusal::TooLong);
        }

        return $text;
    }

    /** What the person is told when their file is not used. Every answer says what to do instead. */
    public function explain(Refusal $why, int $maxCharacters): string
    {
        $offer = $this->offer();
        $kinds = $offer['kinds'] ?? 'PDF or Word (.docx)';
        $paste = 'Paste your CV into the box instead.';

        return match ($why) {
            Refusal::NotUploaded => 'That file did not arrive. Try again, or paste your CV into the box instead.',
            Refusal::TooBig => 'That file is too big. The limit is '.($offer['max_megabytes'] ?? '2').' MB. '.$paste,
            Refusal::Unsupported => 'We can only read '.$kinds.' files. '.$paste,
            Refusal::OldWord => 'That looks like an older Word file (.doc), or one locked with a password. Save it as '.$kinds.' without a password, or paste your CV into the box instead.',
            Refusal::Locked => 'That file is locked with a password, so we cannot read it. '.$paste,
            Refusal::TooManyPages => 'That file has more than '.$this->maxPages().' pages. Upload a shorter one, or paste the parts that matter into the box instead.',
            Refusal::TooLong => 'That file has more text than we can take. The limit is '.number_format($maxCharacters).' characters. Paste the parts that matter into the box instead.',
            Refusal::NoText => 'We could not find any text in that file. It may be a scan or a photo. '.$paste,
            Refusal::Unreadable => 'We could not read that file. '.$paste,
        };
    }

    public function maxPages(): int
    {
        return max(1, (int) config('do-interview.intake.upload.max_pages', 10));
    }

    /** The limit on the file's size: the one in config, or PHP's own upload limit if that is lower. */
    public function maxBytes(): int
    {
        $bytes = max(1, (int) config('do-interview.intake.upload.max_kilobytes', 2048)) * 1024;
        $php = (int) UploadedFile::getMaxFilesize();

        return $php > 0 ? min($bytes, $php) : $bytes;
    }

    /**
     * The reader for a kind of file, if config names one and it can work here.
     *
     * @return class-string<DocumentReader>|null
     */
    private function reader(DocumentKind $kind): ?string
    {
        $class = config('do-interview.intake.upload.readers.'.$kind->value);

        return is_string($class) && is_subclass_of($class, DocumentReader::class) && $class::available() ? $class : null;
    }

    /**
     * Text out of a file has more gaps than typed text: spaces at line ends, and runs of empty
     * lines where a page or a table ended. Both are evened out, then it is cleaned like any text.
     */
    private static function tidy(string $text): string
    {
        $text = Text::clean($text);
        $text = (string) preg_replace('/[^\S\n]+\n/u', "\n", $text);

        return trim((string) preg_replace('/\n{3,}/', "\n\n", $text));
    }
}
