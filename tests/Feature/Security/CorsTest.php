<?php

/*
 * HB-G180 (HB-DEC-1124f item 3): the API answers cross-origin browser calls
 * from the first-party origins only: https://halalbizs.com and the Muslim Hub
 * web app https://hub.weststar-globaltech.com. The phone app sends no Origin,
 * so CORS never applies to it; the website itself is same-origin.
 */

const HUB_WEB = 'https://hub.weststar-globaltech.com';
const EXPOSED = ['ETag', 'Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining'];

$preflight = fn (string $origin) => test()->call('OPTIONS', '/api/v1/categories', server: [
    'HTTP_ORIGIN' => $origin,
    'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
]);

test('HB-G180: a preflight from the live site is allowed', function () use ($preflight) {
    expect($preflight('https://halalbizs.com')->headers->get('Access-Control-Allow-Origin'))->toBe('https://halalbizs.com');
});

test('HB-G180: a preflight from any other origin is not allowed', function () use ($preflight) {
    // With one allowed origin the header is that fixed origin, never '*' and
    // never an echo of the caller, so the browser refuses the other origin.
    expect($preflight('https://evil.example')->headers->get('Access-Control-Allow-Origin'))
        ->not->toBe('*')
        ->not->toBe('https://evil.example');
});

test('HB-G180: allowed origins come from CORS_ALLOWED_ORIGINS, default the live site and the Muslim Hub web app', function () {
    expect(config('cors.allowed_origins'))->toBe(['https://halalbizs.com', HUB_WEB]);
});

test('HB-G180: a preflight from the Muslim Hub web app is allowed', function () use ($preflight) {
    expect($preflight(HUB_WEB)->headers->get('Access-Control-Allow-Origin'))->toBe(HUB_WEB);
});

test('HB-G180: an API GET from the Muslim Hub web app gets its origin and the exposed headers', function () {
    $response = $this->getJson('/api/v1/categories', ['Origin' => HUB_WEB])->assertOk();

    expect($response->headers->get('Access-Control-Allow-Origin'))->toBe(HUB_WEB);

    $exposed = array_map('trim', explode(',', (string) $response->headers->get('Access-Control-Expose-Headers')));
    expect($exposed)->toEqualCanonicalizing(EXPOSED);
});

test('HB-G180: an API GET from an unknown origin gets no CORS grant and no exposed headers', function () {
    $response = $this->getJson('/api/v1/categories', ['Origin' => 'https://evil.example'])->assertOk();

    expect($response->headers->get('Access-Control-Allow-Origin'))->not->toBe('https://evil.example')->not->toBe('*')
        ->and($response->headers->has('Access-Control-Expose-Headers'))->toBeFalse();
});

test('HB-G180: .htaccess grants /storage/ images to the two first-party origins only, echoed with Vary: Origin', function () {
    $rules = file_get_contents(public_path('.htaccess'));

    expect($rules)
        ->toContain('SetEnvIf Origin "^https://(halalbizs\.com|hub\.weststar-globaltech\.com)$" HB_IMG_ORIGIN=$0')
        ->toContain('SetEnvIf Request_URI "^/(?!storage/)" !HB_IMG_ORIGIN')
        ->toContain('SetEnvIf Request_URI "^/storage/" HB_STORAGE')
        ->toContain('Header set Access-Control-Allow-Origin "%{HB_IMG_ORIGIN}e" env=HB_IMG_ORIGIN')
        ->toContain('Header merge Vary Origin env=HB_STORAGE')
        ->not->toMatch('/Access-Control-Allow-Origin\s+"?\*/');
});
