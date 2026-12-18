<?php

use App\Enums\LiveSessionStatus;
use App\Enums\ProductStatus;
use App\Enums\StoreStatus;
use App\Livewire\Storefront\Account\Dashboard;
use App\Livewire\Storefront\Account\WishlistPage;
use App\Livewire\Storefront\Home;
use App\Livewire\Storefront\Listing;
use App\Livewire\Storefront\Live\Room;
use App\Livewire\Storefront\ProductDetail;
use App\Livewire\Storefront\RecommendedProducts;
use App\Livewire\Storefront\RelatedProducts;
use App\Livewire\Storefront\StorePage;
use App\Livewire\Storefront\VisualSearch;
use App\Models\LiveSession;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Models\Wishlist;
use App\Services\WishlistService;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

// HBT-18 gate (HBA-U12-02): a product that is not live must answer exactly
// like a product that does not exist, from every screen that has a heart.

/** @return array<string, int> one product per hidden state, plus a live one and a missing id */
function wishlistGateProducts(): array
{
    $ids = [];
    foreach ([ProductStatus::Draft, ProductStatus::PendingReview, ProductStatus::Delisted, ProductStatus::Banned] as $status) {
        $ids[$status->value] = Product::factory()->create(['status' => $status])->id;
    }
    foreach ([StoreStatus::Pending, StoreStatus::Suspended, StoreStatus::Rejected] as $status) {
        $product = Product::factory()->create();
        $product->store->forceFill(['status' => $status])->save();
        $ids['store_'.$status->value] = $product->id;
    }
    $trashed = Product::factory()->create();
    $trashed->delete();
    $ids['soft_deleted'] = $trashed->id;
    $ids['missing'] = (int) Product::withTrashed()->max('id') + 1000;
    $ids['live'] = Product::factory()->create()->id;

    return $ids;
}

/** Everything the browser receives from a toggle call, minus timing. */
function wishlistGateAnswer($testable): array
{
    $effects = $testable->effects;

    return [
        'returns' => $effects['returns'] ?? null,
        'dispatches' => $effects['dispatches'] ?? null,
        'redirect' => $effects['redirect'] ?? null,
        'html' => isset($effects['html']),
    ];
}

$screens = [
    'home' => fn () => [Home::class, []],
    'listing' => fn () => [Listing::class, []],
    'store page' => fn () => [StorePage::class, ['store' => Store::factory()->approved()->create()]],
    'product detail' => fn () => [ProductDetail::class, ['product' => Product::factory()->create()]],
    'live room' => fn () => [Room::class, ['session' => LiveSession::create([
        'store_id' => Store::factory()->approved()->create()->id, 'title' => 'Gate', 'slug' => 'gate-'.uniqid(),
        'status' => LiveSessionStatus::Live,
    ])]],
    'visual search' => fn () => [VisualSearch::class, []],
    'related' => fn () => [RelatedProducts::class, ['product' => Product::factory()->create()]],
    'recommended' => fn () => [RecommendedProducts::class, []],
    'wishlist page' => fn () => [WishlistPage::class, []],
];

test('every hidden product answers exactly like a missing one on every screen', function (Closure $screen) {
    [$class, $params] = $screen();
    $ids = wishlistGateProducts();
    $buyer = User::factory()->create();

    $answer = fn (int $id) => wishlistGateAnswer(Livewire::actingAs($buyer)->test($class, $params)->call('toggleWishlist', $id));
    $missing = $answer($ids['missing']);

    expect($missing['returns'])->toBe([null])
        ->and($missing['dispatches'])->toHaveCount(1)
        ->and($missing['dispatches'][0]['name'])->toBe('toast');

    foreach (array_diff_key($ids, ['missing' => 1, 'live' => 1]) as $state => $id) {
        expect($answer($id))->toBe($missing, "{$state} differs from missing");
    }
    expect(Wishlist::count())->toBe(0);

    $live = $answer($ids['live']);
    expect($live['returns'])->toBe([true])->and(collect($live['dispatches'])->pluck('name')->all())->toBe(['toast', 'wishlist-updated']);
})->with($screens);

test('api: every hidden product answers exactly like a missing one', function () {
    $ids = wishlistGateProducts();
    Sanctum::actingAs(User::factory()->create());

    $missing = $this->postJson("/api/v1/wishlist/{$ids['missing']}");
    $missing->assertNotFound();

    foreach (array_diff_key($ids, ['missing' => 1, 'live' => 1]) as $state => $id) {
        $hidden = $this->postJson("/api/v1/wishlist/{$id}");
        expect([$hidden->status(), $hidden->json()])->toBe([404, $missing->json()], "{$state} differs from missing");
    }
    expect(Wishlist::count())->toBe(0);

    $this->postJson("/api/v1/wishlist/{$ids['live']}")->assertOk()->assertJsonPath('data.wishlisted', true);
});

test('api: a forged product id never reaches a product', function (string $forged) {
    $product = Product::factory()->create();
    Sanctum::actingAs(User::factory()->create());

    $this->postJson('/api/v1/wishlist/'.str_replace('{id}', (string) $product->id, $forged))->assertNotFound();
    expect(Wishlist::count())->toBe(0);
})->with(['{id}abc', '{id}.5', '-{id}', '99999999999999999999', 'abc']);

