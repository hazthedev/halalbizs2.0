<?php

use App\Enums\ProductStatus;
use App\Livewire\Admin\Catalog\Attributes as AttributesComponent;
use App\Livewire\Admin\Catalog\Brands as BrandsComponent;
use App\Livewire\Admin\Catalog\Categories as CategoriesComponent;
use App\Livewire\Admin\Catalog\Moderation as ModerationComponent;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Notifications\ProductModerationNotification;
use App\Services\CartService;
use App\Services\CheckoutService;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

function catalogAdmin(): User
{
    (new RoleSeeder)->run();

    $admin = User::factory()->create(['two_factor_method' => 'email']); // admins need 2FA (EnsureAdmin)
    makeAdmin($admin);

    return $admin;
}

function catalogPendingProduct(): Product
{
    return Product::factory()->create([
        'status' => ProductStatus::PendingReview,
        'published_at' => null,
    ]);
}

// ── Categories ──────────────────────────────────────────────────────────

test('admin can create a root and a child category with en name and generated slug', function () {
    $admin = catalogAdmin();

    Livewire::actingAs($admin)
        ->test(CategoriesComponent::class)
        ->call('startCreate')
        ->set('name.en', 'Halal Gourmet')
        ->set('name.ms', 'Gourmet Halal')
        ->set('name.vi', 'Ẩm thực halal cao cấp')
        ->set('commissionRate', '7.5')
        ->call('save')
        ->assertHasNoErrors();

    $root = Category::query()->where('slug', 'halal-gourmet')->firstOrFail();

    expect($root->getTranslation('name', 'en'))->toBe('Halal Gourmet')
        ->and($root->getTranslation('name', 'ms', false))->toBe('Gourmet Halal')
        ->and($root->getTranslation('name', 'vi', false))->toBe('Ẩm thực halal cao cấp')
        ->and($root->parent_id)->toBeNull()
        ->and((float) $root->commission_rate)->toBe(7.5);

    Livewire::actingAs($admin)
        ->test(CategoriesComponent::class)
        ->call('startCreate', $root->id)
        ->set('name.en', 'Snacks')
        ->call('save')
        ->assertHasNoErrors();

    $child = Category::query()->where('slug', 'snacks')->firstOrFail();

    expect($child->parent_id)->toBe($root->id)
        ->and($child->getTranslation('name', 'en'))->toBe('Snacks');
});

test('a products.moderate admin without finance.manage edits a category but cannot change its commission rate', function () {
    (new RoleSeeder)->run();
    $moderator = User::factory()->create(['two_factor_method' => 'email']);
    $moderator->assignRole('admin');
    $moderator->syncPermissions(['products.moderate']);
    $category = Category::factory()->create(['commission_rate' => '6.00']);

    $page = Livewire::actingAs($moderator->fresh())->test(CategoriesComponent::class)
        ->call('edit', $category->id)
        ->assertDontSee('Commission rate (%)')
        ->set('name.en', 'Renamed')
        ->call('save')
        ->assertHasNoErrors();

    expect($category->fresh()->getTranslation('name', 'en'))->toBe('Renamed');

    $page->call('edit', $category->id)
        ->set('commissionRate', '0')
        ->call('save')
        ->assertForbidden();

    expect($category->fresh()->commission_rate)->toBe('6.00');
});

test('adding a child under a depth-3 category is rejected', function () {
    $admin = catalogAdmin();

    $root = Category::factory()->create();
    $child = Category::factory()->create(['parent_id' => $root->id]);
    $leaf = Category::factory()->create(['parent_id' => $child->id]);

    // The "Add child" entry point refuses to open the form.
    Livewire::actingAs($admin)
        ->test(CategoriesComponent::class)
        ->call('startCreate', $leaf->id)
        ->assertHasErrors(['parent'])
        ->assertSet('formOpen', false);

    // And save re-checks depth even if the parent id is forced in.
    Livewire::actingAs($admin)
        ->test(CategoriesComponent::class)
        ->call('startCreate')
        ->set('parentId', $leaf->id)
        ->set('name.en', 'Too Deep')
        ->call('save')
        ->assertHasErrors(['parent']);

    expect(Category::count())->toBe(3);
});

