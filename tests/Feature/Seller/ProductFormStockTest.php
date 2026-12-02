<?php

use App\Enums\StockMovementType;
use App\Livewire\Seller\Products\BulkImport;
use App\Livewire\Seller\Products\Form;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\User;
use App\Services\StockService;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/**
 * HB-G202: the seller form and bulk import change stock through StockService,
 * under the variant row lock checkout takes, and as a change from what the
 * seller saw. A sale made while the form is open is never written over.
 */
beforeEach(function () {
    $this->seed(RoleSeeder::class);
});

function stockSeller(): User
{
    $seller = User::factory()->create();
    $seller->assignRole('seller');
    Store::factory()->approved()->create(['user_id' => $seller->id]);

    return $seller;
}

/** What CheckoutService does to stock when an order is placed. */
function sellThree($variant): void
{
    DB::transaction(fn () => app(StockService::class)->apply($variant->fresh(), -3, StockMovementType::Sale, 'ORDER-X'));
}

test('a price-only save does not undo a sale made while the form was open', function () {
    $seller = stockSeller();
    $product = Product::factory()->create(['store_id' => $seller->store->id]);
    $variant = $product->variants->first();
    $variant->update(['stock' => 10]);

    $form = Livewire::actingAs($seller)->test(Form::class, ['product' => $product]);
    sellThree($variant);

    $form->set('price', '9999.00')->call('saveDraft')->assertHasNoErrors();

    expect($variant->fresh()->stock)->toBe(7)
        ->and(StockMovement::where('type', StockMovementType::Adjustment)->count())->toBe(0);
});

test('a stock change is applied on top of a sale made while the form was open, with a movement row', function () {
    $seller = stockSeller();
    $product = Product::factory()->create(['store_id' => $seller->store->id]);
    $variant = $product->variants->first();
    $variant->update(['stock' => 10]);

    $form = Livewire::actingAs($seller)->test(Form::class, ['product' => $product]);
    sellThree($variant);

    $form->set('stock', '15')->call('saveDraft')->assertHasNoErrors();

    $movement = StockMovement::where('type', StockMovementType::Adjustment)->sole();

    expect($variant->fresh()->stock)->toBe(12)
        ->and($movement->qty_delta)->toBe(5)
        ->and($movement->balance_after)->toBe(12);
});

test('saving twice without a reload applies the stock change once', function () {
    $seller = stockSeller();
    $product = Product::factory()->create(['store_id' => $seller->store->id]);
    $variant = $product->variants->first();
    $variant->update(['stock' => 10]);

    $form = Livewire::actingAs($seller)->test(Form::class, ['product' => $product]);
    $form->set('stock', '15')->call('saveDraft')->assertHasNoErrors();
    $form->call('saveDraft')->assertHasNoErrors();

    expect($variant->fresh()->stock)->toBe(15)
        ->and(StockMovement::where('type', StockMovementType::Adjustment)->count())->toBe(1);
});

test('lowering stock by more than is left stops at zero', function () {
    $seller = stockSeller();
    $product = Product::factory()->create(['store_id' => $seller->store->id]);
    $variant = $product->variants->first();
    $variant->update(['stock' => 10]);

    $form = Livewire::actingAs($seller)->test(Form::class, ['product' => $product]);
    sellThree($variant);

    $form->set('stock', '1')->call('saveDraft')->assertHasNoErrors();

    expect($variant->fresh()->stock)->toBe(0);
});

test('a matrix save keeps sales made while the form was open', function () {
    $seller = stockSeller();
    $product = Product::factory()->withVariants(colour: 2, size: 1)->create(['store_id' => $seller->store->id]);
    $product->variants()->update(['stock' => 10]);
    $sold = $product->variants()->firstOrFail();

    $form = Livewire::actingAs($seller)->test(Form::class, ['product' => $product]);
    sellThree($sold);

    $form->call('saveDraft')->assertHasNoErrors();

    expect($sold->fresh()->stock)->toBe(7);
});

test('the seller loaded stock cannot be changed from the browser', function () {
    $seller = stockSeller();
    $product = Product::factory()->create(['store_id' => $seller->store->id]);

    Livewire::actingAs($seller)->test(Form::class, ['product' => $product])
        ->set('loadedStock', []);
})->throws(CannotUpdateLockedPropertyException::class);

test('saving the form locks the variant rows, like checkout', function () {
    expect(DB::connection()->getDriverName())->toBe('mysql'); // lockForUpdate compiles to nothing on SQLite

    $seller = stockSeller();
    $product = Product::factory()->create(['store_id' => $seller->store->id]);
    $form = Livewire::actingAs($seller)->test(Form::class, ['product' => $product])->set('stock', '20');

    $locked = [];
    DB::listen(function ($query) use (&$locked) {
        if (str_contains(strtolower($query->sql), 'for update')) {
            $locked[] = $query->sql;
        }
    });

    $form->call('saveDraft')->assertHasNoErrors();

    expect(collect($locked)->contains(fn (string $sql) => str_contains($sql, '`product_variants`')))->toBeTrue();
});

test('bulk import records the opening stock as a movement', function () {
    $seller = stockSeller();
    $category = Category::factory()->create();

    Livewire::actingAs($seller)->test(BulkImport::class)
        ->set('csv', UploadedFile::fake()->createWithContent('p.csv', "name_en,category_id,price_rm,stock\nTee,{$category->id},10.00,40\n"))
        ->call('import')
        ->assertSet('result.created', 1);

    $variant = Product::where('store_id', $seller->store->id)->sole()->variants->sole();
    $movement = StockMovement::where('product_variant_id', $variant->id)->sole();

    expect($variant->stock)->toBe(40)
        ->and($movement->type)->toBe(StockMovementType::Adjustment)
        ->and($movement->qty_delta)->toBe(40);
});
