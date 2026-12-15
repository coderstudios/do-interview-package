<?php

namespace CoderStudios\DoInterview\Documents;

/**
 * The kinds of file a CV can be uploaded as.
 */
enum DocumentKind: string
{
    case Pdf = 'pdf';
    case Docx = 'docx';

    /** The mark an older Word file (.doc) starts with. So does a .docx locked with a password. */
    private const OLD_OFFICE = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

    /** How the kind is named to the person. */
    public function label(): string
    {
        return match ($this) {
            self::Pdf => 'PDF',
            self::Docx => 'Word (.docx)',
        };
    }

    /** The file ending the form's file box offers. */
    public function ending(): string
    {
        return '.'.$this->value;
    }

    /**
     * The kind of a file, told from its first bytes. The file's name and the type the browser
     * sent are never trusted: either can say anything.
     */
    public static function of(string $firstBytes): ?self
    {
        return match (true) {
            str_contains(substr($firstBytes, 0, 1024), '%PDF-') => self::Pdf,
            // A .docx is a zip. Whether this zip is a Word file is for the reader to find out.
            str_starts_with($firstBytes, "PK\x03\x04") => self::Docx,
            default => null,
        };
    }

    public static function isOldOffice(string $firstBytes): bool
    {
        return str_starts_with($firstBytes, self::OLD_OFFICE);
    }
}
