<?php

namespace KareliaLabs\TranslationExport\Tests\Feature;

use KareliaLabs\TranslationExport\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\Entry;

class CsvTest extends TestCase
{
    /** Reads a CSV the way a spreadsheet app does (RFC 4180), changes the target column, and writes it back. */
    private function edit(string $csv, callable $target, string $delimiter = ','): string
    {
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $rows = $this->rows($csv);

        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        foreach ($rows as $i => $row) {
            if ($i > 0) {
                $row[4] = $target($row[3], $row[0]);
            }
            fputcsv($out, $row, $delimiter, '"', '', "\r\n");
        }
        rewind($out);

        return stream_get_contents($out);
    }

    private function rows(string $csv): array
    {
        $in = fopen('php://temp', 'r+');
        fwrite($in, substr($csv, 3));
        rewind($in);
        $rows = [];
        while (($row = fgetcsv($in, null, ',', '"', '')) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }

    #[Test]
    public function quotes_commas_line_breaks_and_backslashes_survive(): void
    {
        $this->englishGuide('guide-1', [
            'title' => 'Say "hi", then go',
            'intro' => "Two\nlines, a \"quote\" and a backslash \\\" here",
        ]);
        $job = $this->export($this->super(), ['guide-1'], ['de'], 'csv');
        $csv = $this->exported($job, 'de');

        $this->assertStringStartsWith("\xEF\xBB\xBF\"unit\",\"entry\",\"field\",\"source\",\"target\",\"job\"\r\n", $csv);
        $this->assertStringContainsString('"Say ""hi"", then go"', $csv);
        $this->assertStringContainsString("\"Two\nlines, a \"\"quote\"\" and a backslash \\\"\" here\"", $csv);

        $rows = collect($this->rows($csv))->keyBy(0);
        $this->assertSame('Say "hi", then go', $rows['guide-1/title'][3]);
        $this->assertSame("Two\nlines, a \"quote\" and a backslash \\\" here", $rows['guide-1/intro'][3]);

        $this->import($this->super(), $this->edit($csv, fn ($source) => $source), null, 'de.csv')->assertOk();

        $de = Entry::find('guide-1')->in('de');
        $this->assertSame('Say "hi", then go', $de->get('title'));
        $this->assertSame("Two\nlines, a \"quote\" and a backslash \\\" here", $de->get('intro'));
    }

    #[Test]
    public function cells_a_spreadsheet_would_run_as_a_formula_are_guarded(): void
    {
        $this->englishGuide('guide-1', [
            'title' => '=HYPERLINK("https://example.com")',
            'intro' => '+1 more',
            'tips' => "- first\n",
            'checklist' => [['id' => 'grid-1', 'item' => '@home', 'note' => "'quoted"]],
        ]);
        $job = $this->export($this->super(), ['guide-1'], ['de'], 'csv');
        $rows = collect($this->rows($this->exported($job, 'de')))->keyBy(0);

        $this->assertSame('\'=HYPERLINK("https://example.com")', $rows['guide-1/title'][3]);
        $this->assertSame("'+1 more", $rows['guide-1/intro'][3]);
        $this->assertSame("'- first", $rows['guide-1/tips'][3]);
        $this->assertSame("'@home", $rows['guide-1/checklist/#grid-1/item'][3]);
        $this->assertSame("''quoted", $rows['guide-1/checklist/#grid-1/note'][3]);

        // Copied as they are, the apostrophes come off again.
        $this->import($this->super(), $this->edit($this->exported($job, 'de'), fn ($source) => $source), null, 'de.csv')->assertOk();

        $de = Entry::find('guide-1')->in('de');
        $this->assertSame('=HYPERLINK("https://example.com")', $de->get('title'));
        $this->assertSame('+1 more', $de->get('intro'));
        $this->assertSame("- first\n", $de->get('tips'));
        $this->assertSame([['id' => 'grid-1', 'item' => '@home', 'note' => "'quoted"]], $de->get('checklist'));
    }

    #[Test]
    public function files_saved_with_semicolons_tabs_or_utf16_are_read(): void
    {
        $this->englishGuide();
        $job = $this->export($this->super(), ['guide-1'], ['sv', 'de'], 'csv');

        $semicolons = $this->edit($this->exported($job, 'de'), fn ($source) => mb_strtoupper($source), ';');
        $this->assertStringContainsString(';Title;"PACKING FOR A HIKE"', str_replace('"Packing for a hike";', '', $semicolons));
        $this->import($this->super(), $semicolons, null, 'de.csv')->assertOk();
        $this->assertSame('PACKING FOR A HIKE', Entry::find('guide-1')->in('de')->get('title'));

        // Spreadsheet apps save "Unicode text" as tab-separated UTF-16.
        $tabs = $this->edit($this->exported($job, 'sv'), fn ($source, $unit) => $unit === 'guide-1/title' ? 'Packa för en vandring' : '', "\t");
        $utf16 = "\xFF\xFE".mb_convert_encoding(substr($tabs, 3), 'UTF-16LE', 'UTF-8');
        $this->import($this->super(), $utf16, null, 'sv.txt.csv')->assertOk()->assertJson(['fields' => 1]);
        $this->assertSame('Packa för en vandring', Entry::find('guide-1')->in('sv')->get('title'));
    }

    #[Test]
    public function inline_tags_work_in_csv_and_plain_ampersands_and_angle_brackets_are_text(): void
    {
        $this->englishGuide();
        $job = $this->export($this->super(), ['guide-1'], ['de'], 'csv');

        $csv = $this->edit($this->exported($job, 'de'), fn ($source, $unit) => match ($unit) {
            'guide-1/body/1' => 'Dein <g id="1" ctype="bold">Zelt</g> und dein <g id="2" ctype="italic">Schlafsack</g>.',
            'guide-1/title' => 'Zelt & Schlafsack <3',
            default => '',
        });

        $this->import($this->super(), $csv, null, 'de.csv')->assertOk();

        $de = Entry::find('guide-1')->in('de');
        $this->assertSame('Zelt & Schlafsack <3', $de->get('title'));
        $this->assertSame(
            [$this->t('Dein '), $this->t('Zelt', 'bold'), $this->t(' und dein '), $this->t('Schlafsack', 'italic'), $this->t('.')],
            $de->get('body')[1]['content'],
        );
    }

    #[Test]
    public function a_csv_file_without_its_header_row_is_refused(): void
    {
        $this->englishGuide();
        $job = $this->export($this->super(), ['guide-1'], ['de'], 'csv');
        $csv = $this->exported($job, 'de');
        $withoutHeader = "\xEF\xBB\xBF".substr($csv, strpos($csv, "\r\n") + 2);

        $this->upload($this->super(), $withoutHeader, 'de.csv')->assertStatus(422)->assertJsonValidationErrors('file');
        $this->assertNull(Entry::find('guide-1')->in('de'));
    }

    #[Test]
    public function rows_from_two_exports_in_one_file_are_refused(): void
    {
        $this->englishGuide();
        $first = $this->exported($this->export($this->super(), ['guide-1'], ['de'], 'csv'), 'de');
        $second = $this->exported($this->export($this->super(), ['guide-1'], ['de'], 'csv'), 'de');
        $mixed = $first.substr($second, strpos($second, "\r\n") + 2);

        $response = $this->upload($this->super(), $mixed, 'de.csv')->assertStatus(422);
        $this->assertStringContainsString('different exports', $response->json('errors.file.0'));
    }
}
