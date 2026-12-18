<?php

namespace App\Livewire\Seller\Products;

use App\Enums\ProductStatus;
use App\Exceptions\ProductPublishBlockedException;
use App\Livewire\Concerns\CurrentStore;
use App\Livewire\Concerns\WithTable;
use App\Models\Category;
use App\Models\Product;
use App\Services\ProductWriteService;
use App\Support\JsonSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Seller products index (docs/07 §A3) — store-scoped datagrid with
 * status/category/low-stock filters, name/SKU search, row + bulk actions.
 */
#[Layout('layouts.seller')]
class Index extends Component
{
    use CurrentStore, WithTable;

    public const PER_PAGE = 20;

    public const LOW_STOCK_THRESHOLD = 5;

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: null)]
    public ?int $category = null;

    #[Url(as: 'low_stock', except: false)]
    public bool $lowStock = false;

    protected function tableFilters(): array
    {
        return ['status', 'category', 'lowStock'];
    }

    protected function tableSorts(): array
    {
        return ['product' => 'name->en', 'variants' => 'variants_count', 'sold' => 'sold_count', 'status' => 'status', 'updated' => 'updated_at'];
    }

    protected function tableDefaultOrder(): array
    {
        return ['updated_at' => 'desc'];
    }

    public function duplicate(int $productId): void
    {
        $product = $this->ownProduct($productId)->load(['options.values', 'variants']);

        // HBT-14: a copy would bring a banned listing back as a fresh draft without the admin lifting the ban.
        if ($product->status === ProductStatus::Banned) {
            $this->dispatch('toast', message: __('This product is banned. Ask an admin to lift the ban.'));

            return;
        }

        DB::transaction(function () use ($product) {
            $copy = $product->replicate(['slug', 'sold_count', 'rating_avg', 'rating_count', 'published_at', 'deleted_at']);
            $copy->status = ProductStatus::Draft;
            $copy->sold_count = 0;
            $copy->rating_avg = 0;
            $copy->rating_count = 0;
            $copy->published_at = null;
            $copy->slug = null;

            $copy->setTranslation('name', 'en', $product->getTranslation('name', 'en').' (copy)');

            $nameMs = $product->getTranslation('name', 'ms', false);

            if ($nameMs !== null && $nameMs !== '') {
                $copy->setTranslation('name', 'ms', $nameMs.' (copy)');
            }

            $copy->save();

            // Rebuild the option tree, remembering old → new value ids.
            $valueIdMap = [];

            foreach ($product->options as $option) {
                $newOption = $copy->options()->create(['name' => $option->name, 'position' => $option->position]);

                foreach ($option->values as $value) {
                    $newValue = $newOption->values()->create(['value' => $value->value, 'position' => $value->position]);
                    $valueIdMap[$value->id] = $newValue->id;
                }
            }

            foreach ($product->variants as $variant) {
                $copy->variants()->create([
                    'sku' => $variant->sku,
                    'options_label' => $variant->options_label,
                    'option_value_ids' => $variant->option_value_ids === null
                        ? null
                        : array_values(array_map(fn (int $id) => $valueIdMap[$id], $variant->option_value_ids)),
                    'price_sen' => $variant->price_sen,
                    'sale_price_sen' => $variant->sale_price_sen,
                    'sale_starts_at' => $variant->sale_starts_at,
                    'sale_ends_at' => $variant->sale_ends_at,
                    'stock' => $variant->stock,
                    'is_default' => $variant->is_default,
                    'position' => $variant->position,
                ]);
            }
        });

        $this->dispatch('toast', message: __('Duplicated as a draft. Images are not copied — add them to the new product.'));
    }

    public function delist(int $productId): void
    {
        try {
            app(ProductWriteService::class)->delist($this->ownProduct($productId));
        } catch (InvalidArgumentException) {
            return;
        }

        $this->dispatch('toast', message: __('Product delisted'));
    }

    public function relist(int $productId): void
    {
        $product = $this->ownProduct($productId);

        try {
            // H-6: the service runs the same halal gate as the product form —
            // a rule enforced at one call site is not a rule.
            app(ProductWriteService::class)->relist($product);
        } catch (InvalidArgumentException) {
            return;
        } catch (ProductPublishBlockedException $e) {
            $this->dispatch('toast', message: $e->getMessage());

            return;
        }

        $this->dispatch('toast', message: $product->status === ProductStatus::PendingReview
            ? __('Submitted for review — it goes live once approved.')
            : __('Product relisted'));
    }

    public function bulkDelist(): void
    {
        $products = $this->selectedProducts()->where('status', ProductStatus::Live)->get();

        foreach ($products as $product) {
            $product->update(['status' => ProductStatus::Delisted]);
        }

        $this->clearSelection();

        $this->dispatch('toast', message: trans_choice('{1}:count product delisted|[2,*]:count products delisted', $products->count(), ['count' => $products->count()]));
    }

    /** Drafts only — anything else stays untouched. */
    public function bulkDelete(): void
    {
        $products = $this->selectedProducts()->where('status', ProductStatus::Draft)->get();

        foreach ($products as $product) {
            $product->delete();
        }

        $this->clearSelection();
        $this->resetPage();

        $this->dispatch('toast', message: trans_choice('{1}:count draft deleted|[2,*]:count drafts deleted', $products->count(), ['count' => $products->count()]));
    }

    public function render()
    {
        return view('livewire.seller.products.index', [
            'products' => $this->results(),
            'statuses' => ProductStatus::cases(),
            'categoryOptions' => $this->categoryOptions(),
            'lowStockThreshold' => self::LOW_STOCK_THRESHOLD,
        ])->title(__('Products'));
    }

    private function results(): LengthAwarePaginator
    {
        return $this->query()->paginate($this->tablePageSize());
    }

    private function query(): Builder
    {
        $query = Product::query()
            ->where('store_id', $this->currentStore()->id)
            ->with(['media', 'variants'])
            ->withCount('variants');

        if ($this->status !== '' && ProductStatus::tryFrom($this->status) !== null) {
            $query->where('status', $this->status);
        }

        if ($this->category !== null) {
            $category = Category::find($this->category);

            if ($category !== null) {
                $query->whereIn('category_id', $category->descendantIds());
            }
        }

        if ($this->lowStock) {
            $query->whereHas('variants', fn (Builder $variants) => $variants->where('stock', '<', self::LOW_STOCK_THRESHOLD));
        }

        $term = trim($this->search);

        if ($term !== '') {
            $query->where(function (Builder $q) use ($term) {
                // M-19: `name` is a translatable JSON column, so a bare LIKE is
                // case-SENSITIVE on MySQL and a seller searching their own
                // catalogue in lowercase got nothing. `sku` is plain VARCHAR and
                // always matched, which hid it.
                $like = JsonSearch::pattern($term);

                $q->whereRaw(JsonSearch::clause('name'), [$like])
                    // sku is plain VARCHAR so collation is not its problem, but an
                    // unescaped needle is: typing "%" returned the whole catalogue.
                    ->orWhereHas('variants', fn (Builder $variants) => $variants->whereRaw(JsonSearch::clause('sku'), [$like]));
            });
        }

        return $this->sortTable($query);
    }

    private function ownProduct(int $productId): Product
    {
        return Product::query()
            ->where('store_id', $this->currentStore()->id)
            ->findOrFail($productId);
    }

    private function selectedProducts(): Builder
    {
        return Product::query()
            ->where('store_id', $this->currentStore()->id)
            ->whereIn('id', $this->selectedIds());
    }

    /** @return array<int, string> flattened 3-level tree with depth markers */
    private function categoryOptions(): array
    {
        $byParent = Category::query()
            ->active()
            ->orderBy('position')
            ->get()
            ->groupBy(fn (Category $category) => $category->parent_id ?? 0);

        $options = [];

        $walk = function (int $parentId, int $depth) use (&$walk, $byParent, &$options) {
            foreach ($byParent->get($parentId, collect()) as $category) {
                $options[$category->id] = str_repeat('— ', $depth).$category->getTranslation('name', app()->getLocale());
                $walk($category->id, $depth + 1);
            }
        };

        $walk(0, 0);

        return $options;
    }
}
