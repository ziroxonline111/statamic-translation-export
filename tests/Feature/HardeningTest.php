<?php

namespace KareliaLabs\TranslationExport\Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use KareliaLabs\TranslationExport\Import\AddedMarkup;
use KareliaLabs\TranslationExport\Jobs\Jobs;
use KareliaLabs\TranslationExport\Segments\Inline;
use KareliaLabs\TranslationExport\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\Entry;

/** Files made to do harm: too many tags, formulas, markup, other encodings. */
class HardeningTest extends TestCase
{
    /** Puts a raw <target> (inner markup) into one trans-unit of an exported XLIFF file. */
    private function withTarget(string $xliff, string $unit, string $payload): string
    {
        $pattern = '#(<trans-unit id="'.preg_quote($unit, '#').'"[^>]*>.*?</source>)(\s*<target[^>]*>.*?</target>)?#s';
        $out = preg_replace_callback($pattern, fn ($m) => $m[1].'<target>'.$payload.'</target>', $xliff, 1, $count);
        $this->assertSame(1, $count, "No unit {$unit}");

        return $out;
    }

    /** Sets the target cell of one row of an exported CSV file. */
    private function withCsvTarget(string $csv, string $unit, string $target): string
    {
        $in = fopen('php://temp', 'r+');
        fwrite($in, substr($csv, 3));
        rewind($in);
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        while (($row = fgetcsv($in, null, ',', '"', '')) !== false) {
            if ($row[0] === $unit) {
                $row[4] = $target;
            }
            fputcsv($out, $row, ',', '"', '', "\r\n");
        }
        rewind($out);

        return stream_get_contents($out);
    }

    private function refused(string $contents, string $message, string $name = 'translated.xlf'): void
    {
        $before = $this->contentFiles();

        $response = $this->upload($this->super(), $contents, $name);

        $response->assertStatus(422);
        $this->assertStringContainsString($message, $response->json('errors.file.0'));
        $this->assertSame($before, $this->contentFiles(), 'Nothing is saved.');
    }

    private function milliseconds(callable $run): float
    {
        $start = hrtime(true);
        $run();

        return (hrtime(true) - $start) / 1e6;
    }

