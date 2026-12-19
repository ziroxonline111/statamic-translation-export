<?php

use Illuminate\Support\Facades\Route;
use KareliaLabs\TranslationExport\Http\Controllers\ExportController;
use KareliaLabs\TranslationExport\Http\Controllers\ImportController;
use KareliaLabs\TranslationExport\Http\Controllers\JobsController;

Route::prefix('translation-export')->name('karelia-translation-export.')->group(function () {
    Route::get('/', [JobsController::class, 'index'])->name('index');
    Route::get('jobs', [JobsController::class, 'list'])->name('jobs');
    Route::get('jobs/{job}/files/{name}', [JobsController::class, 'file'])->name('file')
        ->where(['job' => '[0-9A-Z]{26}', 'name' => '[A-Za-z0-9._-]+']);
    Route::delete('jobs/{job}', [JobsController::class, 'destroy'])->name('destroy')->where('job', '[0-9A-Z]{26}');

    Route::get('export', [ExportController::class, 'create'])->name('export');
    Route::get('export/entries', [ExportController::class, 'entries'])->name('entries');
    Route::post('export', [ExportController::class, 'store'])->name('store');

    Route::get('import', [ImportController::class, 'create'])->name('import');
    Route::post('import', [ImportController::class, 'preview'])->name('preview');
    Route::post('import/{job}/{token}', [ImportController::class, 'apply'])->name('apply')
        ->where(['job' => '[0-9A-Z]{26}', 'token' => '[0-9a-f]{32}']);
});
