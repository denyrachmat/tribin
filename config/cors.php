<?php

$origins = array_values(array_filter(array_map(
    static fn ($origin) => rtrim(trim((string) $origin), '/'),
    explode(',', (string) env('CORS_ALLOWED_ORIGINS', ''))
)));

// No explicit allowlist: fall back to the APP_URL host so one file is correct
// in every environment (staging and prod each set their own CORS_ALLOWED_ORIGINS).
if ($origins === []) {
    $appUrl = (string) config('app.url');
    $host = parse_url($appUrl, PHP_URL_HOST);

    if ($host) {
        $origins[] = (parse_url($appUrl, PHP_URL_SCHEME) ?: 'https').'://'.$host
            .(parse_url($appUrl, PHP_URL_PORT) ? ':'.parse_url($appUrl, PHP_URL_PORT) : '');
    }
}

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

    // Comma-separated CORS_ALLOWED_ORIGINS (one file, every environment).
    // Never the '*' wildcard: it is illegal together with
    // supports_credentials => true (browsers reject it and Laravel echoes back
    // any Origin it is given).
    // ponytail: the exact-match patterns are deliberate, not redundant. With a
    // single entry and no patterns fruitcake/php-cors takes its
    // "single origin allowed" shortcut and emits this literal ACAO for EVERY
    // request, including foreign ones. One pattern forces the dynamic path, so
    // an unlisted Origin gets no Access-Control-Allow-Origin at all.
    'allowed_origins' => $origins,

    'allowed_origins_patterns' => array_map(
        static fn ($origin) => '#^'.preg_quote($origin, '#').'$#',
        $origins
    ),

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,

];
