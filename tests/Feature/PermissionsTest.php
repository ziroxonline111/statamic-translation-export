<?php

namespace KareliaLabs\TranslationExport\Tests\Feature;

use KareliaLabs\TranslationExport\Jobs\Jobs;
use KareliaLabs\TranslationExport\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\Entry;
use Statamic\Facades\Permission;
use Statamic\Facades\Site;

class PermissionsTest extends TestCase
{
    private function upper(string $xliff): string
    {
        return $this->translate($xliff, fn ($text) => mb_strtoupper($text));
    }

    #[Test]
    public function with_one_site_every_page_opens_and_says_that_a_second_site_is_needed(): void
    {
        $multi = $this->actingAs($this->super())->get($this->cp('import'))->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/(&quot;|")multisite(&quot;|"):false/', $multi);

        Site::setSites(['en' => ['name' => 'English', 'locale' => 'en_US', 'url' => 'http://localhost/']]);

        foreach (['', 'export', 'import'] as $page) {
            $html = $this->actingAs($this->super())->get($this->cp($page))->assertOk()->getContent();
            $this->assertMatchesRegularExpression('/(&quot;|")multisite(&quot;|"):false/', $html, "The page /{$page} tells the user that multisite is off.");
        }
    }

    #[Test]
    public function the_permission_is_registered(): void
    {
        $permission = Permission::boot()->get('use translation export');

        $this->assertNotNull($permission);
        $this->assertSame('Export entries for translation and import translated files', $permission->label());
    }

    #[Test]
    public function every_page_and_action_needs_the_addon_permission(): void
    {
        $this->englishGuide();
        $job = $this->export($this->super(), ['guide-1'], ['sv']);
        $preview = $this->upload($this->super(), $this->upper($this->exported($job, 'sv')))->assertOk()->json();
        $file = Jobs::find($job)->files()['sv'];

        $this->role('writer', ['access en site', 'access sv site', 'access de site', 'view guides entries', 'edit guides entries']);
        $writer = $this->user('writer@example.com', ['writer']);

        // Pages answer like the rest of the Control Panel: back to the dashboard with an error.
        $this->actingAs($writer)->get($this->cp(''))->assertRedirect(cp_route('index'))->assertSessionHas('error');
        $this->actingAs($writer)->get($this->cp('export'))->assertRedirect(cp_route('index'));
        $this->actingAs($writer)->get($this->cp('import'))->assertRedirect(cp_route('index'));
        $this->actingAs($writer)->get($this->cp("jobs/{$job}/files/{$file}"))->assertRedirect(cp_route('index'));

        // Requests from the pages get a 403.
        $this->actingAs($writer);
        $this->getJson($this->cp(''))->assertForbidden();
        $this->getJson($this->cp('jobs'))->assertForbidden();
        $this->getJson($this->cp('export'))->assertForbidden();
        $this->getJson($this->cp('export/entries?collection=guides&site=en'))->assertForbidden();
        $this->postJson($this->cp('export'), ['source' => 'en', 'targets' => ['sv'], 'format' => 'xliff', 'entries' => ['guide-1']])->assertForbidden();
        $this->getJson($this->cp('import'))->assertForbidden();
        $this->upload($writer, $this->exported($job, 'sv'))->assertForbidden();
        $this->postJson($preview['applyUrl'], ['fields' => ['guide-1|title']])->assertForbidden();
        $this->getJson($this->cp("jobs/{$job}/files/{$file}"))->assertForbidden();
        $this->deleteJson($this->cp("jobs/{$job}"))->assertForbidden();

        $this->assertNotNull(Jobs::find($job));
        $this->assertNull(Entry::find('guide-1')->in('sv'));
    }

    #[Test]
    public function the_pages_open_with_the_permission(): void
    {
        $editor = $this->editor();

        $this->actingAs($editor)->get($this->cp(''))->assertOk();
        $this->actingAs($editor)->get($this->cp('export'))->assertOk();
        $this->actingAs($editor)->get($this->cp('import'))->assertOk();
    }

    #[Test]
    public function exporting_needs_access_to_the_source_and_every_target_site(): void
    {
        $this->englishGuide();
        $editor = $this->editor();

        $this->actingAs($editor)->postJson($this->cp('export'), ['source' => 'en', 'targets' => ['sv', 'de'], 'format' => 'xliff', 'entries' => ['guide-1']])
            ->assertForbidden();
        $this->actingAs($editor)->postJson($this->cp('export'), ['source' => 'de', 'targets' => ['sv'], 'format' => 'xliff', 'entries' => ['guide-1']])
            ->assertForbidden();
        $this->actingAs($editor)->getJson($this->cp('export/entries?collection=guides&site=de'))->assertForbidden();
        $this->assertSame([], Jobs::all()->all());

        $this->actingAs($editor)->postJson($this->cp('export'), ['source' => 'en', 'targets' => ['sv'], 'format' => 'xliff', 'entries' => ['guide-1']])
            ->assertOk();
    }