test('reordering a category swaps positions within the parent', function () {
    $admin = catalogAdmin();

    $first = Category::factory()->create(['position' => 0]);
    $second = Category::factory()->create(['position' => 1]);

    Livewire::actingAs($admin)
        ->test(CategoriesComponent::class)
        ->call('move', $second->id, -1);

    expect($second->fresh()->position)->toBe(0)
        ->and($first->fresh()->position)->toBe(1);

    // Moving the top item further up is a no-op.
    Livewire::actingAs($admin)
        ->test(CategoriesComponent::class)
        ->call('move', $second->id, -1);

    expect($second->fresh()->position)->toBe(0);
});

test('attribute mapping syncs the category_attribute pivot', function () {
    $admin = catalogAdmin();

    $category = Category::factory()->create();
    $material = Attribute::create(['name' => ['en' => 'Material'], 'is_filterable' => true]);
    $colour = Attribute::create(['name' => ['en' => 'Colour'], 'is_filterable' => true]);

    Livewire::actingAs($admin)
        ->test(CategoriesComponent::class)
        ->call('edit', $category->id)
        ->set('selectedAttributeIds', [(string) $material->id, (string) $colour->id])
        ->call('save')
        ->assertHasNoErrors();

    expect($category->attributes()->pluck('attributes.id')->all())
        ->toEqualCanonicalizing([$material->id, $colour->id]);

    Livewire::actingAs($admin)
        ->test(CategoriesComponent::class)
        ->call('edit', $category->id)
        ->set('selectedAttributeIds', [(string) $colour->id])
        ->call('save')
        ->assertHasNoErrors();

    expect($category->attributes()->pluck('attributes.id')->all())->toBe([$colour->id]);
});

test('deleting a category is blocked while it has products or children, allowed when empty', function () {
    $admin = catalogAdmin();

    $withProduct = Category::factory()->create();
    Product::factory()->create(['category_id' => $withProduct->id]);

    Livewire::actingAs($admin)
        ->test(CategoriesComponent::class)
        ->call('delete', $withProduct->id);

    expect(Category::find($withProduct->id))->not->toBeNull();

    $parent = Category::factory()->create();
    $child = Category::factory()->create(['parent_id' => $parent->id]);

    Livewire::actingAs($admin)
        ->test(CategoriesComponent::class)
        ->call('delete', $parent->id);

    expect(Category::find($parent->id))->not->toBeNull();

    Livewire::actingAs($admin)
        ->test(CategoriesComponent::class)
        ->call('delete', $child->id);

    expect(Category::find($child->id))->toBeNull();
});

// ── Attributes ──────────────────────────────────────────────────────────

test('admin can create, rename, toggle, and delete an attribute and manage its values', function () {
    $admin = catalogAdmin();

    // Create — slug generated from the en name.
    Livewire::actingAs($admin)
        ->test(AttributesComponent::class)
        ->set('name.en', 'Material')
        ->set('name.ms', 'Bahan')
        ->set('name.vi', 'Chất liệu')
        ->call('create')
        ->assertHasNoErrors();

    $attribute = Attribute::query()->where('slug', 'material')->firstOrFail();

    expect($attribute->getTranslation('name', 'en'))->toBe('Material')
        ->and($attribute->getTranslation('name', 'ms', false))->toBe('Bahan')
        ->and($attribute->getTranslation('name', 'vi', false))->toBe('Chất liệu')
        ->and($attribute->is_filterable)->toBeTrue();

    // Value add — en required, ms optional.
    $component = Livewire::actingAs($admin)
        ->test(AttributesComponent::class)
        ->call('manageValues', $attribute->id)
        ->set('valueDraft.en', '')
        ->call('addValue')
        ->assertHasErrors(['valueDraft.en']);

    $component
        ->set('valueDraft.en', 'Cotton')
        ->set('valueDraft.ms', 'Kapas')
        ->set('valueDraft.vi', 'Cotton')
        ->call('addValue')
        ->assertHasNoErrors();

    $value = $attribute->values()->firstOrFail();

    expect($value->getTranslation('value', 'en'))->toBe('Cotton')
        ->and($value->getTranslation('value', 'ms', false))->toBe('Kapas')
        ->and($value->getTranslation('value', 'vi', false))->toBe('Cotton')
        ->and($value->position)->toBe(0);

    // Rename + filterable toggle.
    Livewire::actingAs($admin)
        ->test(AttributesComponent::class)
        ->call('edit', $attribute->id)
        ->set('editName.en', 'Fabric')
        ->call('update')
        ->assertHasNoErrors()
        ->call('toggleFilterable', $attribute->id);

    $attribute->refresh();

    expect($attribute->getTranslation('name', 'en'))->toBe('Fabric')
        ->and($attribute->is_filterable)->toBeFalse();

    // Remove value, then delete the attribute.
    Livewire::actingAs($admin)
        ->test(AttributesComponent::class)
        ->call('removeValue', $value->id)
        ->call('deleteAttribute', $attribute->id);

    expect(AttributeValue::find($value->id))->toBeNull()
        ->and(Attribute::find($attribute->id))->toBeNull();
});

