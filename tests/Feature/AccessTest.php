<?php

namespace KareliaLabs\TranslationExport\Tests\Feature;

use KareliaLabs\TranslationExport\Jobs\Jobs;
use KareliaLabs\TranslationExport\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;

/** Who may see an export, its files and the entries in a preview. */
class AccessTest extends TestCase
{
    /** A second collection, with one English entry. */
    private function collection(string $handle, string $id, string $title): void
    {
        Collection::make($handle)->title(ucfirst($handle))->routes("/{$handle}/{slug}")->sites(['en', 'sv'])->save();
        Blueprint::make('page')->setNamespace("collections.{$handle}")->setContents(['tabs' => ['main' => ['sections' => [['fields' => [
            ['handle' => 'title', 'field' => ['type' => 'text', 'localizable' => true]],
        ]]]]]])->save();
        Entry::make()->collection($handle)->locale('en')->id($id)->slug($id)->published(true)->data(['title' => $title])->save();
    }

    private function rows($user)
    {
        return collect($this->fresh()->actingAs($user)->getJson($this->cp('jobs'))->assertOk()->json('jobs'))->keyBy('id');
    }

    private function download($user, string $job)
    {
        return $this->fresh()->actingAs($user)->get($this->cp("jobs/{$job}/files/".Jobs::find($job)->files()['sv']));
    }

    private function previewed($user, string $xliff, string $id): array
    {
        return collect($this->upload($user, $xliff)->assertOk()->json('entries'))->firstWhere('id', $id);
    }

    private function assertHidden(array $entry): void
    {
        $this->assertSame('You may not view this entry.', $entry['problem']);
        foreach (['title', 'collection', 'exists', 'target', 'saveAs', 'editUrl'] as $key) {
            $this->assertNull($entry[$key], "No {$key} is shown.");
        }
        $this->assertSame([], $entry['fields']);
        $this->assertFalse($entry['allowed']);
    }

    #[Test]
    public function an_entry_deleted_after_the_export_still_needs_view_on_its_collection(): void
    {
        $this->englishGuide();
        $this->collection('secrets', 'secret-1', 'TOP SECRET PLAN');
        $job = $this->export($this->super(), ['guide-1', 'secret-1']);
        $xliff = $this->exported($job, 'sv');
        $editor = $this->editor();

        Entry::find('secret-1')->delete();

        $this->download($editor, $job)->assertRedirect();
        $this->fresh()->actingAs($editor)->getJson($this->cp("jobs/{$job}/files/".Jobs::find($job)->files()['sv']))->assertForbidden();
        $this->fresh()->actingAs($editor)->deleteJson($this->cp("jobs/{$job}"))->assertForbidden();
        $this->assertNotNull(Jobs::find($job));
        $this->assertFalse($this->rows($editor)->has($job));
        $this->assertHidden($this->previewed($editor, $xliff, 'secret-1'));

        // Someone who may view the collection sees that the entry was deleted.
        $this->role('keeper', ['use translation export', 'access en site', 'access sv site', 'view guides entries', 'view secrets entries']);
        $keeper = $this->user('keeper@example.com', ['keeper']);
        $this->download($keeper, $job)->assertOk();
        $this->assertTrue($this->rows($keeper)->has($job));
        $secret = $this->previewed($keeper, $xliff, 'secret-1');
        $this->assertSame('TOP SECRET PLAN', $secret['title']);
        $this->assertFalse($secret['exists']);
        $this->assertStringContainsString('deleted', $secret['problem']);
    }

    #[Test]
    public function an_entry_whose_collection_is_gone_is_denied_to_everyone_but_super_users(): void
    {
        $this->englishGuide();
        $this->collection('notes', 'note-1', 'A note');
        $this->role('writer', ['use translation export', 'access en site', 'access sv site', 'view guides entries', 'edit guides entries', 'view notes entries', 'edit notes entries']);
        $writer = $this->user('writer@example.com', ['writer']);
        $job = $this->export($writer, ['guide-1', 'note-1']);
        $xliff = $this->exported($job, 'sv');
        $this->download($writer, $job)->assertOk();

        Entry::find('note-1')->delete();
        Collection::find('notes')->delete();

        $this->download($writer, $job)->assertRedirect();
        $this->fresh()->actingAs($writer)->deleteJson($this->cp("jobs/{$job}"))->assertForbidden();
        $this->assertFalse($this->rows($writer)->has($job));
        $this->assertHidden($this->previewed($writer, $xliff, 'note-1'));

        $this->download($this->super(), $job)->assertOk();
        $this->fresh()->actingAs($this->super())->deleteJson($this->cp("jobs/{$job}"))->assertOk();
        $this->assertNull(Jobs::find($job));
    }