    #[Test]
    public function exporting_needs_permission_to_view_the_entries(): void
    {
        $this->englishGuide();
        $this->role('outsider', ['use translation export', 'access en site', 'access sv site']);
        $outsider = $this->user('outsider@example.com', ['outsider']);

        $this->actingAs($outsider)->postJson($this->cp('export'), ['source' => 'en', 'targets' => ['sv'], 'format' => 'xliff', 'entries' => ['guide-1']])
            ->assertForbidden();
        $this->actingAs($outsider)->getJson($this->cp('export/entries?collection=guides&site=en'))->assertForbidden();
        $this->assertSame([], Jobs::all()->all());
    }

    #[Test]
    public function importing_into_a_site_the_person_cannot_access_is_refused(): void
    {
        $this->englishGuide();
        $job = $this->export($this->super(), ['guide-1'], ['de']);
        $before = $this->contentFiles();

        $response = $this->upload($this->editor(), $this->upper($this->exported($job, 'de')));

        $response->assertForbidden();
        $this->assertStringContainsString('you do not have access to that site', $response->json('message'));
        $this->assertSame($before, $this->contentFiles());
    }

    #[Test]
    public function importing_needs_permission_to_edit_the_entry_in_the_target_site(): void
    {
        $this->englishGuide();
        $this->localization('guide-1', 'sv', 'guide-1-sv', ['title' => 'Packa lätt']);
        $job = $this->export($this->super(), ['guide-1'], ['sv']);
        $before = $this->contentFiles();

        $this->role('reader', ['use translation export', 'access en site', 'access sv site', 'view guides entries']);
        $reader = $this->user('reader@example.com', ['reader']);

        $preview = $this->upload($reader, $this->upper($this->exported($job, 'sv')))->assertOk()->json();
        $entry = $preview['entries'][0];

        $this->assertFalse($entry['allowed']);
        $this->assertStringContainsString('You do not have permission to edit this entry in Swedish', $entry['problem']);
        $this->assertFalse(collect($entry['fields'])->contains('selectable', true));
        $this->assertNull($entry['fields'][0]['segments'][0]['current'], 'The current Swedish text is not shown.');

        $this->fresh()->actingAs($reader)->postJson($preview['applyUrl'], ['fields' => ['guide-1|title']])->assertForbidden();
        $this->assertSame($before, $this->contentFiles());
    }

    #[Test]
    public function an_editor_may_import_into_a_site_they_can_edit(): void
    {
        $this->englishGuide();
        $editor = $this->editor();
        $job = $this->export($editor, ['guide-1'], ['sv']);

        $this->import($editor, $this->upper($this->exported($job, 'sv')))->assertOk()->assertJson(['created' => 1]);

        $this->assertSame('PACKING FOR A HIKE', Entry::find('guide-1')->in('sv')->get('title'));
        $this->assertSame('editor@example.com', Entry::find('guide-1')->in('sv')->lastModifiedBy()->email());
    }

    #[Test]
    public function files_and_deleting_need_access_to_everything_in_the_export(): void
    {
        $this->englishGuide();
        $editor = $this->editor();
        $german = Jobs::find($this->export($this->super(), ['guide-1'], ['sv', 'de']));
        $swedish = Jobs::find($this->export($editor, ['guide-1'], ['sv']));

        $this->actingAs($editor)->getJson($this->cp("jobs/{$german->id()}/files/{$german->files()['sv']}"))->assertForbidden();
        $this->actingAs($editor)->get($this->cp("jobs/{$german->id()}/files/{$german->files()['sv']}"))->assertRedirect(cp_route('index'));
        $this->actingAs($editor)->deleteJson($this->cp("jobs/{$german->id()}"))->assertForbidden();
        $this->assertNotNull(Jobs::find($german->id()));

        $rows = collect($this->actingAs($editor)->getJson($this->cp('jobs'))->json('jobs'))->keyBy('id');
        $this->assertFalse($rows->has($german->id()), 'An export the editor may not open is not listed.');
        $this->assertNotNull($rows[$swedish->id()]['files'][0]['url']);
        $this->assertTrue($rows[$swedish->id()]['canDelete']);

        $this->actingAs($editor)->get($this->cp("jobs/{$swedish->id()}/files/{$swedish->files()['sv']}"))->assertOk();
        $this->actingAs($editor)->deleteJson($this->cp("jobs/{$swedish->id()}"))->assertOk();
        $this->assertNull(Jobs::find($swedish->id()));
    }
}
