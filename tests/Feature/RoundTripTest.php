<?php

namespace KareliaLabs\TranslationExport\Tests\Feature;

use KareliaLabs\TranslationExport\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\Entry;

/**
 * Importing a file exactly as it was exported must not change a single byte of
 * content, and a "translation" that copies the source text must reproduce the
 * source fields exactly.
 */
class RoundTripTest extends TestCase
{
    /** Content that is easy to get wrong: whitespace, line endings, markup characters, numbers, every kind of Bard node. */
    private function awkwardGuide(): void
    {
        $this->englishGuide('guide-1', [
            'title' => '  Spaces & <tags> "quoted" \'single\' 🏔️  ',
            'intro' => "Line one\r\nLine two & more\r\n",
            'body' => [
                ['type' => 'paragraph', 'attrs' => ['textAlign' => 'center'], 'content' => [$this->t('Bold and italic', 'bold', 'italic'), $this->t(' plain '), $this->t('struck', 'strike'), $this->t('x', 'superscript'), $this->t('code()', 'code')]],
                ['type' => 'paragraph'],
                ['type' => 'codeBlock', 'attrs' => ['language' => 'php'], 'content' => [$this->t('echo "<b>";')]],
                ['type' => 'heading', 'attrs' => ['level' => 3, 'textAlign' => 'left'], 'content' => [$this->t('Under', 'underline'), $this->t('line & ', 'underline', 'bold'), $this->t('more')]],
                ['type' => 'orderedList', 'attrs' => ['start' => 3, 'order' => 3], 'content' => [
                    ['type' => 'listItem', 'content' => [$this->p(
                        $this->t('See ', 'italic'),
                        $this->t('this page', 'italic', ['type' => 'link', 'attrs' => ['href' => 'https://example.com/?a=1&b=2', 'rel' => 'noopener', 'target' => '_blank', 'title' => 'A "title"']]),
                        ['type' => 'hardBreak'],
                        $this->t('next line 😀'),
                    )]],
                    ['type' => 'listItem', 'content' => [$this->p(
                        $this->t('Picture: '),
                        ['type' => 'image', 'attrs' => ['src' => 'asset::assets::trail.jpg', 'alt' => 'Trail', 'title' => null]],
                        $this->t(' and a '),
                        ['type' => 'hardBreak', 'marks' => [['type' => 'bold']]],
                        $this->t('bold break'),
                    )]],
                ]],
                ['type' => 'horizontalRule'],
                ['type' => 'set', 'attrs' => ['id' => 'set-a', 'values' => ['type' => 'callout', 'heading' => ' padded ', 'text' => "two\nlines"]]],
                ['type' => 'set', 'attrs' => ['id' => 'set-b', 'enabled' => false, 'values' => ['type' => 'callout', 'heading' => 'Hidden set']]],
                $this->p($this->t('   ')),
            ],
            'sections' => [
                ['id' => 'row-1', 'type' => 'text_block', 'enabled' => true, 'heading' => 'Ünïcödé', 'text' => "# Title\n\n* list\n\n"],
                ['type' => 'gear', 'enabled' => false, 'name' => 'Row without an id', 'weight' => 0],
            ],
            'checklist' => [['id' => 'grid-1', 'item' => '', 'note' => 'A note'], ['id' => 'grid-2', 'item' => '=SUM(A1)', 'note' => null]],
            'seo' => ['meta_title' => 123, 'meta_description' => true],
            'tips' => "Trailing blank lines\n\n",
            'summary' => [$this->t('Inline '), $this->t('only', 'italic')],
        ]);

        // A Swedish translation with its own title and a body laid out differently.
        $this->localization('guide-1', 'sv', 'guide-1-sv', [
            'title' => 'Svensk titel',
            'body' => [$this->p($this->t('Bara ett stycke'))],
            'seo' => ['meta_title' => 'Svensk', 'meta_description' => true],
        ]);
        $this->englishGuide('guide-2', ['title' => 'Second guide']);
    }

    public static function formats(): array
    {
        return ['xliff' => ['xliff', 'translated.xlf'], 'csv' => ['csv', 'translated.csv']];
    }