// ── Brands ──────────────────────────────────────────────────────────────

test('admin can create, rename, toggle, and delete brands; deletion nulls product brand links', function () {
    $admin = catalogAdmin();

    Livewire::actingAs($admin)
        ->test(BrandsComponent::class)
        ->set('newName', 'Tefal')
        ->call('create')
        ->assertHasNoErrors();

    $brand = Brand::query()->where('slug', 'tefal')->firstOrFail();

    Livewire::actingAs($admin)
        ->test(BrandsComponent::class)
        ->call('toggleActive', $brand->id)
        ->call('edit', $brand->id)
        ->set('editName', 'Tefal Malaysia')
        ->call('update')
        ->assertHasNoErrors();

    $brand->refresh();

    expect($brand->is_active)->toBeFalse()
        ->and($brand->name)->toBe('Tefal Malaysia');

    // Delete with products — products keep selling, brand link nulled.
    $product = Product::factory()->create(['brand_id' => $brand->id]);

    Livewire::actingAs($admin)
        ->test(BrandsComponent::class)
        ->call('delete', $brand->id);

    expect(Brand::find($brand->id))->toBeNull()
        ->and($product->fresh()->brand_id)->toBeNull();
});

// ── Moderation ──────────────────────────────────────────────────────────

test('approving a pending product makes it live, stamps published_at, and notifies the owner', function () {
    Notification::fake();

    $admin = catalogAdmin();
    $product = catalogPendingProduct();
    $owner = $product->store->user;

    Livewire::actingAs($admin)
        ->test(ModerationComponent::class)
        ->call('approve', $product->id);

    $product->refresh();

    expect($product->status)->toBe(ProductStatus::Live)
        ->and($product->published_at)->not->toBeNull();

    Notification::assertSentTo(
        $owner,
        ProductModerationNotification::class,
        fn (ProductModerationNotification $notification) => $notification->action === 'approved'
            && $notification->product->is($product),
    );
});

test('the reject modal ids are server-set: the client cannot rewrite them (HB-G173)', function () {
    $product = catalogPendingProduct();

    Livewire::actingAs(catalogAdmin())
        ->test(ModerationComponent::class)
        ->call('startReject', $product->id)
        ->set('rejectIds', [$product->id.'x']);
})->throws(CannotUpdateLockedPropertyException::class);

test('rejecting requires a reason, then moves the product to draft and notifies the owner', function () {
    Notification::fake();

    $admin = catalogAdmin();
    $product = catalogPendingProduct();
    $owner = $product->store->user;

    $component = Livewire::actingAs($admin)
        ->test(ModerationComponent::class)
        ->call('startReject', $product->id)
        ->set('rejectReason', '')
        ->call('confirmReject')
        ->assertHasErrors(['rejectReason']);

    expect($product->fresh()->status)->toBe(ProductStatus::PendingReview);
    Notification::assertNothingSent();

    $component
        ->set('rejectReason', 'Images are blurry — re-shoot on a plain background.')
        ->call('confirmReject')
        ->assertHasNoErrors();

    expect($product->fresh()->status)->toBe(ProductStatus::Draft);

    Notification::assertSentTo(
        $owner,
        ProductModerationNotification::class,
        fn (ProductModerationNotification $notification) => $notification->action === 'rejected'
            && $notification->reason === 'Images are blurry — re-shoot on a plain background.',
    );
});

test('banning a pending product needs a reason, sets banned status and notifies the owner', function () {
    Notification::fake();

    $admin = catalogAdmin();
    $product = catalogPendingProduct();
    $owner = $product->store->user;

    Livewire::actingAs($admin)
        ->test(ModerationComponent::class)
        ->call('startBan', $product->id)
        ->set('rejectReason', '')
        ->call('confirmBan')
        ->assertHasErrors(['rejectReason'])
        ->set('rejectReason', 'Sells pork gelatine as halal.')
        ->call('confirmBan')
        ->assertHasNoErrors();

    expect($product->fresh()->status)->toBe(ProductStatus::Banned);

    Notification::assertSentTo(
        $owner,
        ProductModerationNotification::class,
        fn (ProductModerationNotification $notification) => $notification->action === 'banned'
            && $notification->reason === 'Sells pork gelatine as halal.',
    );
});

