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

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    // Staging origin only. Wildcard ('*') is illegal together with
    // supports_credentials => true: browsers reject it and Laravel echoes back
    // any Origin it is given.
    // ponytail: the exact-match pattern is deliberate, not redundant. With a
    // single entry and no patterns fruitcake/php-cors takes its
    // "single origin allowed" shortcut and emits this literal ACAO for EVERY
    // request, including foreign ones. One pattern forces the dynamic path, so
    // an unlisted Origin gets no Access-Control-Allow-Origin at all.
    // Move to env (CORS_ALLOWED_ORIGINS) when a second origin is actually needed.
    'allowed_origins' => ['https://jos.idprofitsol.com'],

    'allowed_origins_patterns' => ['#^https://jos\.idprofitsol\.com$#'],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,

];
