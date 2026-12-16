<?php

/*
 * Laravel's default CORS config with one change, HB-G180 (HB-DEC-1124f item 3):
 * cross-origin browser calls to the API are allowed from the first-party
 * origins only, not from '*'. The phone app sends no Origin header, so CORS
 * never applies to it, and the website calls its own origin. A local tool on
 * another origin sets CORS_ALLOWED_ORIGINS (comma separated) in its own .env.
 * The Muslim Hub web app (https://hub.weststar-globaltech.com) is a second
 * first-party origin; it reads ETag, Retry-After and X-RateLimit-* to honour
 * caching and throttling, so those headers are exposed.
 */
return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS', 'https://halalbizs.com,https://hub.weststar-globaltech.com'))))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => ['ETag', 'Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining'],

    'max_age' => 0,

    'supports_credentials' => false,

];