test('web: a forged id is refused without saving anything', function (mixed $forged) {
    Product::factory()->create();
    $buyer = User::factory()->create();

    try {
        Livewire::actingAs($buyer)->test(Home::class)->call('toggleWishlist', $forged);
    } catch (TypeError) {
        // A non-integer never reaches the lookup: Livewire answers 500 for every product alike.
    }
    expect(Wishlist::count())->toBe(0);
})->with(['abc', [[1]], -1, 0, PHP_INT_MAX]);

test('web: a guest is sent to login and nothing is saved', function () {
    $product = Product::factory()->create();

    Livewire::test(Home::class)->call('toggleWishlist', $product->id)->assertRedirect(route('login'));
    expect(Wishlist::count())->toBe(0);
});

test('un-saving a hidden saved row only works for its owner and says nothing new', function () {
    $owner = User::factory()->create();
    $prober = User::factory()->create();
    $product = Product::factory()->create();
    app(WishlistService::class)->toggle($owner, $product);
    $product->update(['status' => ProductStatus::Banned]);

    // The prober (never saved it) gets the missing-product answer.
    $probe = wishlistGateAnswer(Livewire::actingAs($prober)->test(Home::class)->call('toggleWishlist', $product->id));
    $missing = wishlistGateAnswer(Livewire::actingAs($prober)->test(Home::class)->call('toggleWishlist', 99999999));
    expect($probe)->toBe($missing);

    // The owner's un-save looks exactly like un-saving a live product.
    $liveSaved = Product::factory()->create();
    app(WishlistService::class)->toggle($owner, $liveSaved);
    $hiddenAnswer = wishlistGateAnswer(Livewire::actingAs($owner)->test(Home::class)->call('toggleWishlist', $product->id));
    $liveAnswer = wishlistGateAnswer(Livewire::actingAs($owner)->test(Home::class)->call('toggleWishlist', $liveSaved->id));
    $hiddenAnswer['dispatches'][1]['params']['productId'] = $liveSaved->id;
    expect($hiddenAnswer)->toBe($liveAnswer);
});

test('badge, cards, api list, hearts and count agree on a mix of live and hidden rows', function () {
    $buyer = User::factory()->create();
    $service = app(WishlistService::class);
    $live = Product::factory()->count(2)->create();
    $hidden = Product::factory()->count(3)->create();
    foreach ($live->concat($hidden) as $product) {
        $service->toggle($buyer, $product);
    }
    $hidden[0]->update(['status' => ProductStatus::Banned]);
    $hidden[1]->store->forceFill(['status' => StoreStatus::Suspended])->save();
    $hidden[2]->delete();

    $liveIds = $live->pluck('id')->sort()->values()->all();
    expect($service->count($buyer))->toBe(2)
        ->and(collect($service->ids($buyer))->sort()->values()->all())->toBe($liveIds);

    Livewire::actingAs($buyer)->test(Dashboard::class)->assertViewHas('wishlistSaved', 2);
    Livewire::actingAs($buyer)->test(WishlistPage::class)
        ->assertViewHas('products', fn ($products) => $products->pluck('id')->sort()->values()->all() === $liveIds)
        ->assertDontSee($hidden[0]->name)->assertDontSee($hidden[1]->name);

    Sanctum::actingAs($buyer);
    $this->getJson('/api/v1/wishlist')->assertOk()->assertJsonCount(2, 'data');

    // All saved rows hidden: the empty state shows.
    $live->each->update(['status' => ProductStatus::Delisted]);
    expect($service->count($buyer))->toBe(0);
    Livewire::actingAs($buyer)->test(WishlistPage::class)->assertViewHas('products', fn ($products) => $products->isEmpty());
    expect(Wishlist::count())->toBe(5);
});

test('a hidden saved product comes back once when it is live again', function () {
    $buyer = User::factory()->create();
    $service = app(WishlistService::class);
    $product = Product::factory()->create();
    $service->toggle($buyer, $product);

    // Banned, then ban lifted (Draft), republished and approved.
    $product->update(['status' => ProductStatus::Banned]);
    expect($service->toggle($buyer, $product->fresh()))->toBeFalse(); // owner removes it while hidden
    expect($service->toggle($buyer, $product->fresh()))->toBeNull();  // cannot re-save while hidden
    $service->toggle($buyer, tap($product)->update(['status' => ProductStatus::Live])->fresh());
    expect($service->ids($buyer))->toBe([$product->id]);

    // Store suspended then reinstated: the row was kept and shows once.
    $product->store->forceFill(['status' => StoreStatus::Suspended])->save();
    expect($service->count($buyer))->toBe(0);
    $product->store->forceFill(['status' => StoreStatus::Approved])->save();
    expect($service->ids($buyer))->toBe([$product->id])
        ->and($service->products($buyer))->toHaveCount(1)
        ->and(Wishlist::where('user_id', $buyer->id)->count())->toBe(1);
});
