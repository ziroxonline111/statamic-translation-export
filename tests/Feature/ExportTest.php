<?php

namespace KareliaLabs\TranslationExport\Tests\Feature;

use Illuminate\Support\Facades\File;
use KareliaLabs\TranslationExport\Jobs\Jobs;
use KareliaLabs\TranslationExport\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;

class ExportTest extends TestCase
{
    private function exportedUnits(array $entries = ['guide-1'], string $site = 'sv'): array
    {
        return $this->units($this->exported($this->export($this->super(), $entries, [$site]), $site));
    }

    #[Test]
    public function text_textarea_and_markdown_fields_are_exported(): void
    {
        $this->englishGuide();
        $units = $this->exportedUnits();

        $this->assertSame('Packing for a hike', $units['guide-1/title']['source']);
        $this->assertSame('Title', $units['guide-1/title']['label']);
        $this->assertSame("A light pack.\nTwo lines.", $units['guide-1/intro']['source']);
        $this->assertSame('- Heavy items close to your back.', $units['guide-1/tips']['source']);
        $this->assertNull($units['guide-1/title']['target']);
    }

    #[Test]
    public function bard_blocks_become_one_segment_each_with_formatting_as_inline_tags(): void
    {
        $this->englishGuide();
        $units = $this->exportedUnits();

        $this->assertSame('The big three', $units['guide-1/body/0']['source']);
        $this->assertSame('Body > 1. Heading', $units['guide-1/body/0']['label']);
        $this->assertSame('Your <g id="1" ctype="bold">shelter</g> and your <g id="2" ctype="italic">bag</g>.', $units['guide-1/body/1']['source']);
        $this->assertSame('Tent', $units['guide-1/body/2/content/0/content/0']['source']);
        $this->assertSame('Read the <g id="1" ctype="link">guide</g> first', $units['guide-1/body/2/content/1/content/0']['source']);
        $this->assertSame('Pack for the weather.', $units['guide-1/body/3/content/0']['source']);
        $this->assertSame('Day one<x id="1" ctype="lb"/>Day two', $units['guide-1/body/5']['source']);
        $this->assertSame('Short <g id="1" ctype="bold">summary</g>', $units['guide-1/summary']['source'], 'An inline Bard field is one segment.');

        // The link's address stays on the site, in the job record, not in the file.
        $this->assertStringNotContainsString('/guides/bags', $this->exported($this->export($this->super(), ['guide-1'], ['de']), 'de'));
    }

    #[Test]
    public function text_inside_replicator_grid_group_and_bard_sets_is_exported(): void
    {
        $this->englishGuide();
        $units = $this->exportedUnits();

        $this->assertSame('Before you go', $units['guide-1/body/#set-callout/attrs/values/heading']['source']);
        $this->assertSame('Body > 5. Callout > Heading', $units['guide-1/body/#set-callout/attrs/values/heading']['label']);
        $this->assertSame('Tell someone.', $units['guide-1/body/#set-callout/attrs/values/text']['source']);
        $this->assertSame('Food', $units['guide-1/sections/#row-text/heading']['source']);
        $this->assertSame('Plan **800 g** a day.', $units['guide-1/sections/#row-text/text']['source']);
        $this->assertSame('Mug', $units['guide-1/sections/#row-gear/name']['source']);
        $this->assertSame('Sections > 2. Gear tip > Name', $units['guide-1/sections/#row-gear/name']['label']);
        $this->assertSame('Map', $units['guide-1/checklist/#grid-1/item']['source']);
        $this->assertSame('Even with a phone.', $units['guide-1/checklist/#grid-1/note']['source']);
        $this->assertSame('Torch', $units['guide-1/checklist/#grid-2/item']['source']);
        $this->assertSame('Checklist > Row 2 > Item', $units['guide-1/checklist/#grid-2/item']['label']);
        $this->assertSame('Packing', $units['guide-1/seo/meta_title']['source']);
        $this->assertSame('What to bring.', $units['guide-1/seo/meta_description']['source']);
        $this->assertArrayNotHasKey('guide-1/checklist/#grid-2/note', $units, 'An empty cell has nothing to translate.');
    }

    #[Test]
    public function only_text_in_localizable_fields_is_exported_and_other_types_are_listed(): void
    {
        $this->englishGuide();

        $response = $this->fresh()->actingAs($this->super())->postJson($this->cp('export'), [
            'source' => 'en', 'targets' => ['sv'], 'format' => 'xliff', 'entries' => ['guide-1'],
        ])->assertOk();

        $xliff = $this->exported($response->json('job'), 'sv');
        $ids = array_keys($this->units($xliff));

        $this->assertCount(20, $ids);
        foreach (['reading_time', 'featured', 'internal_note', 'price', 'weight'] as $handle) {
            $this->assertEmpty(preg_grep("~{$handle}~", $ids), "{$handle} is not exported");
        }
        $this->assertStringNotContainsString('Not for translation', $xliff);

        $skipped = collect($response->json('summary.skipped'))->map(fn ($s) => $s['label'].' ('.$s['type'].')')->sort()->values()->all();
        $this->assertSame(['Featured (toggle)', 'Reading time (integer)', 'Sections > Gear tip > Weight (integer)', 'Slug (slug)'], $skipped);
        $this->assertSame(1, $response->json('summary.entries'));
        $this->assertSame(20, $response->json('summary.segments'));
    }

