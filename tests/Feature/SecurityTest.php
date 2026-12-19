<?php

namespace KareliaLabs\TranslationExport\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use KareliaLabs\TranslationExport\Jobs\Jobs;
use KareliaLabs\TranslationExport\Signature;
use KareliaLabs\TranslationExport\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\Entry;

class SecurityTest extends TestCase
{
    private string $job;

    protected function setUp(): void
    {
        parent::setUp();

        $this->englishGuide();
        $this->job = $this->export($this->super(), ['guide-1'], ['sv', 'de']);
    }

    private function translated(string $site = 'de'): string
    {
        return $this->translate($this->exported($this->job, $site), fn ($text) => mb_strtoupper($text));
    }

    private function refused(string $contents, string $message, string $name = 'translated.xlf'): void
    {
        $before = $this->contentFiles();

        $response = $this->upload($this->super(), $contents, $name);

        $response->assertStatus(422);
        $this->assertStringContainsString($message, $response->json('errors.file.0'));
        $this->assertSame($before, $this->contentFiles(), 'Nothing is saved.');
        $this->assertSame([], File::glob(Jobs::path($this->job, 'pending').'/*'), 'Nothing is kept.');
    }

    #[Test]
    public function a_file_with_a_changed_signature_is_refused(): void
    {
        $xliff = preg_replace('~(original="kte1:[0-9A-Z]{26}:de:)[0-9a-f]{40}~', '${1}'.str_repeat('0', 40), $this->translated());

        $this->refused($xliff, 'exported from another site, or its export details were changed');
    }

    #[Test]
    public function a_file_signed_by_another_site_is_refused(): void
    {
        $key = config('app.key');
        config(['app.key' => 'base64:'.base64_encode(str_repeat('x', 32))]);
        $foreign = Signature::stamp($this->job, 'de');
        config(['app.key' => $key]);

        $xliff = preg_replace('~original="kte1:[^"]+"~', 'original="'.$foreign.'"', $this->translated());

        $this->refused($xliff, 'exported from another site');
    }

    #[Test]
    public function a_file_moved_to_another_target_site_is_refused(): void
    {
        $xliff = preg_replace('~(original="kte1:[0-9A-Z]{26}:)de:~', '${1}sv:', $this->translated());

        $this->refused($xliff, 'exported from another site, or its export details were changed');
    }

    #[Test]
    public function a_file_without_export_details_is_refused(): void
    {
        $foreign = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <xliff xmlns="urn:oasis:names:tc:xliff:document:1.2" version="1.2">
          <file original="page.html" source-language="en" target-language="de" datatype="html">
            <body><trans-unit id="guide-1/title"><source>Hello</source><target>Hallo</target></trans-unit></body>
          </file>
        </xliff>
        XML;

        $this->refused($foreign, 'not one of this site\'s translation exports');
        $this->refused('{"not": "xml"}', 'no "unit" column', 'translated.csv');
    }

    #[Test]
    public function a_file_of_a_deleted_export_is_refused(): void
    {
        $xliff = $this->translated();
        $this->actingAs($this->super())->deleteJson($this->cp("jobs/{$this->job}"))->assertOk();

        $response = $this->upload($this->super(), $xliff)->assertStatus(422);
        $this->assertStringContainsString('no longer exists', $response->json('errors.file.0'));
    }