    /**
     * Splits a CSV file the way a spreadsheet app with semicolons or tabs as
     * separators does when it treats every double quote as switching quoted
     * text on or off: a separator or line break inside quotes stays in its cell.
     * An app that honours quotes only at the start of a cell, as PHP's
     * str_getcsv does, can still split inside a cell. See the README.
     */
    private function spreadsheetCells(string $csv, string $separator): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);
        $cells = [];
        $cell = '';
        $quoted = false;

        for ($i = 0, $length = strlen($csv); $i < $length; $i++) {
            $char = $csv[$i];

            if ($char === '"') {
                $quoted = ! $quoted;
            } elseif (! $quoted && ($char === $separator || $char === "\n")) {
                $cells[] = $cell;
                $cell = '';

                continue;
            } elseif (! $quoted && $char === "\r" && ($csv[$i + 1] ?? '') === "\n") {
                continue;
            }

            $cell .= $char;
        }

        if ($cell !== '') {
            $cells[] = $cell;
        }

        return $cells;
    }

    /** The text of a cell as the app shows it: quotes switch quoting on and off, two quotes in quotes are one. */
    private function shown(string $cell): string
    {
        $text = '';
        $quoted = false;

        for ($i = 0, $length = strlen($cell); $i < $length; $i++) {
            if ($cell[$i] !== '"') {
                $text .= $cell[$i];
            } elseif ($quoted && ($cell[$i + 1] ?? '') === '"') {
                $text .= '"';
                $i++;
            } else {
                $quoted = ! $quoted;
            }
        }

        return $text;
    }

    #[Test]
    public function inline_tags_with_unknown_numbers_or_opened_twice_are_ignored(): void
    {
        $codes = ['1' => ['m', ['type' => 'bold']], '2' => ['n', ['type' => 'hardBreak']]];
        $problems = [];

        $nodes = Inline::nodes([
            ['o', '1'], ['o', '1'], ['t', 'a'], ['c', '1'], ['t', 'b'], ['c', '1'], ['t', 'c'],
            ['o', '9'], ['t', 'd'], ['c', '9'], ['c', '1'], ['x', '2'], ['x', '7'], ['o', '2'], ['t', 'e'],
        ], $codes, $problems);

        $this->assertSame([
            ['type' => 'text', 'marks' => [['type' => 'bold']], 'text' => 'ab'],
            ['type' => 'text', 'text' => 'cd'],
            ['type' => 'hardBreak'],
            ['type' => 'text', 'text' => 'e'],
        ], $nodes);
        $this->assertSame([['unknown', '9'], ['unknown', '7'], ['unknown', '2']], $problems);
    }

    #[Test]
    public function building_text_from_twenty_thousand_open_tags_is_fast(): void
    {
        $tokens = [];
        for ($i = 0; $i < 20000; $i++) {
            $tokens[] = ['o', '1'];
            $tokens[] = ['t', 'a'];
        }

        $ms = $this->milliseconds(function () use ($tokens, &$nodes) {
            $nodes = Inline::nodes($tokens, ['1' => ['m', ['type' => 'bold']]]);
        });

        $this->assertLessThan(1000, $ms);
        $this->assertSame([['type' => 'text', 'marks' => [['type' => 'bold']], 'text' => str_repeat('a', 20000)]], $nodes);
    }

    #[Test]
    public function a_segment_with_twenty_thousand_tags_is_refused_quickly(): void
    {
        $this->englishGuide();
        $xliff = $this->exported($this->export($this->super(), ['guide-1']), 'sv');
        $csv = $this->exported($this->export($this->super(), ['guide-1'], ['sv'], 'csv'), 'sv');
        $tags = str_repeat('<bx id="1"/>a', 20000);

        // 14.6 seconds before the limit.
        $this->assertLessThan(3000, $this->milliseconds(fn () => $this->refused($this->withTarget($xliff, 'guide-1/body/1', $tags), 'has 20,000 inline tags, and one text may have at most 2,000')));
        $this->assertLessThan(3000, $this->milliseconds(fn () => $this->refused($this->withCsvTarget($csv, 'guide-1/body/1', $tags), 'has 20,000 inline tags', 'translated.csv')));
    }

    #[Test]
    public function unpaired_open_tags_up_to_the_limit_are_read_quickly(): void
    {
        $this->englishGuide();
        $job = $this->export($this->super(), ['guide-1']);
        $xliff = $this->withTarget($this->exported($job, 'sv'), 'guide-1/body/1', str_repeat('<bx id="1"/>', 1999).'Din väska');

        $ms = $this->milliseconds(fn () => $this->upload($this->super(), $xliff)->assertOk());

        $this->assertLessThan(3000, $ms);
    }

    #[Test]
    public function no_csv_cell_starts_a_formula_when_a_spreadsheet_splits_rows_on_semicolons_or_tabs(): void
    {
        $this->englishGuide('guide-csv', [
            'title' => 'x;=1+1;y',
            'intro' => "a\t=2+2\nline two;@SUM(A1)\r\n-3",
            'tips' => "+1;-1\n",
            'seo' => ['meta_title' => '=HYPERLINK("http://example.com";"x")', 'meta_description' => "@cmd;\t-2"],
        ]);
        $this->localization('guide-csv', 'sv', 'guide-csv-sv', ['title' => "-1;\t+2"]);
        $csv = $this->exported($this->export($this->super(), ['guide-csv'], ['sv'], 'csv'), 'sv');

        // The way the file was written before every cell was quoted gives a formula cell.
        $this->assertContains('=1+1', $this->spreadsheetCells("guide-csv/title,x;=1+1;y,Title\r\n", ';'));

        $rows = substr_count($csv, "\"\r\n");
        $this->assertGreaterThan(10, $rows);

        foreach ([';', "\t"] as $separator) {
            $cells = $this->spreadsheetCells($csv, $separator);
            $this->assertCount($rows, $cells, 'One cell a row: every separator is inside quotes.');

            foreach ($cells as $cell) {
                foreach ([$cell, $this->shown($cell)] as $text) {
                    $this->assertFalse($text !== '' && str_contains("=+-@\t\r", $text[0]), 'A cell starts a formula: '.json_encode($text));
                }
            }
        }
    }

    #[Test]
    public function added_html_and_script_links_are_found(): void
    {
        $this->assertTrue(AddedMarkup::adds('See the map', 'Se <a href="/karta">kartan</a>'));
        $this->assertTrue(AddedMarkup::adds('See <a href="/map">the map</a>', 'Se <a href="/karta" onclick="go()">kartan</a>'));
        $this->assertTrue(AddedMarkup::adds('Hello', 'Hej <script>alert(1)</script>'));
        $this->assertTrue(AddedMarkup::adds('Hello', 'Hej <!-- x -->'));
        $this->assertTrue(AddedMarkup::adds('Link', '[x](JaVaScRiPt:alert(1))'));
        $this->assertTrue(AddedMarkup::adds('Link', '[x](java&#x09;script:alert(1))'));
        $this->assertTrue(AddedMarkup::adds('Link', '[x](vbscript:msgbox)'));
        $this->assertTrue(AddedMarkup::adds('Image', '![x](data:text/html;base64,PHNjcmlwdD4=)'));

        $this->assertFalse(AddedMarkup::adds('See <a href="/map">the map</a>', 'Se <a href="/karta">kartan</a>'));
        $this->assertFalse(AddedMarkup::adds('Use <b>this</b>', '<b>Använd</b> detta'));
        $this->assertFalse(AddedMarkup::adds('5 < 6 and 7 > 3', '5 < 6 och 7 > 3'));
        $this->assertFalse(AddedMarkup::adds('Write javascript: here', 'Skriv javascript: här'));
        $this->assertFalse(AddedMarkup::adds('Metadata: none', 'Metadata: inga'));
        $this->assertFalse(AddedMarkup::adds('Plain text', 'Vanlig text'));
    }

    #[Test]
    public function a_translation_that_adds_html_or_a_script_link_is_flagged_and_not_ticked(): void
    {
        $this->englishGuide('guide-1', ['title' => 'Use <b>this</b> tent']);
        $job = $this->export($this->super(), ['guide-1']);
        $xliff = $this->exported($job, 'sv');
        $xliff = $this->withTarget($xliff, 'guide-1/title', 'Använd &lt;b&gt;detta&lt;/b&gt; tält');
        $xliff = $this->withTarget($xliff, 'guide-1/intro', 'Hej &lt;script&gt;alert(1)&lt;/script&gt;');
        $xliff = $this->withTarget($xliff, 'guide-1/tips', '- [Karta](javascript:alert(1))');
        $xliff = $this->withTarget($xliff, 'guide-1/seo/meta_title', 'Packning');

        $preview = $this->upload($this->super(), $xliff)->assertOk()->json();
        $fields = collect($preview['entries'][0]['fields'])->keyBy('handle');
        $warning = 'The translation adds HTML or a link the source text does not have.';

        foreach (['intro', 'tips'] as $handle) {
            $this->assertTrue($fields[$handle]['flagged'], $handle);
            $this->assertTrue($fields[$handle]['selectable'], $handle);
            $this->assertFalse($fields[$handle]['selected'], $handle);
            $this->assertContains($warning, $fields[$handle]['segments'][0]['problems'], $handle);
        }
        foreach (['title', 'seo'] as $handle) {
            $this->assertFalse($fields[$handle]['flagged'], $handle);
            $this->assertTrue($fields[$handle]['selected'], $handle);
        }
        $this->assertSame(2, $preview['totals']['flagged']);

        $this->import($this->super(), $xliff)->assertOk();
        $this->assertNull(Entry::find('guide-1')->in('sv')->get('intro'), 'Not imported unless ticked.');

        $this->import($this->super(), $xliff, ['guide-1|intro'])->assertOk();
        $this->assertSame('Hej <script>alert(1)</script>', Entry::find('guide-1')->in('sv')->get('intro'), 'Imported when ticked.');
    }

    #[Test]
    public function bard_keeps_only_the_formatting_of_the_export(): void
    {
        $this->englishGuide();
        $xliff = $this->exported($this->export($this->super(), ['guide-1']), 'sv');
        $xliff = $this->withTarget($xliff, 'guide-1/body/0', '<g id="1" ctype="link">forged link</g><x id="7"/>');
        $xliff = $this->withTarget($xliff, 'guide-1/body/1', '<g id="99" ctype="link">x</g> <bx id="3"/>y<ex id="3"/> <g id="1">bold</g>');

        $this->import($this->super(), $xliff, ['guide-1|body'])->assertOk();

        $body = Entry::find('guide-1')->in('sv')->get('body');
        $this->assertStringNotContainsString('"type":"link"', json_encode([$body[0], $body[1]]));
        $this->assertSame([['type' => 'text', 'text' => 'forged link']], $body[0]['content']);
        $this->assertSame([['type' => 'text', 'text' => 'x y '], ['type' => 'text', 'marks' => [['type' => 'bold']], 'text' => 'bold']], $body[1]['content']);
    }

    #[Test]
    public function an_import_writes_only_fields_of_the_export(): void
    {
        $this->englishGuide();
        $this->localization('guide-1', 'sv', 'guide-1-sv', ['title' => 'Packa']);
        $job = $this->export($this->super(), ['guide-1']);

        $extra = '';
        foreach (['guide-1/internal_note', 'guide-1/price', 'guide-1/slug', 'guide-1/published', 'guide-1/sections/#row-gear/weight', 'guide-1/body/4/attrs/values/type', 'guide-2/title', 'guide-1-sv/title', 'guide-1/../guide-2/title'] as $id) {
            $extra .= '<trans-unit id="'.$id.'"><source>x</source><target>PWNED</target></trans-unit>';
        }
        $xliff = $this->withTarget(str_replace('</body>', $extra.'</body>', $this->exported($job, 'sv')), 'guide-1/title', 'Ny titel');
        $before = $this->contentFiles();

        $preview = $this->upload($this->super(), $xliff)->assertOk()->json();
        $this->assertSame(9, $preview['unknown']);

        $this->fresh()->actingAs($this->super())->postJson($preview['applyUrl'], ['fields' => ['guide-1|title', 'guide-1|internal_note']])
            ->assertStatus(422)->assertJsonPath('errors.fields.0', 'A chosen field is not part of this file.');
        $this->assertSame($before, $this->contentFiles());

        $this->fresh()->actingAs($this->super())->postJson($preview['applyUrl'], ['fields' => ['guide-1|title']])->assertOk();

        $after = $this->contentFiles();
        $this->assertSame(['guides/sv/guide-1-sv.md'], array_keys(array_diff_assoc($after, $before)));
        $added = array_diff(explode("\n", $after['guides/sv/guide-1-sv.md']), explode("\n", $before['guides/sv/guide-1-sv.md']));
        foreach ($added as $line) {
            $this->assertMatchesRegularExpression('/^(title|updated_by|updated_at):/', $line);
        }
        $this->assertStringNotContainsString('PWNED', implode('', $after));
    }

    #[Test]
    public function two_imports_in_the_same_second_keep_both_files(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-19 10:00:00'));

        try {
            $this->englishGuide();
            $job = $this->export($this->super(), ['guide-1']);
            $xliff = $this->translate($this->exported($job, 'sv'), fn ($text) => "SV {$text}");

            $this->import($this->super(), $xliff)->assertOk();
            $this->import($this->super(), $xliff, [])->assertOk();

            $files = collect(File::files(Jobs::path($job, 'imports')))->map->getFilename()->sort()->values()->all();
            $this->assertCount(2, $files);
            foreach ($files as $name) {
                $this->assertMatchesRegularExpression('/^2026-12-19-100000-sv-[0-9a-f]{8}\.xlf$/', $name);
            }
            $this->assertSame($files, collect(Jobs::find($job)->get('imports'))->pluck('file')->sort()->values()->all());
        } finally {
            Carbon::setTestNow();
        }
    }

    #[Test]
    public function an_upload_whose_preview_fails_is_not_kept(): void
    {
        $this->englishGuide();
        $job = $this->export($this->super(), ['guide-1']);
        $xliff = $this->exported($job, 'sv');

        $record = json_decode(File::get(Jobs::path($job, 'job.json')), true);
        $record['entries']['guide-1']['fields'] = 'broken';
        File::put(Jobs::path($job, 'job.json'), json_encode($record));

        $this->upload($this->super(), $xliff)->assertStatus(500);

        $this->assertSame([], File::glob(Jobs::path($job, 'pending').'/*'));
    }

    #[Test]
    public function xml_in_utf16_without_a_byte_order_mark_is_checked_as_utf8(): void
    {
        $this->englishGuide();
        $xliff = $this->withTarget($this->exported($this->export($this->super(), ['guide-1']), 'sv'), 'guide-1/title', '&ext;&int;');
        $declared = preg_replace('/^<\?xml[^>]*\?>\s*/', '', $xliff);
        $doctype = '<!DOCTYPE xliff [<!ENTITY ext SYSTEM "file:///etc/hostname"><!ENTITY int "INT">]>';

        $loaded = [];
        libxml_set_external_entity_loader(function ($public, $system) use (&$loaded) {
            $loaded[] = $system;

            return null;
        });

        try {
            foreach (['UTF-16LE', 'UTF-16BE'] as $encoding) {
                $this->refused(mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?>'.$doctype.$declared, $encoding, 'UTF-8'), 'declares a document type or entities');
                $this->refused(mb_convert_encoding($doctype.$declared, $encoding, 'UTF-8'), 'declares a document type or entities');
            }
        } finally {
            libxml_set_external_entity_loader(null);
        }

        $this->assertSame([], $loaded, 'No entity is ever read.');
    }

    #[Test]
    public function xml_that_declares_an_encoding_other_than_utf8_or_utf16_is_refused(): void
    {
        $this->englishGuide();
        $xliff = $this->exported($this->export($this->super(), ['guide-1']), 'sv');
        $body = preg_replace('/^<\?xml[^>]*\?>\s*/', '', $xliff);

        $this->refused('<?xml version="1.0" encoding="UTF-7"?><+ACE-DOCTYPE xliff +AFs-+ADw-+ACE-ENTITY a "b"+AD4-+AF0-+AD4-'.$body, 'says its text is in UTF-7');
        $this->refused('<?xml version="1.0" encoding="ISO-8859-1"?>'.$body, 'says its text is in ISO-8859-1');
        $this->refused("<?xml version='1.0' encoding='utf-32'?>".$body, 'says its text is in utf-32');
    }

    #[Test]
    public function xliff_in_utf16_is_imported(): void
    {
        $this->englishGuide();
        $job = $this->export($this->super(), ['guide-1']);
        $xliff = $this->translate($this->exported($job, 'sv'), fn ($text) => "SV {$text}", fn ($id) => $id === 'guide-1/title');
        $declared = '<?xml version="1.0" encoding="UTF-16"?>'.preg_replace('/^<\?xml[^>]*\?>\s*/', '', $xliff);

        $this->import($this->super(), "\xFF\xFE".mb_convert_encoding($declared, 'UTF-16LE', 'UTF-8'))->assertOk()->assertJson(['fields' => 1]);
        $this->assertSame('SV Packing for a hike', Entry::find('guide-1')->in('sv')->get('title'));

        $this->upload($this->super(), mb_convert_encoding($declared, 'UTF-16BE', 'UTF-8'))->assertOk();
    }

    #[Test]
    public function entity_expansion_in_utf16_without_a_byte_order_mark_is_refused(): void
    {
        $entities = '<!ENTITY a0 "lollollollollollollollollollol">';
        for ($i = 1; $i <= 10; $i++) {
            $entities .= '<!ENTITY a'.$i.' "'.str_repeat('&a'.($i - 1).';', 10).'">';
        }
        $xml = '<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE xliff ['.$entities.']><xliff version="1.2" xmlns="urn:oasis:names:tc:xliff:document:1.2"><file original="&a10;" source-language="en" target-language="sv"><body><trans-unit id="x"><source>&a10;</source><target>&a10;</target></trans-unit></body></file></xliff>';

        $ms = $this->milliseconds(fn () => $this->refused(mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8'), 'declares a document type or entities'));

        $this->assertLessThan(3000, $ms);
    }
}