test('HBT-14: an admin takes a LIVE product down with a reason: off the storefront, checkout refuses it, seller told why', function () {
    Notification::fake();

    $admin = catalogAdmin();
    $product = Product::factory()->create(['status' => ProductStatus::Live]);
    $product->setTranslation('name', 'en', 'Zamzam Takedown Dates')->save();
    $buyer = User::factory()->create();
    $buyer->assignRole('buyer');
    app(CartService::class)->addItem($buyer, $product->variants->first(), 1);

    $this->get(route('product.show', $product))->assertOk();
    $this->get(route('search', ['q' => 'Zamzam Takedown']))->assertSee('Zamzam Takedown Dates');

    Livewire::actingAs($admin)
        ->test(ModerationComponent::class)
        ->set('tab', 'live')
        ->assertSee('Zamzam Takedown Dates')
        ->call('startBan', $product->id)
        ->set('rejectReason', 'Not halal: lard in the ingredients.')
        ->call('confirmBan')
        ->assertHasNoErrors()
        ->assertDontSee('Not halal: lard'); // modal closed

    expect($product->fresh()->status)->toBe(ProductStatus::Banned);

    // The acting admin is on the status change in the activity log.
    $log = Activity::query()
        ->where('subject_type', $product->getMorphClass())->where('subject_id', $product->id)
        ->latest('id')->first();
    expect($log->causer_id)->toBe($admin->id)
        ->and($log->attribute_changes['attributes']['status'])->toBe('banned');

    auth()->logout();
    $this->actingAs($buyer);
    $this->get(route('product.show', $product))->assertNotFound();
    $this->get(route('search', ['q' => 'Zamzam Takedown']))->assertOk()->assertDontSee('Zamzam Takedown Dates');
    expect(app(CheckoutService::class)->blockedLines($buyer)->first()->reason)
        ->toBe(__('An item in your cart is no longer available.'));

    Notification::assertSentTo(
        $product->store->user,
        ProductModerationNotification::class,
        fn (ProductModerationNotification $notification) => $notification->action === 'banned'
            && $notification->reason === 'Not halal: lard in the ingredients.',
    );
});

test('HBT-14: bulk ban on the live tab bans the ticked live rows and re-checks each id server side', function () {
    Notification::fake();

    $first = Product::factory()->create(['status' => ProductStatus::Live]);
    $second = Product::factory()->create(['status' => ProductStatus::Live]);
    $draft = Product::factory()->create(['status' => ProductStatus::Draft]);

    Livewire::actingAs(catalogAdmin())
        ->test(ModerationComponent::class)
        ->set('tab', 'live')
        ->set('selected', [(string) $first->id, (string) $second->id, (string) $draft->id])
        ->call('startBulkBan')
        ->set('rejectReason', 'Counterfeit halal logo.')
        ->call('confirmBan')
        ->assertSet('selected', []);

    expect($first->fresh()->status)->toBe(ProductStatus::Banned)
        ->and($second->fresh()->status)->toBe(ProductStatus::Banned)
        ->and($draft->fresh()->status)->toBe(ProductStatus::Draft);
});

test('HBT-14: lifting a ban returns the product to DRAFT, never live, and tells the seller to publish again', function () {
    Notification::fake();

    $banned = Product::factory()->create(['status' => ProductStatus::Banned]);
    $live = Product::factory()->create(['status' => ProductStatus::Live]);

    Livewire::actingAs(catalogAdmin())
        ->test(ModerationComponent::class)
        ->call('unban', $banned->id)
        ->call('unban', $live->id); // only a banned row can be unbanned

    expect($banned->fresh()->status)->toBe(ProductStatus::Draft)
        ->and($banned->fresh()->isLive())->toBeFalse()
        ->and($live->fresh()->status)->toBe(ProductStatus::Live);

    Notification::assertSentTo(
        $banned->store->user,
        ProductModerationNotification::class,
        fn (ProductModerationNotification $notification) => $notification->action === 'unbanned'
            && str_contains($notification->toArray($banned->store->user)['detail'], 'drafts'),
    );
    Notification::assertNotSentTo($live->store->user, ProductModerationNotification::class);
});

test('bulk approve takes every selected pending product live', function () {
    Notification::fake();

    $admin = catalogAdmin();
    $first = catalogPendingProduct();
    $second = catalogPendingProduct();

    Livewire::actingAs($admin)
        ->test(ModerationComponent::class)
        ->set('selected', [(string) $first->id, (string) $second->id])
        ->call('bulkApprove');

    expect($first->fresh()->status)->toBe(ProductStatus::Live)
        ->and($second->fresh()->status)->toBe(ProductStatus::Live);
});

