<?php

namespace KareliaLabs\TranslationExport\Tests;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use KareliaLabs\TranslationExport\Jobs\Jobs;
use KareliaLabs\TranslationExport\ServiceProvider;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Role;
use Statamic\Facades\Site;
use Statamic\Facades\Stache;
use Statamic\Facades\User;
use Statamic\Testing\AddonTestCase;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;

abstract class TestCase extends AddonTestCase
{
    use PreventsSavingStacheItemsToDisk;

    protected string $addonServiceProvider = ServiceProvider::class;

    protected function setUp(): void
    {
        parent::setUp();

        File::deleteDirectory($this->jobsDirectory());
        File::deleteDirectory($this->blueprintDirectory());
        Blueprint::setDirectory($this->blueprintDirectory());
        Cache::flush();

        config([
            'statamic.system.multisite' => true,
            'statamic-translation-export.path' => $this->jobsDirectory(),
        ]);

        Site::setSites([
            'en' => ['name' => 'English', 'locale' => 'en_US', 'url' => 'http://localhost/'],
            'sv' => ['name' => 'Swedish', 'locale' => 'sv_SE', 'url' => 'http://localhost/sv/'],
            'de' => ['name' => 'German', 'locale' => 'de_DE', 'url' => 'http://localhost/de/'],
        ]);

        $this->guides();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->jobsDirectory());
        File::deleteDirectory($this->blueprintDirectory());

