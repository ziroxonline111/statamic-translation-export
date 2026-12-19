<?php

namespace KareliaLabs\TranslationExport\Tests\Feature;

use Illuminate\Support\Facades\File;
use KareliaLabs\TranslationExport\Jobs\Jobs;
use KareliaLabs\TranslationExport\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;

class ImportTest extends TestCase
{
    private function upper(string $xliff, ?callable $only = null): string
    {
        return $this->translate($xliff, fn ($text) => mb_strtoupper($text), $only);
    }

    private function field(array $preview, string $key): array
    {
        return collect($preview['entries'])->flatMap(fn ($e) => $e['fields'])->firstWhere('key', $key);
    }

    #[Test]
    public function the_preview_shows_current_and_incoming_text_and_saves_nothing(): void
    {
        $this->englishGuide();
        $this->localization('guide-1', 'sv', 'guide-1-sv', ['title' => 'Packa lätt']);
        $job = $this->export($this->super(), ['guide-1'], ['sv']);
        $before = $this->contentFiles();

        $preview = $this->upload($this->super(), $this->upper($this->exported($job, 'sv')))->assertOk()->json();

        $this->assertSame('Swedish', $preview['site']['name']);
        $this->assertSame('published', $preview['entries'][0]['target']);

        $title = $this->field($preview, 'guide-1|title');
        $this->assertTrue($title['changed']);
        $this->assertTrue($title['selected']);
        $this->assertSame([['t' => 'Packa lätt', 'm' => []]], $title['segments'][0]['current']);
        $this->assertSame([['t' => 'PACKING FOR A HIKE', 'm' => []]], $title['segments'][0]['incoming']);
        $this->assertArrayNotHasKey('value', $title, 'The new value stays on the server.');

        $intro = $this->field($preview, 'guide-1|intro');
        $this->assertSame('inherited', $intro['current']);

        $body = $this->field($preview, 'guide-1|body');
        $paragraph = collect($body['segments'])->firstWhere('id', 'body/1');
        $this->assertSame([
            ['t' => 'YOUR ', 'm' => []], ['t' => 'SHELTER', 'm' => ['bold']], ['t' => ' AND YOUR ', 'm' => []],
            ['t' => 'BAG', 'm' => ['italic']], ['t' => '.', 'm' => []],
        ], $paragraph['incoming']);
        $this->assertSame([['t' => 'DAY ONE', 'm' => []], ['br' => true], ['t' => 'DAY TWO', 'm' => []]], collect($body['segments'])->firstWhere('id', 'body/5')['incoming']);

        $this->assertSame($before, $this->contentFiles());
    }

    #[Test]
    public function apply_writes_only_the_chosen_fields_into_the_target_site(): void
    {
        $this->englishGuide();
        $this->localization('guide-1', 'sv', 'guide-1-sv', ['title' => 'Packa lätt']);
        $english = File::get(Entry::find('guide-1')->path());
        $job = $this->export($this->super(), ['guide-1'], ['sv']);

        $this->import($this->super(), $this->upper($this->exported($job, 'sv')), ['guide-1|title', 'guide-1|body'])
            ->assertOk()->assertJson(['entries' => 1, 'fields' => 2, 'created' => 0]);

        $sv = Entry::find('guide-1-sv');
        $this->assertSame('PACKING FOR A HIKE', $sv->get('title'));
        $this->assertSame('THE BIG THREE', $sv->get('body')[0]['content'][0]['text']);
        $this->assertFalse($sv->has('intro'), 'A field that was not ticked is not written.');
        $this->assertFalse($sv->has('sections'));
        $this->assertSame('super', $sv->get('updated_by'));
        $this->assertSame(
            ['title', 'body', 'updated_by', 'updated_at'],
            array_keys($sv->data()->all()),
        );

        $this->assertSame($english, File::get(Entry::find('guide-1')->path()), 'The source entry is untouched.');
        $this->assertNull(Entry::find('guide-1')->in('de'), 'No other site is touched.');
    }

