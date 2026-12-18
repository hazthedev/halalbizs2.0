<?php

use App\Livewire\Storefront\Layout\SearchOverlay;
use App\Models\SearchLog;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

// HBA-U12-01: a logged term must stay inside its JS string / HTML text in the overlay.
function trendingHtml(string $term): string
{
    Cache::flush();
    SearchLog::create(['term' => $term, 'results_count' => 5]);

    return Livewire::test(SearchOverlay::class)->html();
}

it('keeps a trending term inside its JS string in the click handler', function (string $term) {
    $html = trendingHtml($term);

    preg_match('/wire:click="(\$set\(\'query\'[^"]*)"/', $html, $m);
    expect($m)->not->toBeEmpty();
    // What the browser hands to Alpine: attribute decoded, then string literals removed.
    $code = preg_replace('/(["\'`])(?:(?!\1)[^\\\\]|\\\\.)*\1|\/\/[^\n]*/', '"S"', html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5));

    expect($code)->toBe('$set("S", "S")');
})->with([
    'js break-out' => ["');alert(1)//"],
    'html injection' => ['"><img src=x onerror=alert(1)>'],
]);

it('does not print a trending term as raw markup', function () {
    expect(trendingHtml('"><img src=x onerror=alert(1)>'))->not->toContain('<img src=x');
});

it('keeps an apostrophe term clickable with the exact term', function () {
    $html = trendingHtml("nasi lemak's");

    preg_match('/wire:click="\$set\(\'query\', ([^"]*)\)"/', $html, $m);
    $literal = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5);
    // Js::from() string form: '...' holding JSON escapes; swap quotes to read it as JSON.
    expect(json_decode('"'.str_replace('"', '\\"', substr($literal, 1, -1)).'"'))->toBe("nasi lemak's");
    expect($html)->toContain('nasi lemak&#039;s</button>');
});
