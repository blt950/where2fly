<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    */

    // Every page, for the efbX app on its own origin. Only safe while supports_credentials is false:
    // without cookies, another site can read nothing but public pages.
    'paths' => ['*'],

    'allowed_methods' => ['*'],

    'allowed_origins' => ['*'],

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [
        'X-Inertia', 'X-Inertia-Location', 'X-Inertia-Redirect', 'X-Inertia-Version', 'X-W2F-Session', 'X-W2F-Token',
    ],

    'max_age' => 7200,

    'supports_credentials' => false,

];
