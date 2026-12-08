<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    /*
    | ACC (accounting) interface. The key has NO default: if ACC_KEY is absent
    | the value is null and callers fail closed instead of using a committed
    | credential. Read at runtime via config('services.acc.*') only.
    */
    'acc' => [
        'url' => env('ACC_URL'),
        'key' => env('ACC_KEY'),
        'enabled' => env('ACC_ENABLED', true),
        'timeout' => env('ACC_TIMEOUT', 10),
        'connect_timeout' => env('ACC_CONNECT_TIMEOUT', 3),
    ],

];