// ── Access + rendering ──────────────────────────────────────────────────

test('catalog pages render for an admin', function () {
    $admin = catalogAdmin();

    $root = Category::factory()->create(['position' => 0]);
    Category::factory()->create(['parent_id' => $root->id, 'position' => 0]);
    Attribute::create(['name' => ['en' => 'Material'], 'is_filterable' => true]);
    Brand::factory()->create();
    catalogPendingProduct();
    Product::factory()->create(['status' => ProductStatus::Banned]);

    $this->actingAs($admin)->get(route('admin.catalog.categories'))->assertOk();
    $this->actingAs($admin)->get(route('admin.catalog.attributes'))->assertOk();
    $this->actingAs($admin)->get(route('admin.catalog.brands'))->assertOk();
    $this->actingAs($admin)->get(route('admin.catalog.moderation'))->assertOk();
});

test('the moderation page explains when product approval is off', function () {
    $admin = catalogAdmin();

    $this->actingAs($admin)
        ->get(route('admin.catalog.moderation'))
        ->assertOk()
        ->assertSee('Product approval is off');
});

test('non-admins get 403 on every catalog page and guests are sent to login', function () {
    (new RoleSeeder)->run();

    $user = User::factory()->create();
    $user->assignRole('buyer');

    foreach (['admin.catalog.categories', 'admin.catalog.attributes', 'admin.catalog.brands', 'admin.catalog.moderation'] as $routeName) {
        $this->actingAs($user)->get(route($routeName))->assertForbidden();
    }

    auth()->logout();

    $this->get(route('admin.catalog.categories'))->assertRedirect(route('admin.login'));
});

test('moderation table sorts safely, combines search with filters, shows the count and bulk-approves', function () {
    Notification::fake();
    $admin = catalogAdmin();
    $a = catalogPendingProduct();
    $b = catalogPendingProduct();
    $a->setTranslation('name', 'en', 'Alpha Dates')->save();
    $b->setTranslation('name', 'en', 'Beta Honey')->save();
    $a->forceFill(['updated_at' => now()->subDay()])->saveQuietly();
    $a->variants()->update(['price_sen' => 9000]);
    $b->variants()->update(['price_sen' => 1000]);

    $table = Livewire::actingAs($admin)->test(ModerationComponent::class)
        ->assertSee('Showing 1 to 2 of 2')
        ->assertSeeInOrder(['Alpha Dates', 'Beta Honey'])
        ->call('sortBy', 'price')->assertSeeInOrder(['Beta Honey', 'Alpha Dates'])
        ->assertSeeHtml('aria-sort="ascending"')
        ->call('sortBy', 'price')->assertSeeInOrder(['Alpha Dates', 'Beta Honey'])
        ->assertSeeHtml('aria-sort="descending"')
        ->call('sortBy', 'unknown')->assertSet('sort', 'price')
        ->set('sort', 'unknown')->set('direction', 'invalid')->assertSee('Alpha Dates')
        ->set('search', 'honey')->set('store', (string) $b->store_id)
        ->assertSee('Beta Honey')->assertDontSee('Alpha Dates')->assertSee('Showing 1 to 1 of 1')
        ->set('store', (string) $a->store_id)->assertDontSee('Showing 0 to 0')->assertSee('Queue clear');

    $table->set('search', '')->set('store', '')->set('selectPage', true)->assertCount('selected', 2)
        ->call('bulkApprove')->assertSet('selected', []);

    expect($a->fresh()->status)->toBe(ProductStatus::Live)->and($b->fresh()->status)->toBe(ProductStatus::Live);
});

test('HBT-14 gate: the shared reason modal runs only the action it was opened for', function () {
    Notification::fake();

    $pending = catalogPendingProduct();
    $live = Product::factory()->create(['status' => ProductStatus::Live]);

    // Reject opened, ban confirmed: nothing is banned.
    Livewire::actingAs(catalogAdmin())
        ->test(ModerationComponent::class)
        ->call('startReject', $pending->id)
        ->set('rejectReason', 'Blurry photos, re-shoot please.')
        ->call('confirmBan')
        ->assertSet('reasonFor', 'reject');

    // Ban opened (pending or live), reject confirmed: nothing is rejected.
    Livewire::actingAs(catalogAdmin())
        ->test(ModerationComponent::class)
        ->call('startBan', $pending->id)
        ->set('rejectReason', 'Not halal.')
        ->call('confirmReject')
        ->call('startBan', $live->id)
        ->set('rejectReason', 'Not halal.')
        ->call('confirmReject');

    expect($pending->fresh()->status)->toBe(ProductStatus::PendingReview)
        ->and($live->fresh()->status)->toBe(ProductStatus::Live);
    Notification::assertNothingSent();
});

