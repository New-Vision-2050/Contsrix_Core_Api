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

    'paths' => ["*"],

    'allowed_methods' => ['*'],

    'allowed_origins' => ['*'],

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    // Server-Timing (PerformanceMonitorMiddleware) is readable by the web app's
    // JS and the browser's timing API, so slow calls can be broken down.
    'exposed_headers' => ['Server-Timing'],

    // Browsers send an OPTIONS preflight before every API call (Authorization and
    // X-Domain headers). With 0 the preflight was never cached, so each call paid
    // an extra round trip. Chrome caps this at 7200 seconds.
    'max_age' => 7200,

    'supports_credentials' => false,

];
