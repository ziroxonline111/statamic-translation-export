<?php

namespace KareliaLabs\TranslationExport\Tests\Feature;

use Illuminate\Support\Facades\File;
use KareliaLabs\TranslationExport\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;

/**
 * With revisions on, the import saves an entry as the Control Panel would save
 * it for the importing person.
 */
class RevisionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        File::deleteDirectory($this->revisionsDirectory());
        config(['statamic.revisions.enabled' => true, 'statamic.revisions.path' => $this->revisionsDirectory()]);
        Collection::find('guides')->revisionsEnabled(true)->save();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->revisionsDirectory());

        parent::tearDown();
    }

    private function revisionsDirectory(): string
    {
        return storage_path('framework/testing/translation-export-revisions');
    }

    /** May use the addon and edit and publish guides in English and Swedish. */
    private function publisher()
    {
        $this->role('publisher', ['use translation export', 'access en site', 'access sv site', 'view guides entries', 'edit guides entries', 'publish guides entries']);

        return $this->user('publisher@example.com', ['publisher']);
    }

    /** An English guide with a published Swedish version, and the Swedish file with a new title. */
    private function swedishTitle(bool $published = true): string
    {
        $this->englishGuide();
        $this->localization('guide-1', 'sv', 'guide-1-sv', ['title' => 'Packa för en vandring'], $published);
        $job = $this->export($this->super(), ['guide-1'], ['sv']);

        return $this->translate($this->exported($job, 'sv'), fn ($text) => "NY {$text}", fn ($id) => $id === 'guide-1/title');
    }

    private function workingCopy(string $id, string $title, $user): void
    {
        $entry = clone Entry::find($id);
        $entry->set('title', $title)->makeWorkingCopy()->user($user)->save();
    }

    #[Test]
    public function an_editor_who_may_not_publish_gets_a_working_copy_and_the_published_entry_stays(): void
    {
        $xliff = $this->swedishTitle();
        $editor = $this->editor();
        $this->assertFalse($editor->can('publish', Entry::find('guide-1-sv')));
        $before = $this->contentFiles();

        $preview = $this->upload($editor, $xliff)->assertOk()->json();
        $entry = collect($preview['entries'])->firstWhere('id', 'guide-1');
        $this->assertSame('Packing for a hike', $entry['title'], 'The heading is the source entry\'s title.');
        $this->assertSame('published', $entry['target']);
        $this->assertSame('working-copy', $entry['saveAs']);
        $this->assertTrue($entry['allowed']);
        $this->assertNull($entry['problem']);
        $this->assertStringContainsString('saved as a working copy', $entry['notice']);
        $this->assertSame(1, $preview['totals']['workingCopies']);

        $this->fresh()->actingAs($editor)->postJson($preview['applyUrl'], ['fields' => ['guide-1|title']])
            ->assertOk()->assertJson(['entries' => 1, 'fields' => 1, 'created' => 0, 'published' => 0, 'workingCopies' => 1]);

        $live = Entry::find('guide-1-sv');
        $this->assertSame('Packa för en vandring', $live->get('title'), 'The published entry is not changed, also not in memory.');
        $this->assertTrue($live->published());
        $this->assertSame('NY Packing for a hike', $live->workingCopy()->attribute('data')['title']);
        $this->assertSame($editor->id(), $live->workingCopy()->user()->id());
        $this->assertSame($before, $this->contentFiles(), 'No content file is written.');
    }

    #[Test]
    public function an_entry_with_a_working_copy_is_not_imported_for_an_editor_who_may_not_publish(): void
    {
        $xliff = $this->swedishTitle();
        $editor = $this->editor();
        $this->workingCopy('guide-1-sv', 'Utkast', $editor);

        $preview = $this->upload($editor, $xliff)->assertOk()->json();
        $entry = collect($preview['entries'])->firstWhere('id', 'guide-1');
        $this->assertFalse($entry['allowed']);
        $this->assertFalse($entry['denied']);
        $this->assertNull($entry['saveAs']);
        $this->assertStringContainsString('working copy', $entry['problem']);
        $this->assertStringContainsString('not imported', $entry['problem']);
        $this->assertFalse(collect($entry['fields'])->contains('selectable', true));
        $this->assertSame(1, $preview['totals']['blocked']);

        $this->fresh()->actingAs($editor)->postJson($preview['applyUrl'], ['fields' => ['guide-1|title']])->assertStatus(422);

        $live = Entry::find('guide-1-sv');
        $this->assertSame('Packa för en vandring', $live->get('title'));
        $this->assertSame('Utkast', $live->workingCopy()->attribute('data')['title'], 'The working copy is left as it is.');
    }

    #[Test]
    public function someone_who_may_publish_saves_the_entry_itself(): void
    {
        $xliff = $this->swedishTitle();
        $publisher = $this->publisher();

        $preview = $this->upload($publisher, $xliff)->assertOk()->json();
        $entry = collect($preview['entries'])->firstWhere('id', 'guide-1');
        $this->assertSame('entry', $entry['saveAs']);
        $this->assertNull($entry['notice']);
        $this->assertSame(0, $preview['totals']['workingCopies']);

        $this->fresh()->actingAs($publisher)->postJson($preview['applyUrl'], ['fields' => ['guide-1|title']])
            ->assertOk()->assertJson(['workingCopies' => 0]);

        $live = Entry::find('guide-1-sv');
        $this->assertSame('NY Packing for a hike', $live->get('title'));
        $this->assertFalse($live->hasWorkingCopy());
        $this->assertSame('publisher@example.com', $live->lastModifiedBy()->email());
    }

    #[Test]
    public function someone_who_may_publish_leaves_a_working_copy_as_it_is_and_is_told_so(): void
    {
        $xliff = $this->swedishTitle();
        $publisher = $this->publisher();
        $this->workingCopy('guide-1-sv', 'Utkast', $this->editor());

        $preview = $this->upload($publisher, $xliff)->assertOk()->json();
        $entry = collect($preview['entries'])->firstWhere('id', 'guide-1');
        $this->assertSame('entry', $entry['saveAs']);
        $this->assertTrue($entry['allowed']);
        $this->assertStringContainsString('leaves the working copy as it is', $entry['notice']);

        $this->fresh()->actingAs($publisher)->postJson($preview['applyUrl'], ['fields' => ['guide-1|title']])->assertOk();

        $live = Entry::find('guide-1-sv');
        $this->assertSame('NY Packing for a hike', $live->get('title'));
        $this->assertSame('Utkast', $live->workingCopy()->attribute('data')['title']);
    }

    #[Test]
    public function a_draft_is_saved_directly_as_the_control_panel_does(): void
    {
        $xliff = $this->swedishTitle(published: false);
        $editor = $this->editor();

        $preview = $this->upload($editor, $xliff)->assertOk()->json();
        $this->assertSame('entry', collect($preview['entries'])->firstWhere('id', 'guide-1')['saveAs']);

        $this->fresh()->actingAs($editor)->postJson($preview['applyUrl'], ['fields' => ['guide-1|title']])
            ->assertOk()->assertJson(['workingCopies' => 0]);

        $draft = Entry::find('guide-1-sv');
        $this->assertSame('NY Packing for a hike', $draft->get('title'));
        $this->assertFalse($draft->published());
        $this->assertFalse($draft->hasWorkingCopy());
    }

    #[Test]
    public function new_localizations_are_published_only_for_people_who_may_publish(): void
    {
        config(['statamic-translation-export.publish_new_localizations' => true]);
        $this->englishGuide('guide-1');
        $this->englishGuide('guide-2', ['title' => 'Second guide']);
        $job = $this->export($this->super(), ['guide-1', 'guide-2'], ['sv']);
        $xliff = $this->translate($this->exported($job, 'sv'), fn ($text) => "SV {$text}");

        $editor = $this->editor();
        $preview = $this->upload($editor, $xliff)->assertOk()->json();
        $this->assertSame('draft', collect($preview['entries'])->firstWhere('id', 'guide-1')['saveAs']);
        $this->fresh()->actingAs($editor)->postJson($preview['applyUrl'], ['fields' => ['guide-1|title']])
            ->assertOk()->assertJson(['created' => 1, 'published' => 0]);
        $this->assertFalse(Entry::find('guide-1')->in('sv')->published());

        $publisher = $this->publisher();
        $preview = $this->upload($publisher, $xliff)->assertOk()->json();
        $this->assertSame('published', collect($preview['entries'])->firstWhere('id', 'guide-2')['saveAs']);
        $this->fresh()->actingAs($publisher)->postJson($preview['applyUrl'], ['fields' => ['guide-2|title']])
            ->assertOk()->assertJson(['created' => 1, 'published' => 1]);
        $this->assertTrue(Entry::find('guide-2')->in('sv')->published());
        $this->assertSame('SV Second guide', Entry::find('guide-2')->in('sv')->get('title'));
    }
}
