<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Public marketing site origin (for audit public_url + GSC URL mapping)
    |--------------------------------------------------------------------------
    |
    | Should match the Qwik VITE_SITE_URL (no trailing slash). Falls back to APP_URL.
    |
    */
    'public_site_url' => rtrim((string) env('MARKETING_SITE_URL', env('APP_URL', 'http://localhost')), '/'),

    /*
    |--------------------------------------------------------------------------
    | Google Search Console
    |--------------------------------------------------------------------------
    */
    'gsc' => [
        'property' => env('GOOGLE_SEARCH_CONSOLE_PROPERTY'),
        'credentials_json' => env('GOOGLE_SEARCH_CONSOLE_CREDENTIALS'),
    ],

];
