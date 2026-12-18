<?php

use App\Enums\CertificateStatus;
use App\Enums\ProductStatus;
use App\Enums\StoreStatus;
use App\Livewire\Seller\Products\Form;
use App\Livewire\Storefront\ProductDetail;
use App\Models\Category;
use App\Models\HalalCertificate;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    config(['metafields.enabled' => true, 'scout.driver' => 'collection']);
});

function metafieldSeller(): User
{
    $seller = User::factory()->create();
    $seller->assignRole('seller');
    Store::factory()->create(['user_id' => $seller->id, 'status' => StoreStatus::Approved]);

    return $seller;
}

test('a seller saves trust metafields when creating a product', function () {
    $seller = metafieldSeller();
    $category = Category::factory()->create();

    Livewire::actingAs($seller)
        ->test(Form::class)
        ->set('name.en', 'Acacia Halal Honey')
        ->set('categoryTop', $category->id)
        ->set('price', '19.90')
        ->set('stock', '12')
        ->set('sku', 'HNY-1')
        ->set('metafields.ingredients', 'Pure acacia honey')
        ->call('saveDraft')
        ->assertHasNoErrors();

    $product = Product::where('store_id', $seller->store->id)->first();
    expect($product->metafield('ingredients'))->toBe('Pure acacia honey');
});

test('the edit form loads existing metafields and clearing one removes it', function () {
    $seller = metafieldSeller();
    $product = Product::factory()->create(['store_id' => $seller->store->id]);
    $product->metafields()->create(['key' => 'sirim_number', 'value' => 'SR-1']);
    // A halal row typed before HBA-U09-01: no longer offered, but never deleted.
    $product->metafields()->create(['key' => 'halal_cert_body', 'value' => 'JAKIM']);

    Livewire::actingAs($seller)
        ->test(Form::class, ['product' => $product])
        ->assertSet('metafields.sirim_number', 'SR-1')
        ->set('metafields.sirim_number', '')
        ->call('saveDraft')
        ->assertHasNoErrors();

    expect($product->fresh()->metafield('sirim_number'))->toBeNull()
        ->and($product->fresh()->metafield('halal_cert_body'))->toBe('JAKIM');
});

test('metafields render on the product page', function () {
    $product = Product::factory()->create();
    $product->metafields()->create(['key' => 'country_of_origin', 'value' => 'Malaysia']);
    $product->metafields()->create(['key' => 'sirim_number', 'value' => 'SR-12345']);

    Livewire::test(ProductDetail::class, ['product' => $product])
        ->assertSee('Malaysia')
        ->assertSee('SR-12345');
});

// HBA-U09-01: the halal metafields were free text rendered under a brass
// "Halal certification" pill and indexed for search, so a seller with no
// certificate could show buyers any body, number and expiry.
test('a seller with no certificate cannot put a halal certification block on the product page or in search', function () {
    $seller = metafieldSeller();
    $category = Category::factory()->create();

    Livewire::actingAs($seller)
        ->test(Form::class)
        ->assertDontSeeHtml('mf-halal_cert_body')
        ->assertSeeHtml(route('seller.certificates'))
        ->set('name.en', 'Kurma Ajwa')
        ->set('categoryTop', $category->id)
        ->set('price', '10.00')
        ->set('stock', '5')
        ->set('metafields.halal_cert_body', 'JAKIM-FAKE')
        ->set('metafields.halal_cert_number', 'MS 1500-0001')
        ->set('metafields.halal_cert_expiry', '2030-12-31')
        ->call('saveDraft')
        ->assertHasNoErrors();

    $product = Product::where('store_id', $seller->store->id)->firstOrFail();
    // Also a row typed before the fix: stored, never shown or indexed.
    $product->metafields()->create(['key' => 'halal_cert_body', 'value' => 'JAKIM-FAKE']);
    $product->update(['status' => ProductStatus::Live]);
    expect($product->halalVerdict())->toBe('unverified');

    Livewire::test(ProductDetail::class, ['product' => $product->fresh()])
        ->assertDontSee('JAKIM-FAKE')
        ->assertDontSee('MS 1500-0001')
        ->assertDontSee(__('Halal certification'));

    expect($product->fresh()->toSearchableArray()['metafields'])->not->toContain('JAKIM-FAKE')
        ->and($product->fresh()->embeddingText())->not->toContain('JAKIM-FAKE')
        ->and(Product::search('JAKIM-FAKE')->keys()->all())->not->toContain($product->id);
});

test('a product bound to an approved in-date certificate shows the block from the record, not the typed text', function () {
    $product = Product::factory()->create();
    $cert = HalalCertificate::create([
        'store_id' => $product->store_id,
        'number' => 'MY-JKM-4242-118',
        'issuing_body' => 'JAKIM',
        'issuing_body_name' => 'Department of Islamic Development Malaysia',
        'holder_name' => 'Kedai Madu Sdn Bhd',
        'scheme' => 'MS 1500:2019',
        'valid_from' => now()->subYear(),
        'valid_to' => now()->addYears(2),
    ]);
    $cert->forceFill(['status' => CertificateStatus::Approved])->save();
    $product->update(['halal_certificate_id' => $cert->id]);
    $product->metafields()->create(['key' => 'halal_cert_body', 'value' => 'JAKIM-FAKE']);
    $product->metafields()->create(['key' => 'halal_cert_number', 'value' => 'MS 1500-0001']);
    expect($product->fresh()->halalVerdict())->toBe('verified');

    Livewire::test(ProductDetail::class, ['product' => $product->fresh()])
        ->assertSee(__('Halal certification'))
        ->assertSeeInOrder([__('Halal certification body'), 'Department of Islamic Development Malaysia'])
        ->assertSeeInOrder([__('Halal certificate number'), 'MY-JKM-4242-118'])
        ->assertSeeInOrder([__('Certificate valid until'), $cert->valid_to->format('j M Y')])
        ->assertDontSee('JAKIM-FAKE')
        ->assertDontSee('MS 1500-0001');
});

test('a product with no metafields renders no trust panel', function () {
    $product = Product::factory()->create();

    Livewire::test(ProductDetail::class, ['product' => $product])
        ->assertDontSee(__('Halal certification'));
});

test('searchable metafields are indexed and findable', function () {
    $honey = Product::factory()->create(['name' => ['en' => 'Generic Jar', 'ms' => 'Generic Jar']]);
    $honey->metafields()->create(['key' => 'ingredients', 'value' => 'kurma ajwa dates']);

    $wallet = Product::factory()->create(['name' => ['en' => 'Plain Wallet', 'ms' => 'Plain Wallet']]);

    $ids = Product::search('ajwa')->keys()->all();

    expect($ids)->toContain($honey->id)
        ->and($ids)->not->toContain($wallet->id);
});

test('a non-searchable metafield does not leak into search', function () {
    $product = Product::factory()->create(['name' => ['en' => 'Mystery Item', 'ms' => 'Mystery Item']]);
    // storage_instructions is searchable=false in the registry.
    $product->metafields()->create(['key' => 'storage_instructions', 'value' => 'zephyrqx']);

    expect(Product::search('zephyrqx')->keys()->all())->not->toContain($product->id);
});