    #[Test]
    #[DataProvider('formats')]
    public function an_untranslated_export_imported_as_it_is_changes_nothing(string $format, string $name): void
    {
        $this->awkwardGuide();
        $job = $this->export($this->super(), ['guide-1', 'guide-2'], ['sv', 'de'], $format);

        $before = $this->contentFiles();
        $this->assertArrayHasKey('guides/en/guide-1.md', $before);
        $this->assertArrayHasKey('guides/sv/guide-1-sv.md', $before);
        $this->assertSame(['guides.yaml', 'guides/en/guide-1.md', 'guides/en/guide-2.md', 'guides/sv/guide-1-sv.md'], array_keys($before));

        foreach (['sv', 'de'] as $site) {
            $preview = $this->upload($this->super(), $this->exported($job, $site), $name)->assertOk()->json();
            $fields = collect($preview['entries'])->flatMap(fn ($e) => $e['fields']);

            $this->assertSame(0, $fields->where('changed', true)->count(), "{$site}: nothing would change");

            // Even with every field ticked, nothing is written.
            $this->fresh()->actingAs($this->super())->postJson($preview['applyUrl'], ['fields' => $fields->pluck('key')->all()])
                ->assertOk()->assertJson(['entries' => 0, 'fields' => 0, 'created' => 0]);
        }

        $this->assertSame($before, $this->contentFiles(), 'Every content file is byte for byte the same, and none was added.');
    }

    #[Test]
    #[DataProvider('formats')]
    public function copying_the_source_text_into_a_new_translation_reproduces_the_source(string $format, string $name): void
    {
        $this->awkwardGuide();
        $job = $this->export($this->super(), ['guide-1'], ['de'], $format);
        $file = $this->exported($job, 'de');

        $copied = $format === 'xliff'
            ? $this->translate($file, fn ($text) => $text)
            : $this->copySourceColumn($file);

        $this->import($this->super(), $copied, null, $name)->assertOk()->assertJson(['created' => 1]);

        $en = Entry::find('guide-1');
        $de = $en->in('de');

        foreach (['title', 'intro', 'body', 'sections', 'checklist', 'tips', 'summary'] as $handle) {
            $this->assertSame($en->get($handle), $de->get($handle), $handle);
        }

        // A number in a text field comes back as the text of that number.
        $this->assertSame(['meta_title' => '123', 'meta_description' => true], $de->get('seo'));
    }

    #[Test]
    public function an_untouched_file_into_a_translation_with_the_same_layout_changes_nothing(): void
    {
        $this->englishGuide();
        $swedish = Entry::find('guide-1')->get('body');
        $swedish[1]['content'][1]['text'] = 'skydd';
        $this->localization('guide-1', 'sv', 'guide-1-sv', ['title' => 'Packa', 'body' => $swedish, 'checklist' => [['id' => 'grid-1', 'item' => 'Karta']]]);

        $job = $this->export($this->super(), ['guide-1'], ['sv']);
        $before = $this->contentFiles();

        $preview = $this->upload($this->super(), $this->exported($job, 'sv'))->assertOk()->json();
        $this->assertSame(0, collect($preview['entries'])->flatMap(fn ($e) => $e['fields'])->where('changed', true)->count());

        $this->import($this->super(), $this->exported($job, 'sv'), collect($preview['entries'][0]['fields'])->pluck('key')->all())
            ->assertOk()->assertJson(['fields' => 0]);

        $this->assertSame($before, $this->contentFiles());
    }

    private function copySourceColumn(string $csv): string
    {
        $in = fopen('php://temp', 'r+');
        fwrite($in, substr($csv, 3));
        rewind($in);
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");

        $header = fgetcsv($in, null, ',', '"', '');
        fputcsv($out, $header, ',', '"', '', "\r\n");
        while (($row = fgetcsv($in, null, ',', '"', '')) !== false) {
            $row[4] = $row[3];
            fputcsv($out, $row, ',', '"', '', "\r\n");
        }

        rewind($out);

        return stream_get_contents($out);
    }
}
