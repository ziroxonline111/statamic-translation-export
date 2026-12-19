<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Storage
    |--------------------------------------------------------------------------
    |
    | Export jobs, the exported files and the imported files are kept in this
    | folder on the site's own disk, one folder per job.
    |
    */

    'path' => storage_path('statamic/translation-export'),

    /*
    |--------------------------------------------------------------------------
    | Limits for uploaded files
    |--------------------------------------------------------------------------
    |
    | The largest file that can be imported, in kilobytes, and the most
    | segments (trans-units or CSV rows) one file may contain.
    |
    */

    'max_upload_kb' => 10240,

    'max_segments' => 20000,

    /*
    |--------------------------------------------------------------------------
    | New localizations
    |--------------------------------------------------------------------------
    |
    | When an import creates an entry's localization in the target site, it is
    | saved as a draft so that nothing goes live before someone publishes it.
    | Set this to true to publish new localizations straight away.
    |
    */

    'publish_new_localizations' => false,

];
