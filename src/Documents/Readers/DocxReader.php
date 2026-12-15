<?php

namespace CoderStudios\DoInterview\Documents\Readers;

use CoderStudios\DoInterview\Contracts\DocumentReader;
use CoderStudios\DoInterview\Documents\DocumentRefused;
use CoderStudios\DoInterview\Documents\Refusal;
use XMLReader;
use ZipArchive;

/**
 * Reads the text of a Word file (.docx) with PHP's own zip and XML extensions and no library.
 *
 * A .docx is a zip of XML files. Only the document's own text is read: its paragraphs, tables and
 * text boxes. Page headers and footers, footnotes, comments and text marked as deleted are left out.
 */
final class DocxReader implements DocumentReader
{
    /** The Word namespaces: the usual one, and the one a file saved as "Strict Open XML" uses. */
    private const WORD = [
        'http://schemas.openxmlformats.org/wordprocessingml/2006/main',
        'http://purl.oclc.org/ooxml/wordprocessingml/main',
    ];

    private const COMPATIBILITY = 'http://schemas.openxmlformats.org/markup-compatibility/2006';

    /**
     * The most a file inside the zip may unpack to. A small zip can unpack to something enormous,
     * so unpacking stops here whatever size the zip claims.
     */
    private const MAX_XML_BYTES = 20 * 1024 * 1024;

    public static function available(): bool
    {
        return extension_loaded('zip') && extension_loaded('xmlreader');
    }

    public function text(string $path, int $maxPages, int $maxCharacters): string
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new DocumentRefused(Refusal::Unreadable);
        }

        try {
            // A zip with no Word document in it: a spreadsheet, say, or just a zip.
            if ($zip->locateName('word/document.xml') === false) {
                throw new DocumentRefused(Refusal::Unsupported);
            }

            // Word and LibreOffice write the page count into the file. It is the file's own claim,
            // so it can only refuse a file; the limit on the text is what holds for certain.
            $pages = $this->pageCount($zip);
            if ($pages !== null && $pages > $maxPages) {
                throw new DocumentRefused(Refusal::TooManyPages);
            }

            $xml = $this->unpack($zip, 'word/document.xml', self::MAX_XML_BYTES);
        } finally {
            $zip->close();
        }

        if ($xml === null) {
            throw new DocumentRefused(Refusal::Unreadable);
        }

        return $this->paragraphs($xml, $maxCharacters);
    }

    private function paragraphs(string $xml, int $maxCharacters): string
    {
        $reader = $this->open($xml);
        // Bytes, not characters: a character is at most four bytes, so this is never too strict.
        $most = $maxCharacters * 4 + 1024;
        $text = '';
        $inText = false;
        $skipUntil = null;

        while ($reader->read()) {
            $type = $reader->nodeType;

            if ($type === XMLReader::DOC_TYPE) {
                throw new DocumentRefused(Refusal::Unreadable);
            }

            if ($skipUntil !== null) {
                if ($type === XMLReader::END_ELEMENT && $reader->depth === $skipUntil) {
                    $skipUntil = null;
                }

                continue;
            }

            if ($type === XMLReader::ELEMENT) {
                // A text box is stored twice, a new form and an old one for older programs. The
                // old one is skipped, or the text box's words would be read twice.
                if ($reader->namespaceURI === self::COMPATIBILITY && $reader->localName === 'Fallback') {
                    $skipUntil = $reader->isEmptyElement ? null : $reader->depth;

                    continue;
                }
                if (! in_array($reader->namespaceURI, self::WORD, true)) {
                    continue;
                }

                match ($reader->localName) {
                    // Only `t` holds words. Deleted text (`delText`) and field codes (`instrText`) are not read.
                    't' => $inText = ! $reader->isEmptyElement,
                    'tab' => $text .= "\t",
                    'br', 'cr' => $text .= "\n",
                    'p' => $text .= $reader->isEmptyElement ? "\n" : '',
                    default => null,
                };
            } elseif ($type === XMLReader::END_ELEMENT) {
                if (in_array($reader->namespaceURI, self::WORD, true)) {
                    if ($reader->localName === 't') {
                        $inText = false;
                    } elseif ($reader->localName === 'p') {
                        $text .= "\n";
                    }
                }
            } elseif ($inText && in_array($type, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::WHITESPACE, XMLReader::SIGNIFICANT_WHITESPACE], true)) {
                $text .= $reader->value;
            }

            if (strlen($text) > $most) {
                throw new DocumentRefused(Refusal::TooLong);
            }
        }

        // `read()` also stops at XML that is broken. Half a document is not offered as a whole one.
        if (libxml_get_last_error() !== false) {
            throw new DocumentRefused(Refusal::Unreadable);
        }

        return $text;
    }

    /** The page count the file states, if it states one. */
    private function pageCount(ZipArchive $zip): ?int
    {
        if ($zip->locateName('docProps/app.xml') === false) {
            return null;
        }
        $xml = $this->unpack($zip, 'docProps/app.xml', 1024 * 1024);
        if ($xml === null) {
            return null;
        }

        try {
            $reader = $this->open($xml);
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    return null;
                }
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'Pages') {
                    $pages = trim($reader->readString());

                    return ctype_digit($pages) && (int) $pages > 0 ? (int) $pages : null;
                }
            }
        } catch (DocumentRefused) {
            // The summary is unreadable. The document itself is read next and decides.
        }

        return null;
    }

    /**
     * XML from a stranger. No document type is accepted: a Word file has none, and a document type
     * is how an XML file names other files to pull in or text to repeat a million times. Nothing
     * is fetched over the network either.
     */
    private function open(string $xml): XMLReader
    {
        if ($xml === '' || stripos($xml, '<!DOCTYPE') !== false) {
            throw new DocumentRefused(Refusal::Unreadable);
        }

        libxml_use_internal_errors(true);
        libxml_clear_errors();

        $reader = new XMLReader;
        if ($reader->XML($xml, null, LIBXML_NONET) !== true) {
            throw new DocumentRefused(Refusal::Unreadable);
        }

        return $reader;
    }

    /** One file from the zip, or null if it cannot be read or is over the limit. */
    private function unpack(ZipArchive $zip, string $name, int $maxBytes): ?string
    {
        $stream = $zip->getStream($name);
        if ($stream === false) {
            return null;
        }

        try {
            $content = '';
            while (! feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    return null;
                }
                $content .= $chunk;
                if (strlen($content) > $maxBytes) {
                    return null;
                }
            }

            return $content;
        } finally {
            fclose($stream);
        }
    }
}