    #[Test]
    public function an_existing_translation_is_filled_in_for_review(): void
    {
        $this->englishGuide();
        $this->localization('guide-1', 'sv', 'guide-1-sv', ['title' => 'Packa för en vandring']);

        $job = $this->export($this->super(), ['guide-1'], ['sv', 'de']);
        $sv = $this->units($this->exported($job, 'sv'));
        $de = $this->units($this->exported($job, 'de'));

        $this->assertSame('Packa för en vandring', $sv['guide-1/title']['target']);
        $this->assertSame('needs-review-translation', $sv['guide-1/title']['state']);
        $this->assertNull($sv['guide-1/intro']['target'], 'Text the Swedish site takes from English is not filled in.');
        $this->assertNull($de['guide-1/title']['target']);
    }

    #[Test]
    public function several_target_sites_give_one_file_each_and_a_zip(): void
    {
        $this->englishGuide();
        $job = Jobs::find($this->export($this->super(), ['guide-1'], ['sv', 'de']));

        $this->assertSame(['sv', 'de', 'zip'], array_keys($job->files()));
        $this->assertStringContainsString('target-language="sv-SE"', $this->exported($job->id(), 'sv'));
        $this->assertStringContainsString('target-language="de-DE"', $this->exported($job->id(), 'de'));

        $zip = new \ZipArchive;
        $this->assertTrue($zip->open(Jobs::path($job->id(), 'files/'.$job->files()['zip'])));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();
        sort($names);
        $this->assertSame([$job->files()['de'], $job->files()['sv']], $names);

        $this->actingAs($this->super())->get($this->cp("jobs/{$job->id()}/files/{$job->files()['zip']}"))
            ->assertOk()->assertHeader('content-type', 'application/zip');
    }

    #[Test]
    public function the_export_is_recorded_as_a_job(): void
    {
        $this->englishGuide();
        $job = Jobs::find($this->export($this->super(), ['guide-1'], ['sv', 'de'], 'csv'));

        $this->assertSame('super', $job->get('user'));
        $this->assertSame('en', $job->source());
        $this->assertSame(['sv', 'de'], $job->targets());
        $this->assertSame('csv', $job->format());
        $this->assertSame(['guide-1'], array_keys($job->entries()));
        $this->assertTrue(File::exists(Jobs::path($job->id(), 'files/'.$job->files()['sv'])));

        $list = $this->actingAs($this->super())->getJson($this->cp('jobs'))->assertOk()->json('jobs');
        $this->assertCount(1, $list);
        $this->assertSame('sent', $list[0]['status']);
        $this->assertSame('CSV', $list[0]['format']);
        $this->assertSame(['Swedish', 'German'], array_column($list[0]['targets'], 'name'));
    }

    #[Test]
    public function entries_from_several_collections_go_into_one_export_and_back(): void
    {
        Collection::make('notes')->title('Notes')->routes('/notes/{slug}')->sites(['en', 'sv', 'de'])->save();
        Blueprint::make('note')->setNamespace('collections.notes')->setContents(['tabs' => ['main' => ['sections' => [['fields' => [
            ['handle' => 'title', 'field' => ['type' => 'text', 'display' => 'Title', 'localizable' => true]],
        ]]]]]])->save();
        Entry::make()->id('note-1')->collection('notes')->locale('en')->slug('a-short-note')->data(['title' => 'A short note'])->save();
        $this->englishGuide();

        $job = $this->export($this->super(), ['guide-1', 'note-1'], ['sv']);
        $units = $this->units($this->exported($job, 'sv'));

        $this->assertSame('A short note', $units['note-1/title']['source']);
        $this->assertSame('Packing for a hike', $units['guide-1/title']['source']);
        $this->assertSame(['guides', 'notes'], collect(Jobs::find($job)->entries())->pluck('collection')->sort()->values()->all());
        $this->assertSame(['Guides', 'Notes'], collect($this->actingAs($this->super())->getJson($this->cp('jobs'))->json('jobs.0.collections'))->sort()->values()->all());

        $this->import($this->super(), $this->translate($this->exported($job, 'sv'), fn ($text) => "SV {$text}"))->assertOk()->assertJson(['entries' => 2, 'created' => 2]);

        $this->assertSame('SV A short note', Entry::find('note-1')->in('sv')->get('title'));
        $this->assertSame('SV Packing for a hike', Entry::find('guide-1')->in('sv')->get('title'));
        $this->assertSame('imported', $this->actingAs($this->super())->getJson($this->cp('jobs'))->json('jobs.0.status'));
    }

    #[Test]
    public function the_entry_list_shows_the_source_sites_entries_and_their_translations(): void
    {
        $this->englishGuide();
        $this->englishGuide('guide-2', ['title' => 'Choosing a sleeping bag']);
        $this->localization('guide-1', 'sv', 'guide-1-sv', ['title' => 'Packa'], false);

        $entries = $this->actingAs($this->super())
            ->getJson($this->cp('export/entries?collection=guides&site=en'))
            ->assertOk()->json('entries');

        $this->assertSame(['Choosing a sleeping bag', 'Packing for a hike'], array_column($entries, 'title'));
        $this->assertSame(['en' => 'published', 'sv' => 'draft', 'de' => null], $entries[1]['sites']);
    }

    #[Test]
    public function a_target_site_cannot_be_the_source_site(): void
    {
        $this->englishGuide();

        $this->actingAs($this->super())->postJson($this->cp('export'), [
            'source' => 'en', 'targets' => ['en'], 'format' => 'xliff', 'entries' => ['guide-1'],
        ])->assertStatus(422)->assertJsonValidationErrors('targets');
    }
}