    #[Test]
    public function a_missing_localization_is_created_as_a_draft_from_the_exported_entry(): void
    {
        $this->englishGuide();
        $job = $this->export($this->super(), ['guide-1'], ['de']);

        $this->import($this->super(), $this->upper($this->exported($job, 'de')))
            ->assertOk()->assertJson(['entries' => 1, 'created' => 1]);

        $de = Entry::find('guide-1')->in('de');
        $en = Entry::find('guide-1');

        $this->assertNotNull($de);
        $this->assertSame('guide-1', $de->origin()->id());
        $this->assertFalse($de->published(), 'New translations are drafts until someone publishes them.');
        $this->assertSame('guide-1', $de->slug());

        $this->assertSame('PACKING FOR A HIKE', $de->get('title'));
        $this->assertSame("A LIGHT PACK.\nTWO LINES.", $de->get('intro'));
        $this->assertSame("- HEAVY ITEMS CLOSE TO YOUR BACK.\n", $de->get('tips'), 'The trailing line break of the markdown stays.');

        // Formatting and structure come back as they were.
        $body = $de->get('body');
        $this->assertSame([$this->t('YOUR '), $this->t('SHELTER', 'bold'), $this->t(' AND YOUR '), $this->t('BAG', 'italic'), $this->t('.')], $body[1]['content']);
        $this->assertSame([$this->t('READ THE '), $this->t('GUIDE', $this->link('/guides/bags')), $this->t(' FIRST')], $body[2]['content'][1]['content'][0]['content']);
        $this->assertSame([$this->t('DAY ONE'), ['type' => 'hardBreak'], $this->t('DAY TWO')], $body[5]['content']);
        $this->assertSame(['id' => 'set-callout', 'values' => ['type' => 'callout', 'heading' => 'BEFORE YOU GO', 'text' => 'TELL SOMEONE.']], $body[4]['attrs']);
        $this->assertSame(['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [$this->t('THE BIG THREE')]], $body[0]);

        $this->assertSame(
            [
                ['id' => 'row-text', 'type' => 'text_block', 'enabled' => true, 'heading' => 'FOOD', 'text' => "PLAN **800 G** A DAY.\n"],
                ['id' => 'row-gear', 'type' => 'gear', 'enabled' => true, 'name' => 'MUG', 'weight' => 85],
            ],
            $de->get('sections'),
        );
        $this->assertSame([['id' => 'grid-1', 'item' => 'MAP', 'note' => 'EVEN WITH A PHONE.'], ['id' => 'grid-2', 'item' => 'TORCH']], $de->get('checklist'));
        $this->assertSame(['meta_title' => 'PACKING', 'meta_description' => 'WHAT TO BRING.'], $de->get('seo'));
        $this->assertSame([$this->t('SHORT '), $this->t('SUMMARY', 'bold')], $de->get('summary'));

        // Fields that were not exported are not written; the German site takes them from English.
        foreach (['reading_time', 'featured', 'internal_note', 'price'] as $handle) {
            $this->assertFalse($de->has($handle), $handle);
        }
        $this->assertSame(6, $de->value('reading_time'));
        $this->assertSame('Packing for a hike', $en->get('title'));
    }

    #[Test]
    public function new_localizations_can_be_published_straight_away_by_config(): void
    {
        config(['statamic-translation-export.publish_new_localizations' => true]);
        $this->englishGuide();
        $this->localization('guide-1', 'sv', 'guide-1-sv', ['title' => 'Packa'], published: false);
        $job = $this->export($this->super(), ['guide-1'], ['sv', 'de']);

        $this->import($this->super(), $this->upper($this->exported($job, 'de')))->assertOk()->assertJson(['created' => 1]);
        $this->import($this->super(), $this->upper($this->exported($job, 'sv')), ['guide-1|title'])->assertOk()->assertJson(['created' => 0]);

        $this->assertTrue(Entry::find('guide-1')->in('de')->published());
        $this->assertFalse(Entry::find('guide-1-sv')->published(), 'An existing draft stays a draft.');
    }

    #[Test]
    public function a_new_localization_takes_the_origin_the_collection_asks_for(): void
    {
        // Default ("select"): the entry that was exported is the origin.
        $this->englishGuide();
        $this->localization('guide-1', 'sv', 'guide-1-sv', ['title' => 'Packa lätt']);
        $job = $this->export($this->super(), ['guide-1-sv'], ['de'], 'xliff', 'sv');
        $this->import($this->super(), $this->upper($this->exported($job, 'de')))->assertOk();
        $this->assertSame('guide-1-sv', Entry::find('guide-1')->in('de')->origin()->id());

        // "root": the root entry is the origin.
        Entry::find('guide-1')->in('de')->delete();
        $this->guides(['en', 'sv', 'de'], 'root');
        $job = $this->export($this->super(), ['guide-1-sv'], ['de'], 'xliff', 'sv');
        $this->import($this->super(), $this->upper($this->exported($job, 'de')))->assertOk();
        $this->assertSame('guide-1', Entry::find('guide-1')->in('de')->origin()->id());
        $this->assertSame('PACKA LÄTT', Entry::find('guide-1')->in('de')->get('title'));
    }

    #[Test]
    public function a_field_whose_source_changed_after_the_export_is_flagged_and_not_ticked(): void
    {
        $this->englishGuide();
        $job = $this->export($this->super(), ['guide-1'], ['de']);
        Entry::find('guide-1')->set('title', 'Packing for a long hike')->save();

        $preview = $this->upload($this->super(), $this->upper($this->exported($job, 'de')))->assertOk()->json();
        $title = $this->field($preview, 'guide-1|title');

        $this->assertTrue($title['outdated']);
        $this->assertTrue($title['selectable']);
        $this->assertFalse($title['selected']);
        $this->assertSame('changed', $title['segments'][0]['source']);
        $this->assertStringContainsString('changed in the source after the export', $title['warnings'][0]);
        $this->assertTrue($this->field($preview, 'guide-1|intro')['selected']);
        $this->assertSame(1, $preview['totals']['outdated']);

        $keys = collect($preview['entries'])->flatMap(fn ($e) => $e['fields'])->where('selected', true)->pluck('key')->all();
        $this->fresh()->actingAs($this->super())->postJson($preview['applyUrl'], ['fields' => $keys])->assertOk();

        $de = Entry::find('guide-1')->in('de');
        $this->assertFalse($de->has('title'));
        $this->assertSame("A LIGHT PACK.\nTWO LINES.", $de->get('intro'));
    }

    #[Test]
    public function an_entry_deleted_after_the_export_is_shown_and_cannot_be_applied(): void
    {
        $this->englishGuide();
        $this->englishGuide('guide-2', ['title' => 'Choosing a sleeping bag']);
        $job = $this->export($this->super(), ['guide-1', 'guide-2'], ['de']);
        Entry::find('guide-2')->delete();

        $preview = $this->upload($this->super(), $this->upper($this->exported($job, 'de')))->assertOk()->json();
        $deleted = collect($preview['entries'])->firstWhere('id', 'guide-2');

        $this->assertFalse($deleted['exists']);
        $this->assertStringContainsString('deleted after the export', $deleted['problem']);
        $this->assertFalse(collect($deleted['fields'])->contains('selectable', true));

        $this->fresh()->actingAs($this->super())->postJson($preview['applyUrl'], ['fields' => ['guide-2|title']])
            ->assertStatus(422)->assertJsonValidationErrors('fields');

        $this->fresh()->actingAs($this->super())->postJson($preview['applyUrl'], ['fields' => ['guide-1|title']])
            ->assertOk()->assertJson(['entries' => 1, 'fields' => 1]);
    }

    #[Test]
    public function missing_and_empty_segments_keep_their_text(): void
    {
        $this->englishGuide();
        $job = $this->export($this->super(), ['guide-1'], ['de']);

        // Translate everything except one paragraph (removed from the file) and one grid cell (left empty).
        $xliff = $this->upper($this->exported($job, 'de'), fn ($id) => $id !== 'guide-1/checklist/#grid-1/note');
        $xliff = preg_replace('~<trans-unit id="guide-1/body/1".*?</trans-unit>~s', '', $xliff);

        $preview = $this->upload($this->super(), $xliff)->assertOk()->json();
        $body = $this->field($preview, 'guide-1|body');
        $checklist = $this->field($preview, 'guide-1|checklist');

        $this->assertSame('missing', collect($body['segments'])->firstWhere('id', 'body/1')['state']);
        $this->assertSame('empty', collect($checklist['segments'])->firstWhere('id', 'checklist/#grid-1/note')['state']);
        $this->assertStringContainsString('1 segment has no translation in the file and keeps the source text', implode(' ', $body['warnings']));

        $this->import($this->super(), $xliff)->assertOk();
        $de = Entry::find('guide-1')->in('de');

        $this->assertSame(Entry::find('guide-1')->get('body')[1], $de->get('body')[1]);
        $this->assertSame('THE BIG THREE', $de->get('body')[0]['content'][0]['text']);
        $this->assertSame([['id' => 'grid-1', 'item' => 'MAP', 'note' => 'Even with a phone.'], ['id' => 'grid-2', 'item' => 'TORCH']], $de->get('checklist'));
    }

    #[Test]
    public function into_an_existing_translation_only_the_segments_that_differ_are_written(): void
    {
        $this->englishGuide();
        $swedishBody = Entry::find('guide-1')->get('body');
        $swedishBody[0]['content'][0]['text'] = 'De tre stora';
        $swedishBody[3]['content'][0]['content'][0]['text'] = 'Packa efter vädret.';
        $this->localization('guide-1', 'sv', 'guide-1-sv', ['title' => 'Packa lätt', 'body' => $swedishBody]);

        $job = $this->export($this->super(), ['guide-1'], ['sv']);
        $units = $this->units($this->exported($job, 'sv'));
        $this->assertSame('De tre stora', $units['guide-1/body/0']['target'], 'The Swedish text is filled in for review.');

        // The translator changes one paragraph and leaves the rest as filled in.
        $xliff = str_replace('<target state="needs-review-translation">De tre stora</target>', '<target>De tre viktigaste</target>', $this->exported($job, 'sv'));

        $preview = $this->upload($this->super(), $xliff)->assertOk()->json();
        $body = $this->field($preview, 'guide-1|body');
        $this->assertSame('target', $body['base']);
        $this->assertSame(['changed' => 1, 'unchanged' => 7, 'empty' => 0, 'missing' => 0, 'source' => 0], $body['counts']);
        $this->assertFalse($this->field($preview, 'guide-1|title')['changed']);

        $this->import($this->super(), $xliff)->assertOk()->assertJson(['fields' => 1]);

        $expected = $swedishBody;
        $expected[0]['content'][0]['text'] = 'De tre viktigaste';
        $this->assertSame($expected, Entry::find('guide-1-sv')->get('body'));
    }

    #[Test]
    public function a_link_the_translation_points_elsewhere_keeps_its_address(): void
    {
        $this->englishGuide();
        $swedishBody = Entry::find('guide-1')->get('body');
        $swedishBody[2]['content'][1]['content'][0]['content'] = [$this->t('Läs '), $this->t('guiden', $this->link('/sv/guider/sovsackar')), $this->t(' först')];
        $this->localization('guide-1', 'sv', 'guide-1-sv', ['title' => 'Packa lätt', 'body' => $swedishBody]);

        $job = $this->export($this->super(), ['guide-1'], ['sv']);
        $xliff = $this->exported($job, 'sv');
        $this->assertStringNotContainsString('sovsackar', $xliff, 'Link addresses are not written into the file.');

        // The Swedish link has its own tag in the filled-in target, apart from the English one.
        $this->assertSame('Läs <g id="2" ctype="link">guiden</g> först', $this->units($xliff)['guide-1/body/2/content/1/content/0']['target']);
        $xliff = str_replace('>guiden</g>', '>guiden om sovsäckar</g>', $xliff, $replaced);
        $this->assertSame(1, $replaced);
        $this->import($this->super(), $xliff, ['guide-1|body'])->assertOk()->assertJson(['fields' => 1]);

        $paragraph = Entry::find('guide-1-sv')->get('body')[2]['content'][1]['content'][0]['content'];
        $this->assertSame([$this->t('Läs '), $this->t('guiden om sovsäckar', $this->link('/sv/guider/sovsackar')), $this->t(' först')], $paragraph);
    }

    #[Test]
    public function the_import_is_recorded_on_the_job_with_its_file(): void
    {
        $this->englishGuide();
        $job = $this->export($this->super(), ['guide-1'], ['sv', 'de']);

        $this->import($this->super(), $this->upper($this->exported($job, 'de')))->assertOk();

        $record = Jobs::find($job);
        $this->assertSame(['guide-1'], array_keys($record->imported('de')));
        $this->assertSame([], $record->imported('sv'));
        $this->assertCount(1, $record->get('imports'));
        $this->assertSame('de', $record->get('imports.0.site'));
        $this->assertSame(1, $record->get('imports.0.created'));
        $this->assertSame([], File::glob(Jobs::path($job, 'pending').'/*'), 'Nothing is left waiting.');

        $row = $this->actingAs($this->super())->getJson($this->cp('jobs'))->json('jobs.0');
        $this->assertSame('partly', $row['status']);
        $this->assertSame([1, 0], [$row['targets'][1]['imported'], $row['targets'][0]['imported']]);
        $this->actingAs($this->super())->get($row['imports'][0]['url'])->assertOk();
    }

    #[Test]
    public function a_preview_can_only_be_applied_by_the_person_who_uploaded_it(): void
    {
        $this->englishGuide();
        $job = $this->export($this->super(), ['guide-1'], ['de']);
        $preview = $this->upload($this->super(), $this->upper($this->exported($job, 'de')))->assertOk()->json();

        $other = tap($this->user('other@example.com'), fn ($user) => $user->makeSuper()->save());

        $this->fresh()->actingAs($other)->postJson($preview['applyUrl'], ['fields' => ['guide-1|title']])
            ->assertStatus(422)->assertJsonValidationErrors('file');
        $this->assertNull(Entry::find('guide-1')->in('de'));
    }

    #[Test]
    public function with_revisions_on_the_entry_is_saved_and_a_working_copy_is_left_alone_with_a_warning(): void
    {
        $revisions = storage_path('framework/testing/translation-export-revisions');
        File::deleteDirectory($revisions);
        config(['statamic.revisions.enabled' => true, 'statamic.revisions.path' => $revisions]);
        Collection::find('guides')->revisionsEnabled(true)->save();

        try {
            $this->englishGuide();
            $this->localization('guide-1', 'sv', 'guide-1-sv', ['title' => 'Packa']);
            $this->localization('guide-1', 'de', 'guide-1-de', ['title' => 'Packen']);
            $draft = Entry::find('guide-1-sv');
            $draft->set('title', 'Packa, utkast');
            $draft->makeWorkingCopy()->save();
            $this->assertTrue(Entry::find('guide-1-sv')->hasWorkingCopy());

            $job = $this->export($this->super(), ['guide-1'], ['sv', 'de']);
            $preview = $this->upload($this->super(), $this->upper($this->exported($job, 'sv')))->assertOk()->json();
            $this->assertStringContainsString('a working copy', $preview['entries'][0]['notice']);
            $this->assertNull($this->upload($this->super(), $this->upper($this->exported($job, 'de')))->assertOk()->json('entries.0.notice'));

            $this->fresh()->actingAs($this->super())->postJson($preview['applyUrl'], ['fields' => ['guide-1|title']])->assertOk();

            $sv = Entry::find('guide-1-sv');
            $this->assertSame('PACKING FOR A HIKE', $sv->get('title'));
            $this->assertSame('Packa, utkast', $sv->fromWorkingCopy()->get('title'), 'The working copy keeps its own text.');
            $this->assertCount(0, $sv->revisions(), 'The import makes no revision.');
        } finally {
            File::deleteDirectory($revisions);
        }
    }

    #[Test]
    public function previews_that_were_never_applied_are_deleted_after_a_day(): void
    {
        $this->englishGuide();
        $job = $this->export($this->super(), ['guide-1'], ['de']);
        $preview = $this->upload($this->super(), $this->upper($this->exported($job, 'de')))->assertOk()->json();
        $files = File::glob(Jobs::path($job, 'pending').'/*');
        $this->assertCount(2, $files);

        $this->actingAs($this->super())->get($this->cp(''))->assertOk();
        $this->assertCount(2, File::glob(Jobs::path($job, 'pending').'/*'), 'A recent preview is kept.');

        foreach ($files as $file) {
            touch($file, time() - 86401);
        }
        $this->actingAs($this->super())->get($this->cp(''))->assertOk();

        $this->assertSame([], File::glob(Jobs::path($job, 'pending').'/*'));
        $this->fresh()->actingAs($this->super())->postJson($preview['applyUrl'], ['fields' => ['guide-1|title']])
            ->assertStatus(422)->assertJsonValidationErrors('file');
    }

    #[Test]
    public function only_fields_of_this_file_can_be_applied(): void
    {
        $this->englishGuide();
        $job = $this->export($this->super(), ['guide-1'], ['de']);
        $preview = $this->upload($this->super(), $this->upper($this->exported($job, 'de')))->assertOk()->json();

        $this->fresh()->actingAs($this->super())->postJson($preview['applyUrl'], ['fields' => ['guide-1|internal_note']])
            ->assertStatus(422)->assertJsonValidationErrors('fields');
        $this->assertNull(Entry::find('guide-1')->in('de'));
    }
}