    #[Test]
    public function xml_with_an_external_entity_is_refused_and_the_entity_is_never_read(): void
    {
        $secret = storage_path('framework/testing/kte-secret.txt');
        File::put($secret, 'SECRET-CONTENT-7731');
        $url = 'file:///'.str_replace('\\', '/', ltrim($secret, '/'));

        $xliff = preg_replace(
            '~^<\?xml[^>]*\?>~',
            '$0'."\n".'<!DOCTYPE xliff [<!ENTITY xxe SYSTEM "'.$url.'">]>',
            $this->translated(),
        );
        $xliff = preg_replace('~<target>PACKING FOR A HIKE</target>~', '<target>&xxe;</target>', $xliff, 1);
        $this->assertStringContainsString('&xxe;', $xliff);
        $this->assertStringContainsString('<!DOCTYPE xliff', $xliff);

        $before = $this->contentFiles();
        $response = $this->upload($this->super(), $xliff)->assertStatus(422);

        $this->assertStringContainsString('declares a document type', $response->json('errors.file.0'));
        $this->assertStringNotContainsString('SECRET-CONTENT-7731', $response->getContent());
        $this->assertSame($before, $this->contentFiles());
        File::delete($secret);
    }

    #[Test]
    public function entity_expansion_is_refused(): void
    {
        $bomb = '<?xml version="1.0"?><!DOCTYPE lolz [<!ENTITY lol "lol"><!ENTITY lol2 "&lol;&lol;&lol;&lol;&lol;&lol;&lol;&lol;&lol;&lol;">'
            .'<!ENTITY lol3 "&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;">]>'
            .'<xliff xmlns="urn:oasis:names:tc:xliff:document:1.2" version="1.2"><file original="x"><body><trans-unit id="a"><source>&lol3;</source></trans-unit></body></file></xliff>';

        $this->refused($bomb, 'declares a document type');
    }

    #[Test]
    public function a_file_larger_than_the_limit_is_refused(): void
    {
        config(['statamic-translation-export.max_upload_kb' => 1]);

        $response = $this->fresh()->actingAs($this->super())->post($this->cp('import'), [
            'file' => UploadedFile::fake()->create('translated.xlf', 5, 'application/xml'),
        ], ['Accept' => 'application/json']);

        $response->assertStatus(422);
        $this->assertStringContainsString('larger than 1 KB', $response->json('errors.file.0'));
    }

    #[Test]
    public function a_file_with_more_segments_than_the_limit_is_refused(): void
    {
        config(['statamic-translation-export.max_segments' => 5]);

        $this->refused($this->translated(), 'more than the 5');
    }

    #[Test]
    public function a_zip_file_is_refused(): void
    {
        $zip = Jobs::find($this->job)->files()['zip'];

        $this->refused(File::get(Jobs::path($this->job, 'files/'.$zip)), 'Unzip it', $zip);
    }

    #[Test]
    public function a_file_with_two_documents_is_refused(): void
    {
        $xliff = $this->translated();
        preg_match('~<file .*?</file>~s', $xliff, $file);
        $xliff = str_replace('</file>', '</file>'.$file[0], $xliff);

        $this->refused($xliff, 'exactly one document');
    }

    #[Test]
    public function only_files_of_the_export_can_be_downloaded(): void
    {
        $this->actingAs($this->super())->get($this->cp("jobs/{$this->job}/files/job.json"))->assertNotFound();
        $this->actingAs($this->super())->get($this->cp("jobs/{$this->job}/files/..%2Fjob.json"))->assertNotFound();
        $this->actingAs($this->super())->get($this->cp('jobs/not-a-job/files/x.xlf'))->assertNotFound();
        $this->actingAs($this->super())->deleteJson($this->cp('jobs/..'))->assertNotFound();
        $this->assertNotNull(Jobs::find($this->job));
    }

    #[Test]
    public function apply_uses_the_uploaded_file_and_ignores_anything_else_sent(): void
    {
        $preview = $this->upload($this->super(), $this->translated())->assertOk()->json();

        $this->fresh()->actingAs($this->super())->postJson($preview['applyUrl'], [
            'fields' => ['guide-1|title'],
            'value' => 'Injected',
            'entries' => [['fields' => [['key' => 'guide-1|title', 'value' => 'Injected']]]],
        ])->assertOk();

        $this->assertSame('PACKING FOR A HIKE', Entry::find('guide-1')->in('de')->get('title'));
    }
}
