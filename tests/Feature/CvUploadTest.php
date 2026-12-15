<?php

use CoderStudios\DoInterview\Contracts\SessionGate;
use CoderStudios\DoInterview\Documents\DocumentKind;
use CoderStudios\DoInterview\Documents\DocumentRefused;
use CoderStudios\DoInterview\Documents\DocumentText;
use CoderStudios\DoInterview\Documents\Readers\DocxReader;
use CoderStudios\DoInterview\Documents\Readers\PdfParserReader;
use CoderStudios\DoInterview\Documents\Refusal;
use CoderStudios\DoInterview\Models\Interview;
use CoderStudios\DoInterview\Tests\Fixtures\MisbehavingReader;
use CoderStudios\DoInterview\Tests\Fixtures\MissingReader;
use CoderStudios\DoInterview\Tests\Fixtures\RecordingGate;
use CoderStudios\DoInterview\Tests\Fixtures\SampleFiles;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

const UPLOAD_PASTE = 'Paste your CV into the box instead.';
const UPLOAD_WORD = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

function uploadUser(int $id = 42): User
{
    return (new User)->forceFill(['id' => $id]);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function uploadForm(array $overrides = []): array
{
    return $overrides + [
        'organisation' => 'Northfield Engineering',
        'role' => 'Engineering Technician apprenticeship',
        'advert' => 'Apprentice technician wanted.',
        'consent' => '1',
    ];
}

/** The file as a browser would send it. The name and the type are whatever the sender says. */
function uploadOf(string $path, string $name = 'cv.pdf', ?string $type = null, int $error = UPLOAD_ERR_OK): UploadedFile
{
    return new UploadedFile($path, $name, $type, $error, true);
}

function uploadRead(string $path, int $maxCharacters = 20000): string
{
    return app(DocumentText::class)->read($path, $maxCharacters);
}

/** Why a file was refused, or null if it was read. */
function uploadRefusal(string $path, int $maxCharacters = 20000): ?Refusal
{
    try {
        uploadRead($path, $maxCharacters);
    } catch (DocumentRefused $refused) {
        return $refused->why;
    }

    return null;
}

/** A file the misbehaving reader takes, which goes wrong in the way named. */
function uploadFaulty(string $fault): string
{
    config()->set('do-interview.intake.upload.readers.pdf', MisbehavingReader::class);

    return SampleFiles::raw("%PDF-1.4 not a real one\n".$fault);
}

/** A Word document's main part, around the body given. */
function uploadWordXml(string $body, string $before = ''): string
{
    return '<?xml version="1.0" encoding="UTF-8"?>'.$before.'<w:document xmlns:w="'.UPLOAD_WORD.'" xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" xmlns:v="urn:schemas-microsoft-com:vml"><w:body>'.$body.'</w:body></w:document>';
}

beforeEach(function () {
    $this->withoutMiddleware(ValidateCsrfToken::class);
    config()->set('do-interview.intake.upload.enabled', true);
});

afterEach(function () {
    SampleFiles::clear();
});

describe('reading a Word file', function () {
    it('reads the paragraphs in order', function () {
        expect(uploadRead(SampleFiles::docx(['Jo Bloggs', 'I once led a team of four on the canal project.', 'Café & bar work, 2019–2021'])))
            ->toBe("Jo Bloggs\nI once led a team of four on the canal project.\nCafé & bar work, 2019–2021");
    });

    it('reads tabs, line breaks, tables and text boxes, and leaves out deleted text and field codes', function () {
        $path = SampleFiles::docxOf(uploadWordXml(
            '<w:p><w:r><w:t>Jo Bloggs</w:t></w:r><w:r><w:tab/><w:t>Engineer</w:t></w:r></w:p>'
            .'<w:p><w:r><w:t>Line one</w:t><w:br/><w:t>Line two</w:t></w:r></w:p>'
            .'<w:p><w:del><w:r><w:delText>Sacked in 2019</w:delText></w:r></w:del><w:r><w:t xml:space="preserve">Left in 2019 </w:t></w:r></w:p>'
            .'<w:p><w:r><w:fldChar w:fldCharType="begin"/><w:instrText>HYPERLINK "http://example.test"</w:instrText><w:fldChar w:fldCharType="separate"/><w:t>my site</w:t></w:r></w:p>'
            .'<w:tbl><w:tr><w:tc><w:p><w:r><w:t>Skill</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>Welding</w:t></w:r></w:p></w:tc></w:tr></w:tbl>'
            // A text box is stored twice. Its words are wanted once.
            .'<w:p><w:r><mc:AlternateContent><mc:Choice Requires="wps"><w:drawing><w:txbxContent><w:p><w:r><w:t>In a text box</w:t></w:r></w:p></w:txbxContent></w:drawing></mc:Choice>'
            .'<mc:Fallback><w:pict><v:textbox><w:txbxContent><w:p><w:r><w:t>In a text box</w:t></w:r></w:p></w:txbxContent></v:textbox></w:pict></mc:Fallback></mc:AlternateContent></w:r></w:p>'
            .'<w:p/>'
            .'<w:p><w:r><w:t>Caf&#233; &amp; bar</w:t></w:r></w:p>'
        ));

        expect(uploadRead($path))
            ->toBe("Jo Bloggs\tEngineer\nLine one\nLine two\nLeft in 2019\nmy site\nSkill\nWelding\nIn a text box\n\nCafé & bar");
    });

    it('reads a file saved as Strict Open XML, which names its parts differently', function () {
        $path = SampleFiles::docx(['A strict file with more than twenty letters in it.'], null, 'http://purl.oclc.org/ooxml/wordprocessingml/main');

        expect(uploadRead($path))->toBe('A strict file with more than twenty letters in it.');
    });

    it('goes by the page count the file states, when it states one', function () {
        $words = ['A file with more than twenty letters in it.'];

        expect(uploadRefusal(SampleFiles::docx($words, 10)))->toBeNull()
            ->and(uploadRefusal(SampleFiles::docx($words, 11)))->toBe(Refusal::TooManyPages)
            ->and(uploadRefusal(SampleFiles::docx($words)))->toBeNull();
    });

    it('refuses a file with no words in it', function () {
        expect(uploadRefusal(SampleFiles::docx([])))->toBe(Refusal::NoText)
            ->and(uploadRefusal(SampleFiles::docx(['12 34', '— 56 —'])))->toBe(Refusal::NoText);
    });

    it('refuses a zip that is not a Word file', function () {
        expect(uploadRefusal(SampleFiles::zip(['xl/workbook.xml' => '<workbook/>'])))->toBe(Refusal::Unsupported);
    });

    it('refuses XML that is broken, without offering the half it could read', function () {
        $path = SampleFiles::docxOf(substr(uploadWordXml('<w:p><w:r><w:t>The first paragraph, of more than twenty letters.</w:t></w:r></w:p><w:p><w:r><w:t>Cut off'), 0, -30));

        expect(uploadRefusal($path))->toBe(Refusal::Unreadable);
    });

    it('refuses XML with a document type, which is how a file pulls in other files or repeats itself without end', function () {
        $path = SampleFiles::docxOf(uploadWordXml(
            '<w:p><w:r><w:t>&secret; and plenty more letters after it.</w:t></w:r></w:p>',
            '<!DOCTYPE w:document [<!ENTITY secret SYSTEM "file:///etc/passwd">]>',
        ));

        expect(uploadRefusal($path))->toBe(Refusal::Unreadable);
    });

    it('stops unpacking a small zip that holds an enormous file', function () {
        $path = SampleFiles::docxOf(uploadWordXml('<w:p><w:r><w:t>'.str_repeat(' ', 21 * 1024 * 1024).'</w:t></w:r></w:p>'));

        expect(filesize($path))->toBeLessThan(100 * 1024)
            ->and(uploadRefusal($path))->toBe(Refusal::Unreadable);
    });
});

describe('reading a PDF', function () {
    it('reads the pages in order', function () {
        expect(uploadRead(SampleFiles::pdf(["Jo Bloggs\nI once led a team of four.", 'Second page (with brackets) here.'])))
            ->toBe("Jo Bloggs\nI once led a team of four.\n\nSecond page (with brackets) here.");
    });

    it('refuses a file with more pages than the limit', function () {
        $page = 'A page with more than twenty letters on it.';

        expect(uploadRefusal(SampleFiles::pdf(array_fill(0, 10, $page))))->toBeNull()
            ->and(uploadRefusal(SampleFiles::pdf(array_fill(0, 11, $page))))->toBe(Refusal::TooManyPages);

        config()->set('do-interview.intake.upload.max_pages', 2);

        expect(uploadRefusal(SampleFiles::pdf(array_fill(0, 3, $page))))->toBe(Refusal::TooManyPages);
    });

    it('refuses a scan: pages with nothing on them that can be read as text', function () {
        expect(uploadRefusal(SampleFiles::pdf(['', ''])))->toBe(Refusal::NoText);
    });

    it('refuses a file locked with a password', function () {
        expect(uploadRefusal(SampleFiles::pdf(['Locked words, more than twenty letters of them.'], locked: true)))->toBe(Refusal::Locked);
    });

    it('refuses a damaged file', function () {
        expect(uploadRefusal(SampleFiles::raw("%PDF-1.4\n".random_bytes(600))))->toBe(Refusal::Unreadable);
    });

    it('is not offered, and reads nothing, until the host has installed the library', function () {
        config()->set('do-interview.intake.upload.readers.pdf', MissingReader::class);

        expect(app(DocumentText::class)->kinds())->toBe([DocumentKind::Docx])
            ->and(uploadRefusal(SampleFiles::pdf(['A page with more than twenty letters on it.'])))->toBe(Refusal::Unsupported);
    });
});

describe('reading any file', function () {
    it('tells the kind from the file\'s first bytes', function () {
        expect(DocumentKind::of("%PDF-1.7\n"))->toBe(DocumentKind::Pdf)
            ->and(DocumentKind::of("\xEF\xBB\xBF%PDF-1.4"))->toBe(DocumentKind::Pdf)
            ->and(DocumentKind::of("PK\x03\x04\x14\x00"))->toBe(DocumentKind::Docx)
            ->and(DocumentKind::of('Jo Bloggs, CV'))->toBeNull()
            ->and(DocumentKind::of(''))->toBeNull();
    });

    it('refuses what it cannot read, and knows an older Word file when it sees one', function () {
        expect(uploadRefusal(SampleFiles::raw('Jo Bloggs. A plain text file is pasted, not uploaded.')))->toBe(Refusal::Unsupported)
            ->and(uploadRefusal(SampleFiles::raw("\x89PNG\r\n\x1a\n".random_bytes(64))))->toBe(Refusal::Unsupported)
            ->and(uploadRefusal(SampleFiles::raw('')))->toBe(Refusal::Unsupported)
            ->and(uploadRefusal(SampleFiles::raw("\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".random_bytes(64))))->toBe(Refusal::OldWord);
    });

    it('refuses more text than the form takes, however much more', function () {
        // A little over: the reader returns it and it is measured afterwards.
        expect(uploadRefusal(SampleFiles::docx([str_repeat('word ', 12)]), 50))->toBe(Refusal::TooLong)
            // Far over: the reader stops part way.
            ->and(uploadRefusal(SampleFiles::docx(array_fill(0, 40, str_repeat('word ', 200))), 50))->toBe(Refusal::TooLong)
            ->and(uploadRefusal(SampleFiles::pdf(array_fill(0, 8, str_repeat('word ', 200))), 50))->toBe(Refusal::TooLong)
            ->and(uploadRead(SampleFiles::docx([str_repeat('word ', 10)]), 50))->toBe(trim(str_repeat('word ', 10)));
    });

    it('measures the limit in characters, not bytes', function () {
        expect(uploadRead(SampleFiles::docx([str_repeat('é', 50)]), 50))->toBe(str_repeat('é', 50));
    });

    it('evens out the gaps a file leaves in its text', function () {
        expect(uploadRead(SampleFiles::docx(['First line, with spaces after it.   ', '', '', '', 'Second line, after three empty ones.'])))
            ->toBe("First line, with spaces after it.\n\nSecond line, after three empty ones.");
    });

    it('has words for every refusal, and each says what to do instead', function (Refusal $why) {
        $message = app(DocumentText::class)->explain($why, 20000);

        expect(strtolower($message))->toContain('paste')->toEndWith('.')->not->toContain('_');
    })->with(Refusal::cases());

    it('names the limits in its words', function () {
        config()->set('do-interview.intake.upload.max_pages', 4);
        config()->set('do-interview.intake.upload.max_kilobytes', 512);
        $text = app(DocumentText::class);

        expect($text->explain(Refusal::TooManyPages, 20000))->toContain('more than 4 pages')
            ->and($text->explain(Refusal::TooBig, 20000))->toContain('The limit is 0.5 MB.')
            ->and($text->explain(Refusal::TooLong, 20000))->toContain('20,000 characters')
            ->and($text->explain(Refusal::Unsupported, 20000))->toContain('PDF or Word (.docx) files')
            ->and($text->explain(Refusal::NoText, 20000))->toBe('We could not find any text in that file. It may be a scan or a photo. '.UPLOAD_PASTE);
    });

    it('carries nothing from the file in its refusal', function () {
        $refused = new DocumentRefused(Refusal::NoText);

        expect($refused->getMessage())->toBe('The uploaded file was not used: no_text.');
    });
});

describe('the separate reading process', function () {
    it('stops a reader that hangs when its time is up', function () {
        config()->set('do-interview.intake.upload.seconds', 1);
        $path = uploadFaulty('hang');
        $began = microtime(true);

        expect(uploadRefusal($path))->toBe(Refusal::Unreadable)
            ->and(microtime(true) - $began)->toBeLessThan(10);
    });

    it('survives a reader that runs out of memory, which PHP cannot catch', function () {
        config()->set('do-interview.intake.upload.memory', '24M');

        expect(uploadRefusal(uploadFaulty('eat-memory')))->toBe(Refusal::Unreadable);
    });

    it('survives a reader that dies or throws, and keeps the reader\'s own words out of the log', function () {
        Log::spy();

        expect(uploadRefusal(uploadFaulty('throw')))->toBe(Refusal::Unreadable)
            ->and(uploadRefusal(uploadFaulty('die')))->toBe(Refusal::Unreadable);

        Log::shouldHaveReceived('info')->twice()->with('do-interview.document.refused', ['kind' => 'pdf', 'why' => 'unreadable']);
        foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'debug'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
    });

    it('throws away whatever a reader prints or warns about, and keeps only its answer', function () {
        expect(uploadRead(uploadFaulty('chatter')))->toBe('The words that were read, twenty letters and more.');
    });

    it('refuses an answer far bigger than was asked for', function () {
        expect(uploadRefusal(uploadFaulty('flood')))->toBe(Refusal::Unreadable);
    });

    it('gives the reader none of the application\'s environment, so no keys', function () {
        $name = MisbehavingReader::SECRET;
        putenv($name.'=sk-from-putenv');
        $_ENV[$name] = 'sk-from-env';
        $_SERVER[$name] = 'sk-from-server';

        try {
            expect(uploadRead(uploadFaulty('environment')))->toBe('The reader saw: [] [] [] and that is all of it.');
        } finally {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
    });

    it('runs a reader that behaves', function () {
        expect(uploadRead(uploadFaulty('nothing')))->toBe('Nothing went wrong with this one, twenty letters and more.');
    });

    it('refuses everything if the PHP it was told to use is not there', function () {
        config()->set('do-interview.intake.upload.php', '/nowhere/php');

        expect(uploadRefusal(SampleFiles::docx(['A file with more than twenty letters in it.'])))->toBe(Refusal::Unreadable);
    });
});

describe('the intake form', function () {
    it('offers the upload when the host has switched it on, and says the file is not kept', function () {
        $page = $this->actingAs(uploadUser())->get('/interviews/new')->assertOk()->getContent();

        expect($page)
            ->toContain('enctype="multipart/form-data"')
            ->toContain('<input type="file" id="cv_file" name="cv_file" accept=".pdf,.docx" data-max-bytes="'.app(DocumentText::class)->maxBytes().'"')
            ->toContain('A PDF or Word (.docx) file, up to')->toContain('and 10 pages')
            ->toContain('We read the text out of it and do not keep the file.')
            ->toContain('name="cv"')
            ->not->toContain('no file is uploaded');
    });

    it('offers only the kinds it can read', function () {
        config()->set('do-interview.intake.upload.readers.pdf', null);

        $page = $this->actingAs(uploadUser())->get('/interviews/new')->assertOk()->getContent();

        expect($page)->toContain('accept=".docx"')->toContain('A Word (.docx) file, up to');
    });

    it('offers no upload when no kind can be read, or when the host has left it off', function (Closure $arrange) {
        $arrange();

        $page = $this->actingAs(uploadUser())->get('/interviews/new')->assertOk()->getContent();

        expect($page)->not->toContain('type="file"')->not->toContain('multipart')->toContain('no file is uploaded');
    })->with([
        'no readers' => [fn () => config()->set('do-interview.intake.upload.readers', ['pdf' => MissingReader::class, 'docx' => null])],
        'a reader that is not one' => [fn () => config()->set('do-interview.intake.upload.readers', ['pdf' => stdClass::class])],
        'switched off' => [fn () => config()->set('do-interview.intake.upload.enabled', false)],
    ]);

    it('states the lower of its own size limit and PHP\'s', function () {
        config()->set('do-interview.intake.upload.max_kilobytes', 1);
        expect(app(DocumentText::class)->maxBytes())->toBe(1024);

        config()->set('do-interview.intake.upload.max_kilobytes', 10 * 1024 * 1024);
        expect(app(DocumentText::class)->maxBytes())->toBe((int) UploadedFile::getMaxFilesize());
    });
});

describe('sending a file with the form', function () {
    it('saves the text of a Word file as the CV, and keeps no file', function () {
        Storage::fake();
        $path = SampleFiles::docx(['Jo Bloggs', 'I once led a team of four on the canal project.']);

        $this->actingAs(uploadUser())->post('/interviews', uploadForm(['cv_file' => uploadOf($path, 'Jo Bloggs CV.docx')]))
            ->assertRedirect()->assertSessionHasNoErrors();

        expect(Interview::query()->sole()->cv)->toBe("Jo Bloggs\nI once led a team of four on the canal project.")
            ->and(Storage::allFiles())->toBe([])
            // Read where it was, and not moved.
            ->and(is_file($path))->toBeTrue();
    });

    it('saves the text of a PDF as the CV', function () {
        $path = SampleFiles::pdf(["Jo Bloggs\nI once led a team of four on the canal project."]);

        $this->actingAs(uploadUser())->post('/interviews', uploadForm(['cv_file' => uploadOf($path)]))
            ->assertRedirect()->assertSessionHasNoErrors();

        expect(Interview::query()->sole()->cv)->toBe("Jo Bloggs\nI once led a team of four on the canal project.");
    });

    it('goes by what the file is, not by its name or the type the browser gave', function () {
        $path = SampleFiles::pdf(['A PDF with more than twenty letters, sent under a false name.']);

        $this->actingAs(uploadUser())->post('/interviews', uploadForm(['cv_file' => uploadOf($path, 'holiday.jpg', 'image/jpeg')]))
            ->assertRedirect()->assertSessionHasNoErrors();

        expect(Interview::query()->sole()->cv)->toBe('A PDF with more than twenty letters, sent under a false name.');
    });

    it('uses the file in place of anything in the box', function () {
        $path = SampleFiles::docx(['The words in the file, of which there are more than twenty letters.']);

        $this->actingAs(uploadUser())->post('/interviews', uploadForm(['cv' => 'The words in the box.', 'cv_file' => uploadOf($path, 'cv.docx')]))
            ->assertRedirect()->assertSessionHasNoErrors();

        expect(Interview::query()->sole()->cv)->toBe('The words in the file, of which there are more than twenty letters.');
    });

    it('counts a file as the CV where the host says a CV is needed', function () {
        config()->set('do-interview.intake.required', ['advert', 'cv']);
        $path = SampleFiles::docx(['The words in the file, of which there are more than twenty letters.']);

        $this->actingAs(uploadUser())->post('/interviews', uploadForm())->assertSessionHasErrors(['cv' => 'Paste your CV.']);
        $this->post('/interviews', uploadForm(['cv_file' => uploadOf($path, 'cv.docx')]))->assertRedirect()->assertSessionHasNoErrors();

        expect(Interview::query()->count())->toBe(1);
    });

    it('still takes pasted text with no file', function () {
        $this->actingAs(uploadUser())->post('/interviews', uploadForm(['cv' => 'The words in the box.']))
            ->assertRedirect()->assertSessionHasNoErrors();

        expect(Interview::query()->sole()->cv)->toBe('The words in the box.');
    });

    it('gives a scan back with a plain "paste it instead", saves nothing and asks the gate nothing', function () {
        $gate = new RecordingGate;
        $this->app->instance(SessionGate::class, $gate);

        $this->actingAs(uploadUser())->from('/interviews/new')
            ->post('/interviews', uploadForm(['worries' => 'Talking about my weaknesses.', 'cv_file' => uploadOf(SampleFiles::pdf(['']))]))
            ->assertRedirect(route('do-interview.interviews.create'))
            ->assertSessionHasErrors(['cv_file' => 'We could not find any text in that file. It may be a scan or a photo. '.UPLOAD_PASTE])
            ->assertSessionHasInput('worries', 'Talking about my weaknesses.');

        expect(Interview::query()->count())->toBe(0)->and($gate->asked)->toBe([]);

        // The form shows the message beside the file box.
        expect($this->get('/interviews/new')->getContent())
            ->toContain('<p class="error">We could not find any text in that file. It may be a scan or a photo. '.UPLOAD_PASTE.'</p>');
    });

    it('gives every other kind of bad file back with its reason', function (Closure $file, string $message) {
        $this->actingAs(uploadUser())->post('/interviews', uploadForm(['cv_file' => $file()]))
            ->assertSessionHasErrors(['cv_file' => $message]);

        expect(Interview::query()->count())->toBe(0);
    })->with([
        'a photo' => [fn () => uploadOf(SampleFiles::raw("\x89PNG\r\n\x1a\n".random_bytes(64)), 'cv.pdf', 'application/pdf'), 'We can only read PDF or Word (.docx) files. '.UPLOAD_PASTE],
        'an older Word file' => [fn () => uploadOf(SampleFiles::raw("\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".random_bytes(64)), 'cv.doc'), 'That looks like an older Word file (.doc), or one locked with a password. Save it as PDF or Word (.docx) without a password, or paste your CV into the box instead.'],
        'a locked PDF' => [fn () => uploadOf(SampleFiles::pdf(['Locked words.'], locked: true)), 'That file is locked with a password, so we cannot read it. '.UPLOAD_PASTE],
        'a damaged PDF' => [fn () => uploadOf(SampleFiles::raw("%PDF-1.4\n".random_bytes(600))), 'We could not read that file. '.UPLOAD_PASTE],
        'too many pages' => [fn () => uploadOf(SampleFiles::pdf(array_fill(0, 11, 'A page.'))), 'That file has more than 10 pages. Upload a shorter one, or paste the parts that matter into the box instead.'],
        'an upload that did not finish' => [fn () => uploadOf(SampleFiles::raw('%PDF-1.4'), 'cv.pdf', null, UPLOAD_ERR_PARTIAL), 'That file did not arrive. Try again, or paste your CV into the box instead.'],
    ]);

    it('refuses a file over the size limit, whether PHP or the engine caught it', function () {
        config()->set('do-interview.intake.upload.max_kilobytes', 1);
        $message = 'That file is too big. The limit is 0 MB. '.UPLOAD_PASTE;
        $big = SampleFiles::docx(array_map(fn (int $n) => 'Paragraph '.$n.' '.bin2hex(random_bytes(60)), range(1, 40)));
        expect(filesize($big))->toBeGreaterThan(1024);

        $this->actingAs(uploadUser())->post('/interviews', uploadForm(['cv_file' => uploadOf($big, 'cv.docx')]))
            ->assertSessionHasErrors(['cv_file' => $message]);
        $this->post('/interviews', uploadForm(['cv_file' => uploadOf(SampleFiles::raw('%PDF-1.4'), 'cv.pdf', null, UPLOAD_ERR_INI_SIZE)]))
            ->assertSessionHasErrors(['cv_file' => $message]);

        expect(Interview::query()->count())->toBe(0);
    });

    it('refuses more than one file', function () {
        $files = [uploadOf(SampleFiles::pdf(['One page.'])), uploadOf(SampleFiles::pdf(['Another page.']))];

        $this->actingAs(uploadUser())->post('/interviews', uploadForm(['cv_file' => $files]))
            ->assertSessionHasErrors(['cv_file' => 'That file did not arrive. Try again, or paste your CV into the box instead.']);
    });

    it('puts the file\'s text in the box when something else on the form needs fixing', function () {
        $path = SampleFiles::docx(['The words in the file, of which there are more than twenty letters.']);

        $this->actingAs(uploadUser())->from('/interviews/new')
            ->post('/interviews', uploadForm(['role' => '', 'cv_file' => uploadOf($path, 'cv.docx')]))
            ->assertRedirect('/interviews/new')
            ->assertSessionHasErrors(['role'])
            ->assertSessionHasInput('cv', 'The words in the file, of which there are more than twenty letters.');

        expect($this->get('/interviews/new')->getContent())
            ->toContain('The words in the file, of which there are more than twenty letters.</textarea>');
    });

    it('never logs the file\'s text or its name', function () {
        Log::spy();
        $path = SampleFiles::docx(['Jo Bloggs', 'I once led a team of four on the canal project.']);

        $this->actingAs(uploadUser())->post('/interviews', uploadForm(['cv_file' => uploadOf($path, 'Jo Bloggs CV.docx')]))->assertRedirect();
        $this->post('/interviews', uploadForm(['cv_file' => uploadOf(SampleFiles::pdf(['']), 'Jo Bloggs scan.pdf')]))->assertSessionHasErrors('cv_file');

        foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
    });

    it('ignores a file when the host has left upload off', function () {
        config()->set('do-interview.intake.upload.enabled', false);
        $path = SampleFiles::docx(['The words in the file, of which there are more than twenty letters.']);

        $this->actingAs(uploadUser())->post('/interviews', uploadForm(['cv_file' => uploadOf($path, 'cv.docx')]))
            ->assertRedirect()->assertSessionHasNoErrors();

        expect(Interview::query()->sole()->cv)->toBeNull();
    });
});

it('has readers that say whether they can work here', function () {
    expect(DocxReader::available())->toBeTrue()
        ->and(PdfParserReader::available())->toBeTrue()
        ->and(MissingReader::available())->toBeFalse();
});
