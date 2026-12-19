<?php

namespace KareliaLabs\TranslationExport;

use Statamic\Facades\CP\Nav;
use Statamic\Facades\Permission;
use Statamic\Providers\AddonServiceProvider;

class ServiceProvider extends AddonServiceProvider
{
    protected $vite = [
        'input' => [
            'resources/js/addon.js',
            'resources/css/addon.css',
        ],
        'publicDirectory' => 'resources/dist',
    ];

    protected $routes = [
        'cp' => __DIR__.'/../routes/cp.php',
    ];

    public function bootAddon()
    {
        Permission::extend(function () {
            Permission::group('karelia_translation_export', __('Translation Export'), function () {
                Permission::register(Access::PERMISSION)->label(__('Export entries for translation and import translated files'));
            });
        });

        Nav::extend(function ($nav) {
            $nav->tools(__('Translation Export'))
                ->route('karelia-translation-export.index')
                ->icon('dictionary-language-book')
                ->can(Access::PERMISSION);
        });
    }
}