    #[Test]
    public function the_preview_shows_nothing_about_entries_the_person_may_not_view_and_does_not_import_them(): void
    {
        $this->englishGuide();
        $this->collection('secrets', 'secret-1', 'TOP SECRET PLAN');
        $job = $this->export($this->super(), ['guide-1', 'secret-1']);
        $xliff = $this->translate($this->exported($job, 'sv'), fn ($text) => "SV {$text}");
        Entry::find('secret-1')->set('title', 'RENAMED SECRET')->save();

        $this->role('swedish', ['use translation export', 'access sv site']);
        $swedish = $this->user('swedish@example.com', ['swedish']);
        $before = $this->contentFiles();

        $response = $this->upload($swedish, $xliff)->assertOk();
        foreach ($response->json('entries') as $entry) {
            $this->assertHidden($entry);
        }
        $this->assertSame(2, $response->json('totals.blocked'));
        foreach (['SECRET', 'Packing for a hike', '/cp/collections'] as $text) {
            $this->assertStringNotContainsString($text, $response->getContent());
        }

        $this->fresh()->actingAs($swedish)->postJson($response->json('applyUrl'), ['fields' => ['secret-1|title']])->assertForbidden();
        $this->fresh()->actingAs($swedish)->postJson($response->json('applyUrl'), ['fields' => ['guide-1|title']])->assertForbidden();
        $this->assertSame($before, $this->contentFiles());
    }

    #[Test]
    public function someone_who_may_view_only_the_target_site_does_not_see_the_source_as_it_is_now(): void
    {
        $this->englishGuide();
        $this->englishGuide('guide-2', ['title' => 'Second guide']);
        $this->localization('guide-2', 'sv', 'guide-2-sv', ['title' => 'Andra guiden']);
        $job = $this->export($this->super(), ['guide-1', 'guide-2']);
        $xliff = $this->translate($this->exported($job, 'sv'), fn ($text) => "SV {$text}");
        Entry::find('guide-1')->set('title', 'RENAMED SOURCE')->save();

        $this->role('swedish', ['use translation export', 'access sv site', 'view guides entries', 'edit guides entries']);
        $swedish = $this->user('swedish@example.com', ['swedish']);
        $this->assertFalse($swedish->can('view', Entry::find('guide-1')));

        $response = $this->upload($swedish, $xliff)->assertOk();
        $this->assertSame('Packing for a hike', collect($response->json('entries'))->firstWhere('id', 'guide-1')['title'], 'A new localization: the title in the file.');
        $this->assertSame('Andra guiden', collect($response->json('entries'))->firstWhere('id', 'guide-2')['title'], 'The Swedish entry\'s own title.');
        $this->assertStringNotContainsString('RENAMED', $response->getContent());
    }

    #[Test]
    public function the_list_shows_names_and_only_super_users_see_email_addresses(): void
    {
        $this->englishGuide();
        $editor = $this->editor();
        $editor->set('name', 'Edith Editor')->save();
        $own = $this->export($editor, ['guide-1']);
        $this->import($editor, $this->translate($this->exported($own, 'sv'), fn ($text) => "SV {$text}"))->assertOk();
        $other = $this->export($this->super(), ['guide-1']);

        $rows = $this->rows($editor);
        $this->assertSame('Edith Editor', $rows[$own]['user']);
        $this->assertSame('Edith Editor', $rows[$own]['imports'][0]['user']);
        $this->assertSame('A user without a name', $rows[$other]['user']);
        $this->assertStringNotContainsString('@example.com', json_encode($rows->all()));

        $rows = $this->rows($this->super());
        $this->assertSame('Edith Editor (editor@example.com)', $rows[$own]['user']);
        $this->assertSame('Edith Editor (editor@example.com)', $rows[$own]['imports'][0]['user']);
        $this->assertSame('super@example.com', $rows[$other]['user']);
    }

    #[Test]
    public function only_the_person_who_made_an_export_and_super_users_may_delete_it(): void
    {
        $this->englishGuide();
        $editor = $this->editor();
        $colleague = $this->user('colleague@example.com', ['translator']);
        $job = $this->export($editor, ['guide-1']);

        $row = $this->rows($colleague)[$job];
        $this->assertFalse($row['canDelete']);
        $this->assertNotNull($row['files'][0]['url']);
        $this->download($colleague, $job)->assertOk();
        $this->fresh()->actingAs($colleague)->deleteJson($this->cp("jobs/{$job}"))->assertForbidden();
        $this->assertNotNull(Jobs::find($job));

        $this->assertTrue($this->rows($editor)[$job]['canDelete']);
        $this->fresh()->actingAs($editor)->deleteJson($this->cp("jobs/{$job}"))->assertOk();
        $this->assertNull(Jobs::find($job));

        $another = $this->export($editor, ['guide-1']);
        $this->assertTrue($this->rows($this->super())[$another]['canDelete']);
        $this->fresh()->actingAs($this->super())->deleteJson($this->cp("jobs/{$another}"))->assertOk();
        $this->assertNull(Jobs::find($another));
    }
}