        parent::tearDown();
    }

    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('statamic.editions.pro', true);
        $app['config']->set('statamic.system.track_last_update', true);
    }

    protected function jobsDirectory(): string
    {
        return storage_path('framework/testing/translation-export');
    }

    protected function blueprintDirectory(): string
    {
        return storage_path('framework/testing/translation-export-blueprints');
    }

    protected function guides(array $sites = ['en', 'sv', 'de'], string $originBehavior = 'select'): void
    {
        Collection::make('guides')->title('Guides')->routes('/guides/{slug}')->sites($sites)->originBehavior($originBehavior)->save();

        $text = fn (string $handle, string $type = 'text', array $extra = []) => ['handle' => $handle, 'field' => array_merge(['type' => $type, 'display' => ucfirst(str_replace('_', ' ', $handle))], $extra)];

        Blueprint::make('guide')
            ->setNamespace('collections.guides')
            ->setContents(['tabs' => ['main' => ['sections' => [['fields' => [
                $text('title', 'text', ['localizable' => true, 'validate' => 'required']),
                $text('intro', 'textarea', ['localizable' => true]),
                $text('body', 'bard', ['localizable' => true, 'sets' => ['main' => ['sets' => [
                    'callout' => ['display' => 'Callout', 'fields' => [$text('heading'), $text('text', 'textarea')]],
                ]]]]),
                $text('sections', 'replicator', ['localizable' => true, 'sets' => ['main' => ['sets' => [
                    'text_block' => ['display' => 'Text block', 'fields' => [$text('heading'), $text('text', 'markdown')]],
                    'gear' => ['display' => 'Gear tip', 'fields' => [$text('name'), $text('weight', 'integer')]],
                ]]]]),
                $text('checklist', 'grid', ['localizable' => true, 'fields' => [$text('item'), $text('note', 'textarea')]]),
                $text('seo', 'group', ['localizable' => true, 'fields' => [$text('meta_title'), $text('meta_description', 'textarea')]]),
                $text('tips', 'markdown', ['localizable' => true]),
                $text('summary', 'bard', ['localizable' => true, 'inline' => true]),
                $text('reading_time', 'integer', ['localizable' => true]),
                $text('featured', 'toggle', ['localizable' => true]),
                $text('internal_note', 'text'),
                $text('price', 'integer'),
            ]]]]]])
            ->save();
    }

    // Bard building blocks.
    protected function t(string $text, ...$marks): array
    {
        $marks = array_map(fn ($m) => is_array($m) ? $m : ['type' => $m], $marks);

        return $marks ? ['type' => 'text', 'marks' => $marks, 'text' => $text] : ['type' => 'text', 'text' => $text];
    }

    protected function p(...$content): array
    {
        return ['type' => 'paragraph', 'content' => $content];
    }

    protected function link(string $href): array
    {
        return ['type' => 'link', 'attrs' => ['href' => $href, 'rel' => null, 'target' => null, 'title' => null]];
    }

    /** An English guide with every supported field type. */
    protected function englishGuide(string $id = 'guide-1', array $data = []): \Statamic\Contracts\Entries\Entry
    {
        $entry = Entry::make()->collection('guides')->locale('en')->id($id)->slug($id)->published(true)->data(array_merge([
            'title' => 'Packing for a hike',
            'intro' => "A light pack.\nTwo lines.",
            'body' => [
                ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [$this->t('The big three')]],
                $this->p($this->t('Your '), $this->t('shelter', 'bold'), $this->t(' and your '), $this->t('bag', 'italic'), $this->t('.')),
                ['type' => 'bulletList', 'content' => [
                    ['type' => 'listItem', 'content' => [$this->p($this->t('Tent'))]],
                    ['type' => 'listItem', 'content' => [$this->p($this->t('Read the '), $this->t('guide', $this->link('/guides/bags')), $this->t(' first'))]],
                ]],
                ['type' => 'blockquote', 'content' => [$this->p($this->t('Pack for the weather.'))]],
                ['type' => 'set', 'attrs' => ['id' => 'set-callout', 'values' => ['type' => 'callout', 'heading' => 'Before you go', 'text' => 'Tell someone.']]],
                $this->p($this->t('Day one'), ['type' => 'hardBreak'], $this->t('Day two')),
            ],
            'sections' => [
                ['id' => 'row-text', 'type' => 'text_block', 'enabled' => true, 'heading' => 'Food', 'text' => "Plan **800 g** a day.\n"],
                ['id' => 'row-gear', 'type' => 'gear', 'enabled' => true, 'name' => 'Mug', 'weight' => 85],
            ],
            'checklist' => [
                ['id' => 'grid-1', 'item' => 'Map', 'note' => 'Even with a phone.'],
                ['id' => 'grid-2', 'item' => 'Torch'],
            ],
            'seo' => ['meta_title' => 'Packing', 'meta_description' => 'What to bring.'],
            'tips' => "- Heavy items close to your back.\n",
            'summary' => [$this->t('Short '), $this->t('summary', 'bold')],
            'reading_time' => 6,
            'featured' => true,
            'internal_note' => 'Not for translation',
            'price' => 10,
        ], $data));

        $entry->save();

        return Entry::find($id);
    }

    protected function localization(string $origin, string $site, string $id, array $data, bool $published = true)
    {
        $entry = Entry::make()->collection('guides')->locale($site)->id($id)->origin($origin)->slug($id)->published($published)->data($data);
        $entry->save();

        return Entry::find($id);
    }

    protected function role(string $handle, array $permissions): void
    {
        Role::make($handle)->title(ucfirst($handle))->permissions(array_merge(['access cp'], $permissions))->save();
    }

    protected function user(string $email, array $roles = [])
    {
        $user = User::make()->email($email);
        foreach ($roles as $role) {
            $user->assignRole($role);
        }
        $user->save();

        return $user;
    }

    protected function super()
    {
        return User::find('super') ?? tap(User::make()->id('super')->email('super@example.com')->makeSuper())->save();
    }

    /** A translator role: may use the addon and edit guides in English and Swedish, but not German. */
    protected function editor()
    {
        $this->role('translator', ['use translation export', 'access en site', 'access sv site', 'view guides entries', 'edit guides entries']);

        return $this->user('editor@example.com', ['translator']);
    }

    protected function cp(string $path): string
    {
        return '/'.trim(config('statamic.cp.route', 'cp'), '/').'/translation-export/'.ltrim($path, '/');
    }

    /** Exports through the Control Panel and returns the job id. */
    protected function export($user, array $entries, array $targets = ['sv'], string $format = 'xliff', string $source = 'en'): string
    {
        return $this->fresh()->actingAs($user)->postJson($this->cp('export'), [
            'source' => $source,
            'targets' => $targets,
            'format' => $format,
            'entries' => $entries,
        ])->assertOk()->json('job');
    }

    protected function exported(string $job, string $site): string
    {
        $record = Jobs::find($job);

        return File::get(Jobs::path($job, 'files/'.$record->files()[$site]));
    }

    protected function upload($user, string $contents, string $name = 'translated.xlf')
    {
        return $this->fresh()->actingAs($user)->post($this->cp('import'), [
            'file' => UploadedFile::fake()->createWithContent($name, $contents),
        ], ['Accept' => 'application/json']);
    }

    /** Uploads and applies, ticking the given fields or every field the preview ticks. */
    protected function import($user, string $contents, ?array $fields = null, string $name = 'translated.xlf')
    {
        $preview = $this->upload($user, $contents, $name)->assertOk()->json();

        $fields ??= collect($preview['entries'])->flatMap(fn ($e) => $e['fields'])->where('selected', true)->pluck('key')->all();

        return $this->fresh()->actingAs($user)->postJson($preview['applyUrl'], ['fields' => $fields]);
    }

    /** Fills every <target> from its <source>, changing the text with $translate. Tags stay as they are. */
    protected function translate(string $xliff, callable $translate, ?callable $only = null): string
    {
        $dom = new \DOMDocument;
        $dom->loadXML($xliff);

        foreach (iterator_to_array($dom->getElementsByTagName('trans-unit')) as $unit) {
            if ($only && ! $only($unit->getAttribute('id'))) {
                continue;
            }

            foreach (iterator_to_array($unit->getElementsByTagName('target')) as $old) {
                $unit->removeChild($old);
            }

            $target = $dom->createElementNS('urn:oasis:names:tc:xliff:document:1.2', 'target');
            foreach ($unit->getElementsByTagName('source')->item(0)->childNodes as $child) {
                $target->appendChild($child->cloneNode(true));
            }

            foreach ((new \DOMXPath($dom))->query('.//text()', $target) as $text) {
                $text->data = $translate($text->data);
            }

            $unit->appendChild($target);
        }

        return $dom->saveXML();
    }

    /** The trans-units of an XLIFF file: id => [label, source and target markup, target state]. */
    protected function units(string $xliff): array
    {
        $dom = new \DOMDocument;
        $dom->loadXML($xliff);
        $inner = function (?\DOMElement $element) use ($dom) {
            if (! $element) {
                return null;
            }
            $xml = '';
            foreach ($element->childNodes as $child) {
                $xml .= $dom->saveXML($child);
            }

            return $xml;
        };

        $units = [];
        foreach ($dom->getElementsByTagName('trans-unit') as $unit) {
            $target = $unit->getElementsByTagName('target')->item(0);
            $units[$unit->getAttribute('id')] = [
                'label' => $unit->getAttribute('resname'),
                'source' => $inner($unit->getElementsByTagName('source')->item(0)),
                'target' => $inner($target),
                'state' => $target?->getAttribute('state'),
            ];
        }

        return $units;
    }

    /** Every content file the Stache writes, with its bytes. */
    protected function contentFiles(): array
    {
        Stache::store('entries')->clear();

        $files = [];
        $dir = Stache::store('entries')->directory();
        foreach (File::allFiles($dir) as $file) {
            $files[str_replace('\\', '/', $file->getRelativePathname())] = File::get($file->getPathname());
        }
        ksort($files);

        return $files;
    }

    /**
     * Statamic keeps blueprints and origins in its per-request Blink store. A real
     * request starts with an empty one, so each request in a test does too.
     */
    protected function fresh(): static
    {
        $this->app->forgetInstance(\Statamic\Support\Blink::class);
        \Statamic\Facades\Blink::clearResolvedInstance(\Statamic\Support\Blink::class);

        return $this;
    }
}
