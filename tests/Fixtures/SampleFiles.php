<?php

namespace CoderStudios\DoInterview\Tests\Fixtures;

use RuntimeException;
use ZipArchive;

/**
 * Makes small Word and PDF files for the tests, so no real person's CV sits in the repository.
 * Each file is written to a folder of its own under the system's temporary folder; `clear()`
 * removes them all.
 */
final class SampleFiles
{
    private const WORD = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /** @var list<string> */
    private static array $made = [];

    /**
     * A Word file with one paragraph per line given.
     *
     * @param  list<string>  $paragraphs
     * @param  int|null  $pages  The page count the file claims, if any.
     */
    public static function docx(array $paragraphs, ?int $pages = null, string $namespace = self::WORD): string
    {
        $body = '';
        foreach ($paragraphs as $paragraph) {
            $body .= '<w:p><w:r><w:t xml:space="preserve">'.htmlspecialchars($paragraph, ENT_XML1).'</w:t></w:r></w:p>';
        }

        return self::docxOf('<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="'.$namespace.'"><w:body>'.$body.'</w:body></w:document>', $pages);
    }

    /** A Word file whose main part is exactly the XML given. */
    public static function docxOf(string $documentXml, ?int $pages = null): string
    {
        $files = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>',
            'word/document.xml' => $documentXml,
        ];
        if ($pages !== null) {
            $files['docProps/app.xml'] = '<?xml version="1.0" encoding="UTF-8"?><Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Application>Test</Application><Pages>'.$pages.'</Pages></Properties>';
        }

        return self::zip($files, 'cv.docx');
    }

    /**
     * A zip with the files given.
     *
     * @param  array<string, string>  $files  Name inside the zip => content.
     */
    public static function zip(array $files, string $name = 'files.zip'): string
    {
        $path = self::place($name);
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not make the sample zip.');
        }
        foreach ($files as $inside => $content) {
            $zip->addFromString($inside, $content);
        }
        $zip->close();

        return $path;
    }

    /**
     * A PDF with one page per entry. Each entry's lines are drawn one under another; an empty
     * entry is a page with nothing drawn on it, as a scan with no text layer has.
     *
     * @param  list<string>  $pages
     */
    public static function pdf(array $pages, bool $locked = false): string
    {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
        ];
        $kids = [];

        foreach (array_values($pages) as $index => $text) {
            $page = 4 + $index * 2;
            $kids[] = $page.' 0 R';

            $stream = '';
            if ($text !== '') {
                $stream = "BT\n/F1 12 Tf\n72 760 Td\n";
                foreach (explode("\n", $text) as $line) {
                    $stream .= '('.addcslashes($line, '\\()').") Tj\n0 -16 Td\n";
                }
                $stream .= 'ET';
            }

            $objects[$page] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents '.($page + 1).' 0 R >>';
            $objects[$page + 1] = '<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream";
        }

        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';

        $encrypt = '';
        if ($locked) {
            $id = count($objects) + 1;
            $objects[$id] = '<< /Filter /Standard /V 1 /R 2 /O <'.str_repeat('ab', 32).'> /U <'.str_repeat('cd', 32).'> /P -44 >>';
            $encrypt = ' /Encrypt '.$id.' 0 R /ID [<'.str_repeat('01', 16).'> <'.str_repeat('01', 16).'>]';
        }

        ksort($objects);
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id." 0 obj\n".$body."\nendobj\n";
        }

        $start = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        $pdf .= 'trailer << /Size '.(count($objects) + 1).' /Root 1 0 R'.$encrypt." >>\nstartxref\n".$start."\n%%EOF\n";

        return self::raw($pdf, 'cv.pdf');
    }

    /** A file with exactly these bytes. */
    public static function raw(string $bytes, string $name = 'file.bin'): string
    {
        $path = self::place($name);
        file_put_contents($path, $bytes);

        return $path;
    }

    /** Remove every file made so far. */
    public static function clear(): void
    {
        foreach (self::$made as $path) {
            if (is_file($path)) {
                unlink($path);
            }
            if (is_dir(dirname($path))) {
                rmdir(dirname($path));
            }
        }
        self::$made = [];
    }

    private static function place(string $name): string
    {
        $folder = sys_get_temp_dir().'/do-interview-samples-'.bin2hex(random_bytes(8));
        mkdir($folder, 0700);

        return self::$made[] = $folder.'/'.$name;
    }
}
