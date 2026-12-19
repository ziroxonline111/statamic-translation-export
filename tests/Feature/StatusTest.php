<?php

namespace KareliaLabs\TranslationExport\Tests\Feature;

use KareliaLabs\TranslationExport\Jobs\Jobs;
use KareliaLabs\TranslationExport\Jobs\Status;
use KareliaLabs\TranslationExport\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\Entry;

class StatusTest extends TestCase
{
    private function jobStatus(string $job): string
    {
        return Status::of(Jobs::find($job))['status'];
    }

    private function upper(string $xliff): string
    {
        return $this->translate($xliff, fn ($text) => mb_strtoupper($text));
    }

    #[Test]
    public function a_new_export_is_sent(): void
    {
        $this->englishGuide();
        $job = $this->export($this->super(), ['guide-1'], ['sv', 'de']);

        $this->assertSame(Status::SENT, $this->jobStatus($job));
    }

    #[Test]
    public function an_export_imported_into_some_sites_is_partly_imported_and_into_all_imported(): void
    {
        $this->englishGuide();
        $this->englishGuide('guide-2', ['title' => 'Second guide']);
        $job = $this->export($this->super(), ['guide-1', 'guide-2'], ['sv', 'de']);

        $this->import($this->super(), $this->upper($this->exported($job, 'sv')))->assertOk();
        $this->assertSame(Status::PARTLY, $this->jobStatus($job));
        $this->assertSame(['sv' => ['imported' => 2, 'total' => 2], 'de' => ['imported' => 0, 'total' => 2]], Status::of(Jobs::find($job))['sites']);

        $this->import($this->super(), $this->upper($this->exported($job, 'de')))->assertOk();
        $this->assertSame(Status::IMPORTED, $this->jobStatus($job));
    }

    #[Test]
    public function an_entry_left_out_of_the_import_keeps_the_export_partly_imported(): void
    {
        $this->englishGuide();
        $this->englishGuide('guide-2', ['title' => 'Second guide']);
        $job = $this->export($this->super(), ['guide-1', 'guide-2'], ['de']);

        $this->import($this->super(), $this->upper($this->exported($job, 'de')), ['guide-1|title'])->assertOk();

        $this->assertSame(Status::PARTLY, $this->jobStatus($job));
    }

    #[Test]
    public function a_source_change_after_the_export_makes_it_outdated(): void
    {
        $this->englishGuide();
        $job = $this->export($this->super(), ['guide-1'], ['sv']);

        Entry::find('guide-1')->set('intro', 'A new intro.')->save();

        $this->assertSame(Status::OUTDATED, $this->jobStatus($job));
        $this->assertSame(1, Status::of(Jobs::find($job))['outdated']);
    }

    #[Test]
    public function a_deleted_entry_makes_it_outdated(): void
    {
        $this->englishGuide();
        $this->englishGuide('guide-2', ['title' => 'Second guide']);
        $job = $this->export($this->super(), ['guide-1', 'guide-2'], ['sv']);

        Entry::find('guide-2')->delete();

        $this->assertSame(Status::OUTDATED, $this->jobStatus($job));
        $this->assertSame(1, Status::of(Jobs::find($job))['deleted']);
    }

    #[Test]
    public function a_fully_imported_export_stays_imported_when_the_source_changes_later(): void
    {
        $this->englishGuide();
        $job = $this->export($this->super(), ['guide-1'], ['sv']);
        $this->import($this->super(), $this->upper($this->exported($job, 'sv')))->assertOk();

        Entry::find('guide-1')->set('intro', 'A new intro.')->save();

        $this->assertSame(Status::IMPORTED, $this->jobStatus($job));
    }

    #[Test]
    public function the_jobs_list_shows_the_status_and_the_people(): void
    {
        $this->englishGuide();
        $editor = $this->editor();
        $editor->set('name', 'Sample Editor')->save();
        $job = $this->export($editor, ['guide-1'], ['sv']);
        $this->import($editor, $this->upper($this->exported($job, 'sv')))->assertOk();

        $row = $this->actingAs($editor)->getJson($this->cp('jobs'))->assertOk()->json('jobs.0');

        $this->assertSame('imported', $row['status']);
        $this->assertSame('Sample Editor', $row['user']);
        $this->assertSame('English', $row['source']);
        $this->assertSame(1, $row['entries']);
        $this->assertSame(['Guides'], $row['collections']);
        $this->assertSame('Sample Editor', $row['imports'][0]['user']);
        $this->assertSame('Swedish', $row['imports'][0]['site']);
    }
}