test('HBT-14 gate: switching tab drops the selection and any open reason modal', function () {
    Notification::fake();

    $pending = catalogPendingProduct();

    Livewire::actingAs(catalogAdmin())
        ->test(ModerationComponent::class)
        ->set('selected', [(string) $pending->id])
        ->call('startBulkBan')
        ->assertSet('rejectOpen', true)
        ->set('tab', 'live')
        ->assertSet('selected', [])
        ->assertSet('rejectOpen', false)
        ->assertSet('rejectIds', [])
        ->set('rejectReason', 'Not halal.')
        ->call('confirmBan')
        ->call('startBulkBan')
        ->assertSet('rejectOpen', false);

    expect($pending->fresh()->status)->toBe(ProductStatus::PendingReview);
    Notification::assertNothingSent();
});

test('HBT-14 gate: two admins on one product: one ban, one unban, one notice each, reject wins over a late ban', function () {
    Notification::fake();

    $live = Product::factory()->create(['status' => ProductStatus::Live]);
    $pending = catalogPendingProduct();

    $first = Livewire::actingAs(catalogAdmin())->test(ModerationComponent::class)->set('tab', 'live')
        ->call('startBan', $live->id)->set('rejectReason', 'Counterfeit logo.');
    $second = Livewire::actingAs(catalogAdmin())->test(ModerationComponent::class)->set('tab', 'live')
        ->call('startBan', $live->id)->set('rejectReason', 'Counterfeit logo.');
    $first->call('confirmBan');
    $second->call('confirmBan')->assertDispatched('toast', message: __('Nothing to ban.'));

    $first->call('unban', $live->id);
    $second->call('unban', $live->id)->assertDispatched('toast', message: __('Nothing to unban.'));

    // Admin A opens Ban on a pending row; admin B rejects it first: A's ban skips the draft.
    $banner = Livewire::actingAs(catalogAdmin())->test(ModerationComponent::class)
        ->call('startBan', $pending->id)->set('rejectReason', 'Not halal.');
    Livewire::actingAs(catalogAdmin())->test(ModerationComponent::class)
        ->call('startReject', $pending->id)->set('rejectReason', 'Fix the photos.')->call('confirmReject');
    $banner->call('confirmBan')->assertDispatched('toast', message: __('Nothing to ban.'));

    expect($live->fresh()->status)->toBe(ProductStatus::Draft)
        ->and($pending->fresh()->status)->toBe(ProductStatus::Draft);

    $actions = fn (Product $p) => Notification::sent($p->store->user, ProductModerationNotification::class)
        ->map(fn ($n) => $n->action)->sort()->values()->all();
    expect($actions($live))->toBe(['banned', 'unbanned'])
        ->and($actions($pending))->toBe(['rejected']);

    // Unban is logged against the acting admin, like the ban.
    $log = Activity::query()->where('subject_type', $live->getMorphClass())->where('subject_id', $live->id)
        ->latest('id')->first();
    expect($log->causer_id)->not->toBeNull()
        ->and($log->attribute_changes['attributes']['status'])->toBe('draft');
});

test('HBT-14 gate: the ban reason is escaped in the mail and shown escaped in the seller notifications', function () {
    (new RoleSeeder)->run();
    $owner = User::factory()->create();
    $owner->assignRole('seller');
    $product = Product::factory()->create([
        'status' => ProductStatus::Banned,
        'store_id' => Store::factory()->approved()->create(['user_id' => $owner->id])->id,
    ]);
    $reason = '<script>alert(1)</script> [click](https://evil.example)';

    $html = (string) (new ProductModerationNotification($product, 'banned', $reason))->toMail($owner)->render();
    expect($html)->not->toContain('<script>alert(1)</script>')
        ->and($html)->toContain('&lt;script&gt;');

    $owner->notify(new ProductModerationNotification($product, 'banned', $reason));
    $page = $this->actingAs($owner)->get(route('seller.notifications'))->assertOk()->getContent();
    expect($page)->toContain(e(__('Reason: :reason', ['reason' => $reason])))
        ->and($page)->not->toContain('<script>alert(1)</script>');
});
