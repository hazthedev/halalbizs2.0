<?php

use App\Enums\ProductStatus;
use App\Enums\StoreStatus;
use App\Livewire\Storefront\Account\WishlistPage;
use App\Models\Product;
use App\Models\User;
use App\Models\Wishlist;
use App\Services\WishlistService;
use Livewire\Livewire;

test('toggle() saves then unsaves and reports the new state', function () {
    $user = User::factory()->create();
    $product = Product::factory()->create();
    $service = app(WishlistService::class);

    expect($service->toggle($user, $product))->toBeTrue()
        ->and(Wishlist::where('user_id', $user->id)->count())->toBe(1)
        ->and($service->ids($user))->toBe([$product->id])
        ->and($service->toggle($user, $product))->toBeFalse()
        ->and(Wishlist::count())->toBe(0)
        ->and($service->ids($user))->toBe([]);
});

test('products() lists the wishlist most recently saved first', function () {
    $user = User::factory()->create();
    $first = Product::factory()->create();
    $second = Product::factory()->create();

    Wishlist::forceCreate(['user_id' => $user->id, 'product_id' => $first->id, 'created_at' => now()->subMinute()]);
    Wishlist::create(['user_id' => $user->id, 'product_id' => $second->id]);

    expect(app(WishlistService::class)->products($user)->pluck('id')->all())->toBe([$second->id, $first->id]);
});

test('only a live product can be saved (HBA-U12-02)', function () {
    $user = User::factory()->create();
    $service = app(WishlistService::class);
    $unapproved = Product::factory()->create();
    $unapproved->store->forceFill(['status' => StoreStatus::Pending])->save();

    $blocked = collect(ProductStatus::cases())->reject(fn ($s) => $s === ProductStatus::Live)
        ->map(fn ($s) => Product::factory()->create(['status' => $s]))->push($unapproved);

    foreach ($blocked as $product) {
        expect($service->toggle($user, $product->fresh()))->toBeNull();
    }
    expect(Wishlist::count())->toBe(0);

    // The web action gives the same quiet answer as for a missing product.
    Livewire::actingAs($user)->test(WishlistPage::class)
        ->call('toggleWishlist', $blocked->first()->id)->assertDispatched('toast', type: 'error')
        ->call('toggleWishlist', 999999)->assertDispatched('toast', type: 'error');
    expect(Wishlist::count())->toBe(0);
});

test('list, ids and count show only live products; the row stays and returns', function () {
    $user = User::factory()->create();
    $service = app(WishlistService::class);
    $live = Product::factory()->create();
    $goes = Product::factory()->create();
    $service->toggle($user, $live);
    $service->toggle($user, $goes);

    $goes->update(['status' => ProductStatus::Banned]);

    expect($service->products($user)->pluck('id')->all())->toBe([$live->id])
        ->and($service->ids($user))->toBe([$live->id])
        ->and($service->count($user))->toBe(1)
        ->and(Wishlist::count())->toBe(2);

    $goes->update(['status' => ProductStatus::Live]);
    expect($service->count($user))->toBe(2);

    // A saved product that went offline can still be removed.
    $goes->update(['status' => ProductStatus::Banned]);
    expect($service->toggle($user, $goes->fresh()))->toBeFalse()->and(Wishlist::count())->toBe(1);
});
