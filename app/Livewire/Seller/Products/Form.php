<?php

namespace App\Livewire\Seller\Products;

use App\Enums\ProductCondition;
use App\Enums\ProductStatus;
use App\Enums\StockMovementType;
use App\Enums\TaxClass;
use App\Livewire\Concerns\CurrentStore;
use App\Models\Attribute;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\ProductVariant;
use App\Services\MarketplaceLinkResolver;
use App\Services\ProductPublishPolicy;
use App\Services\StockService;
use App\Settings\ModerationSettings;
use App\Support\CatalogOptions;
use App\Support\ContentLocales;
use App\Support\DisplayTime;
use App\Support\HtmlSanitizer;
use App\Support\RinggitInput;
use App\Support\UploadName;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Product create/edit — single page with sections (docs/07 §A4).
 * The variant matrix lives in $optionGroups + $matrix; on save the matrix is
 * reconciled against existing variants by sorted option_value_ids: matching
 * combos are updated, new combos created, removed combos deleted — unless the
 * variant has order history, which blocks the save (delist instead).
 */
#[Layout('layouts.seller')]
class Form extends Component
{
    use CurrentStore, WithFileUploads;

    public const MAX_IMAGES = 9;

    public const MAX_OPTION_GROUPS = 2;

    /** One link per platform is all the schema allows, so the list cannot usefully be longer. */
    public const MAX_MARKETPLACE_LINKS = 6;

    #[Locked]
    public ?int $productId = null;

    // ── Basics ─────────────────────────────────────────────────────────
    /** @var array{en: string, ms: string, vi: string} */
    public array $name = ['en' => '', 'ms' => '', 'vi' => ''];

    /** @var array{en: string, ms: string, vi: string} */
    public array $description = ['en' => '', 'ms' => '', 'vi' => ''];

    public ?int $categoryTop = null;

    public ?int $categoryChild = null;

    public ?int $categoryLeaf = null;

    public ?int $brandId = null;

    public string $condition = 'new';

    /** Tax class — drives SST only when the store is SST-registered (TaxService). */
    public string $taxClass = 'exempt';

    /** Selected attribute-value ids for faceted search (M1.3). */
    public array $attributeValueIds = [];

    /**
     * Client-writable (entangled), so the shape is checked before any query or
     * sync: digits only, a real value, no repeats (SEC-32). Never cast junk
     * into an id: intval('abc') is 0, intval([5]) is 1, a wrong write.
     */
    private function attributeRules(): array
    {
        // Over the cap, every id is skipped: one exists lookup per id (and the
        // O(n²) distinct check) never runs on a huge list (HB-G238).
        $tooMany = Rule::excludeIf(fn () => count($this->attributeValueIds) > self::MAX_ATTRIBUTE_VALUES);

        return [
            'attributeValueIds' => ['array', 'max:'.self::MAX_ATTRIBUTE_VALUES],
            'attributeValueIds.*' => [$tooMany, 'integer', 'min:1', 'distinct', 'exists:attribute_values,id'],
        ];
    }

    /**
     * HB-G238: most ticks one product may carry. Live had no attributes at all
     * on 2026-11-24 (read 16:08), so no real count to double: 100 covers ten
     * attributes of ten values each, ticked in full.
     */
    private const MAX_ATTRIBUTE_VALUES = 100;

    /** Trust/detail metafields keyed by definition key (M2.7). */
    public array $metafields = [];

    // ── Images ─────────────────────────────────────────────────────────
    /** @var array<int, TemporaryUploadedFile> */
    public array $newImages = [];

    /**
     * Uploads dropped on arrival because they aren't images, keyed by the slot
     * they arrived in — held so the save can name them (see updatedNewImages).
     *
     * @var array<int, string>
     */
    #[Locked]
    public array $rejectedImages = [];

    /** One optional product video (mp4/webm, ≤30MB) — singleFile collection. */
    public ?TemporaryUploadedFile $newVideo = null;

    // ── Variations ─────────────────────────────────────────────────────
    public bool $hasVariations = false;

    // Single-variant inputs (variations OFF) — RM strings, integer-sen conversion only.
    public string $price = '';

    public string $salePrice = '';

    public string $stock = '0';

    /**
     * Stock per variant id as the form loaded it (HB-G202). A save applies the
     * seller's change from this, so a sale made while the form is open stays.
     *
     * @var array<int, int>
     */
    #[Locked]
    public array $loadedStock = [];

    /**
     * Stock this save wrote per variant id; becomes $loadedStock only once the
     * save commits, so a second save without a reload changes nothing.
     *
     * @var array<int, int>
     */
    private array $savedStock = [];

    public string $sku = '';

    /** @var array<int, array{name: string, values: array<int, string>, draft: string}> */
    public array $optionGroups = [];

    /**
     * Seller-pasted outbound links: a URL and the title the shopper reads.
     *
     * The PLATFORM is never captured here — it is derived from the host by
     * MarketplaceLinkResolver, so a seller cannot title a link "Shopee" and have
     * it count as a verified Shopee link. The title is free text and is only
     * ever rendered as text.
     *
     * @var array<int, array{url: string, title: string}>
     */
    public array $marketplaceLinks = [];

    public bool $marketplaceLinksAlwaysVisible = false;

    /** @var array<string, array{label: string, price: string, sale_price: string, stock: string, sku: string, variant_id: int|null}> keyed by joined value indexes */
    public array $matrix = [];

    /** @var array<string, TemporaryUploadedFile|null> per-combination image uploads */
    public array $matrixImages = [];

    public string $bulkPrice = '';

    public string $bulkSalePrice = '';

    public string $bulkStock = '';

    // ── Sale schedule (applies to every variant that has a sale price) ──
    public string $saleStartsAt = '';

    public string $saleEndsAt = '';

    // ── Shipping ───────────────────────────────────────────────────────
    public ?int $weightGrams = null;

    public ?int $lengthMm = null;

    public ?int $widthMm = null;

    public ?int $heightMm = null;

    public bool $codEnabled = true;

    public function mount(?Product $product = null): void
    {
        if ($product === null || ! $product->exists) {
            return;
        }

        $this->authorizeStore($product->store_id);
        $this->productId = $product->id;
        $this->fillFromProduct($product);
    }

    // ── Option groups + matrix ─────────────────────────────────────────

    public function updatedHasVariations(bool $value): void
    {
        if ($value && $this->optionGroups === []) {
            $this->addOptionGroup();
        }

        $this->regenerateMatrix();
    }

    public function updated(string $property): void
    {
        if (str_starts_with($property, 'optionGroups')) {
            $this->regenerateMatrix();
        }
    }

    public function addOptionGroup(): void
    {
        if (count($this->optionGroups) >= self::MAX_OPTION_GROUPS) {
            return;
        }

        $this->optionGroups[] = ['name' => '', 'values' => [], 'draft' => ''];
    }

    public function removeOptionGroup(int $index): void
    {
        unset($this->optionGroups[$index]);
        $this->optionGroups = array_values($this->optionGroups);
        $this->regenerateMatrix();
    }

    public function addMarketplaceLink(): void
    {
        if (count($this->marketplaceLinks) >= self::MAX_MARKETPLACE_LINKS) {
            return;
        }

        $this->marketplaceLinks[] = ['url' => '', 'title' => ''];
    }

    public function removeMarketplaceLink(int $index): void
    {
        unset($this->marketplaceLinks[$index]);
        $this->marketplaceLinks = array_values($this->marketplaceLinks);
    }

    public function addOptionValue(int $groupIndex): void
    {
        if (! isset($this->optionGroups[$groupIndex])) {
            return;
        }

        $value = trim($this->optionGroups[$groupIndex]['draft']);
        $this->optionGroups[$groupIndex]['draft'] = '';

        if ($value === '') {
            return;
        }

        $exists = collect($this->optionGroups[$groupIndex]['values'])
            ->contains(fn (string $existing) => mb_strtolower($existing) === mb_strtolower($value));

        if (! $exists) {
            $this->optionGroups[$groupIndex]['values'][] = $value;
        }

        $this->regenerateMatrix();
    }

    public function removeOptionValue(int $groupIndex, int $valueIndex): void
    {
        unset($this->optionGroups[$groupIndex]['values'][$valueIndex]);
        $this->optionGroups[$groupIndex]['values'] = array_values($this->optionGroups[$groupIndex]['values']);
        $this->regenerateMatrix();
    }

    /**
     * Rebuild the cartesian matrix from current groups/values, carrying
     * previous row data over by combination label.
     */
    public function regenerateMatrix(): void
    {
        $groups = array_values(array_filter(
            array_map(fn (array $group) => array_values($group['values']), $this->optionGroups),
            fn (array $values) => $values !== [],
        ));

        if (! $this->hasVariations || $groups === []) {
            $this->matrix = [];

            return;
        }

        $previousByLabel = collect($this->matrix)->keyBy('label');
        $matrix = [];

        foreach ($this->combinations($groups) as $combo) {
            $key = implode('-', array_column($combo, 'index'));
            $label = implode(' / ', array_column($combo, 'value'));
            $previous = $previousByLabel->get($label);

            $matrix[$key] = [
                'label' => $label,
                'price' => $previous['price'] ?? '',
                'sale_price' => $previous['sale_price'] ?? '',
                'stock' => $previous['stock'] ?? '0',
                'sku' => $previous['sku'] ?? '',
                'variant_id' => $previous['variant_id'] ?? null,
            ];
        }

        $this->matrix = $matrix;
    }

    public function applyPriceToAll(): void
    {
        $this->applyToAllRows('price', $this->bulkPrice);
    }

    public function applySalePriceToAll(): void
    {
        $this->applyToAllRows('sale_price', $this->bulkSalePrice);
    }

    public function applyStockToAll(): void
    {
        $this->applyToAllRows('stock', $this->bulkStock);
    }

    // ── Category cascader ──────────────────────────────────────────────

    public function updatedCategoryTop(): void
    {
        $this->categoryChild = null;
        $this->categoryLeaf = null;
    }

    public function updatedCategoryChild(): void
    {
        $this->categoryLeaf = null;
    }

    // ── Images ─────────────────────────────────────────────────────────

    /**
     * The thumbnail strip calls temporaryUrl() on every pending upload, and
     * Livewire throws for anything outside preview_mimes — so a non-image
     * renamed .jpg used to 500 this very re-render instead of showing an error
     * (C12). Such a file can never pass the 'image' rule either, so drop it on
     * arrival and remember it for the save.
     */
    public function updatedNewImages(): void
    {
        $this->rejectedImages = [];

        foreach ($this->newImages as $index => $file) {
            if (! $file->isPreviewable()) {
                $this->rejectedImages[$index] = $file->getClientOriginalName();
            }
        }

        if ($this->rejectedImages === []) {
            return;
        }

        $this->newImages = array_values(array_diff_key($this->newImages, $this->rejectedImages));
        $this->addRejectedImageErrors();
    }

    private function addRejectedImageErrors(): void
    {
        foreach ($this->rejectedImages as $index => $name) {
            $this->addError("newImages.{$index}", __('":name" is not an image file.', ['name' => $name]));
        }
    }

    public function removeNewImage(int $index): void
    {
        unset($this->newImages[$index]);
        $this->newImages = array_values($this->newImages);
    }

    public function moveNewImage(int $index, int $direction): void
    {
        $target = $index + ($direction < 0 ? -1 : 1);

        if (! isset($this->newImages[$index]) || ! isset($this->newImages[$target])) {
            return;
        }

        [$this->newImages[$index], $this->newImages[$target]] = [$this->newImages[$target], $this->newImages[$index]];
    }

    public function removeMedia(int $mediaId): void
    {
        $this->loadedProduct()?->media()
            ->where('collection_name', 'images')
            ->find($mediaId)
            ?->delete();
    }

    public function removeNewVideo(): void
    {
        $this->newVideo = null;
    }

    public function removeExistingVideo(): void
    {
        $this->loadedProduct()?->clearMediaCollection('videos');
    }

    public function moveMedia(int $mediaId, int $direction): void
    {
        $product = $this->loadedProduct();

        if ($product === null) {
            return;
        }

        $ids = $product->media()
            ->where('collection_name', 'images')
            ->orderBy('order_column')
            ->pluck('id')
            ->all();

        $index = array_search($mediaId, $ids, true);
        $target = $index === false ? false : $index + ($direction < 0 ? -1 : 1);

        if ($index === false || ! isset($ids[$target])) {
            return;
        }

        [$ids[$index], $ids[$target]] = [$ids[$target], $ids[$index]];

        Media::setNewOrder($ids);
    }

    // ── Save ───────────────────────────────────────────────────────────

    public function saveDraft(): void
    {
        $this->save(ProductStatus::Draft);
    }

    public function publish(): void
    {
        $status = app(ModerationSettings::class)->require_product_approval
            ? ProductStatus::PendingReview
            : ProductStatus::Live;

        $this->save($status, publishing: true);
    }

    public function render()
    {
        $editing = $this->productId !== null;

        return view('livewire.seller.products.form', [
            'editing' => $editing,
            // Pick-lists come from one cached read of plain arrays (CatalogOptions).
            'topCategories' => CatalogOptions::childrenOf(null),
            'childCategories' => $this->categoryTop ? CatalogOptions::childrenOf($this->categoryTop) : [],
            'leafCategories' => $this->categoryChild ? CatalogOptions::childrenOf($this->categoryChild) : [],
            'brands' => CatalogOptions::brands(),
            'conditions' => ProductCondition::cases(),
            'existingMedia' => $this->loadedProduct()?->media()->where('collection_name', 'images')->orderBy('order_column')->get() ?? collect(),
            'existingVideo' => $this->loadedProduct()?->getFirstMedia('videos'),
            'requireApproval' => app(ModerationSettings::class)->require_product_approval,
            'maxImages' => self::MAX_IMAGES,
        ])->title($editing ? __('Edit product') : __('Add product'));
    }

    private function save(ProductStatus $status, bool $publishing = false): void
    {
        $this->validateForm($publishing);

        $product = DB::transaction(function () use ($status) {
            $store = $this->currentStore();

            $product = $this->productId !== null
                ? Product::query()->where('store_id', $store->id)->lockForUpdate()->findOrFail($this->productId)
                : new Product(['store_id' => $store->id]);

            if ($product->status === ProductStatus::Banned) {
                throw ValidationException::withMessages([
                    'status' => __('This product is banned. Ask an admin to lift the ban.'),
                ]);
            }

            $product->fill([
                'category_id' => $this->selectedCategoryId(),
                'brand_id' => $this->brandId,
                'condition' => $this->condition,
                'tax_class' => $this->taxClass,
                'status' => $status,
                'weight_grams' => $this->weightGrams,
                'length_mm' => $this->lengthMm,
                'width_mm' => $this->widthMm,
                'height_mm' => $this->heightMm,
                'cod_enabled' => $this->codEnabled,
                'marketplace_links_always_visible' => $this->marketplaceLinksAlwaysVisible,
            ]);

            if ($status === ProductStatus::Live) {
                $reason = app(ProductPublishPolicy::class)->blockedReason($product);

                if ($reason !== null) {
                    throw ValidationException::withMessages(['halalGate' => $reason]);
                }
            }

            if ($status === ProductStatus::Live && $product->published_at === null) {
                $product->published_at = now();
            }

            $this->applyTranslations($product);

            $product->save();

            $product->attributeValues()->sync($this->attributeValueIds); // validated in validateForm()
            $this->syncMetafields($product);
            $this->syncMarketplaceLinks($product);

            if ($this->hasVariations) {
                $this->syncVariantMatrix($product);
            } else {
                $this->syncSingleVariant($product);
            }

            foreach ($this->newImages as $file) {
                $product->addMedia($file->getRealPath())
                    ->usingFileName(UploadName::unguessable($file))
                    ->toMediaCollection('images');
            }

            if ($this->newVideo !== null) {
                // singleFile collection — replaces any previous video.
                $product->addMedia($this->newVideo->getRealPath())
                    ->usingFileName(UploadName::unguessable($this->newVideo))
                    ->toMediaCollection('videos');
            }

            return $product;
        });

        $this->loadedStock = $this->savedStock + $this->loadedStock;

        $this->dispatch('toast', message: match ($product->status) {
            ProductStatus::Live => __('Product published'),
            ProductStatus::PendingReview => __('Submitted for review — it goes live once approved.'),
            default => __('Draft saved'),
        });

        $this->redirect(route('seller.products.index'), navigate: true);
    }

    /** Upsert non-empty metafields and drop cleared ones (M2.7). */
    private function syncMetafields(Product $product): void
    {
        foreach (array_keys((array) config('metafields.definitions', [])) as $key) {
            $value = trim((string) ($this->metafields[$key] ?? ''));

            if ($value === '') {
                $product->metafields()->where('key', $key)->delete();

                continue;
            }

            $product->metafields()->updateOrCreate(['key' => $key], ['value' => $value]);
        }
    }

    /**
     * Replace the outbound links with what the form holds, in form order.
     *
     * Delete-and-reinsert rather than a reconcile: a row carries nothing worth
     * preserving across a save (no counters, no history, and "verified" is
     * derived from the host at read time), and with several links allowed per
     * platform there is no longer a stable key to reconcile against. The old
     * code keyed on platform because the unique index forced it to.
     *
     * isSafe() is re-asked here rather than trusted from validation — this is
     * the last place before an href reaches a shopper.
     */
    private function syncMarketplaceLinks(Product $product): void
    {
        $resolver = app(MarketplaceLinkResolver::class);
        $rows = [];
        $position = 0;

        foreach ($this->marketplaceLinks as $row) {
            $url = trim((string) ($row['url'] ?? ''));
            $title = trim((string) ($row['title'] ?? ''));

            if ($url === '' || ! $resolver->isSafe($url)) {
                continue;
            }

            $rows[] = [
                // Null platform = a host we do not allow-list = not verified.
                'platform' => $resolver->resolve($url)['platform'] ?? null,
                'title' => mb_substr($title, 0, 80),
                'url' => $url,
                'position' => $position++,
            ];
        }

        $product->marketplaceLinks()->delete();
        $product->marketplaceLinks()->createMany($rows);
    }

    private function applyTranslations(Product $product): void
    {
        // Descriptions may carry a small allow-list of formatting tags with
        // every attribute stripped (C2, security audit) — strip_tags() alone
        // dropped disallowed TAGS but preserved event-handler ATTRIBUTES on
        // the ones it kept, so `<em onmouseover="...">` used to survive.
        $sanitizeDescription = fn (string $html): string => HtmlSanitizer::clean($html);

        // Names are plain text — no markup is ever legitimate here, and this
        // is what feeds the JSON-LD block on the PDP (defence in depth for C1).
        $sanitizeName = fn (string $text): string => trim(strip_tags($text));

        ContentLocales::write($product, 'name', $this->name, transform: $sanitizeName);
        ContentLocales::write($product, 'description', $this->description, transform: $sanitizeDescription);
    }

    /** Variations OFF → exactly one default variant, options_label null. */
    private function syncSingleVariant(Product $product): void
    {
        $this->lockVariants($product);

        $keep = $product->variants->firstWhere('is_default', true) ?? $product->variants->first();

        foreach ($product->variants as $variant) {
            if ($keep !== null && $variant->id === $keep->id) {
                continue;
            }

            $this->assertRemovable($variant);
            $variant->delete();
        }

        foreach ($product->options as $option) {
            $option->values()->delete();
            $option->delete();
        }

        $saleSen = $this->parseSen($this->salePrice);

        $payload = [
            'sku' => trim($this->sku) !== '' ? trim($this->sku) : null,
            'options_label' => null,
            'option_value_ids' => null,
            'price_sen' => $this->parseSen($this->price),
            'sale_price_sen' => $saleSen,
            'sale_starts_at' => $saleSen !== null ? $this->parseScheduleDate($this->saleStartsAt) : null,
            'sale_ends_at' => $saleSen !== null ? $this->parseScheduleDate($this->saleEndsAt) : null,
            'is_default' => true,
            'position' => 0,
        ];

        $keep !== null ? $keep->update($payload) : $keep = $product->variants()->create($payload);

        $this->applyStock($keep, (int) $this->stock);
    }

    /**
     * Lock the product's variant rows before any stock read (HB-G202): the
     * same row lock CheckoutService takes, and a locking read sees the
     * committed balance rather than this transaction's snapshot.
     */
    private function lockVariants(Product $product): void
    {
        $product->setRelation('variants', $product->variants()->lockForUpdate()->get());
    }

    /**
     * Stock goes through StockService (movement row, oversell floor) as the
     * seller's change from what the form loaded, on top of the locked current
     * balance. A new variant starts at 0, so its whole stock is the change.
     */
    private function applyStock(ProductVariant $variant, int $target): void
    {
        $current = (int) $variant->stock;
        // Lowering by more than sales have left stops at zero, never below.
        $delta = max($target - ($this->loadedStock[$variant->id] ?? $current), -$current);
        $this->savedStock[$variant->id] = $target;

        if ($delta !== 0) {
            app(StockService::class)->apply($variant, $delta, StockMovementType::Adjustment, 'seller-form');
        }
    }

    /**
     * Variations ON → reconcile options/values/variants with the matrix.
     * Variants are matched by sorted option_value_ids; removed combos are
     * deleted unless they carry order history, which aborts the save.
     */
    private function syncVariantMatrix(Product $product): void
    {
        $product->load('options.values');
        $this->lockVariants($product);

        // 1. Find-or-create options (by group position) and values (by string).
        $valueIdLookup = [];
        $existingOptions = $product->options->values();

        foreach (array_values($this->optionGroups) as $groupIndex => $group) {
            $option = $existingOptions->get($groupIndex);

            if ($option === null) {
                $option = $product->options()->create(['name' => trim($group['name']), 'position' => $groupIndex]);
            } else {
                $option->update(['name' => trim($group['name']), 'position' => $groupIndex]);
            }

            $existingValues = $option->values()->get();

            foreach (array_values($group['values']) as $valueIndex => $value) {
                $valueModel = $existingValues->first(fn ($existing) => $existing->value === $value);

                if ($valueModel === null) {
                    $valueModel = $option->values()->create(['value' => $value, 'position' => $valueIndex]);
                } else {
                    $valueModel->update(['position' => $valueIndex]);
                }

                $valueIdLookup[$groupIndex][$value] = $valueModel->id;
            }
        }

        // 2. Target rows keyed by sorted value-id signature.
        $targets = [];

        foreach ($this->matrix as $key => $row) {
            $valueIds = [];
            $labels = [];

            foreach (explode('-', (string) $key) as $groupIndex => $valueIndex) {
                $value = $this->optionGroups[$groupIndex]['values'][(int) $valueIndex] ?? null;

                if ($value === null) {
                    continue 2; // stale row — combination no longer exists
                }

                $valueIds[] = $valueIdLookup[$groupIndex][$value];
                $labels[] = $value;
            }

            $sorted = $valueIds;
            sort($sorted);
            $saleSen = $this->parseSen($row['sale_price']);

            $targets[implode(',', $sorted)] = [
                'key' => (string) $key,
                'stock' => (int) $row['stock'],
                'payload' => [
                    'options_label' => implode(' / ', $labels),
                    'option_value_ids' => $valueIds,
                    'price_sen' => $this->parseSen($row['price']),
                    'sale_price_sen' => $saleSen,
                    'sale_starts_at' => $saleSen !== null ? $this->parseScheduleDate($this->saleStartsAt) : null,
                    'sale_ends_at' => $saleSen !== null ? $this->parseScheduleDate($this->saleEndsAt) : null,
                    'sku' => trim($row['sku']) !== '' ? trim($row['sku']) : null,
                    'is_default' => false,
                ],
            ];
        }

        // 3. Reconcile: keep matching combos, delete removed ones (block if ordered).
        $kept = [];

        foreach ($product->variants as $variant) {
            $ids = $variant->option_value_ids ?? [];
            sort($ids);
            $signature = implode(',', $ids);

            if ($ids !== [] && isset($targets[$signature])) {
                $kept[$signature] = $variant;
            } else {
                $this->assertRemovable($variant);
                $variant->delete();
            }
        }

        // 4. Update kept / create new, in matrix order; first row is the default.
        $position = 0;
        $byKey = [];

        foreach ($targets as $signature => $target) {
            $payload = $target['payload'];
            $payload['position'] = $position;
            $payload['is_default'] = $position === 0;

            $variant = $kept[$signature] ?? null;

            if ($variant !== null) {
                $variant->update($payload);
            } else {
                $variant = $product->variants()->create($payload);
            }

            $this->applyStock($variant, $target['stock']);

            $byKey[$target['key']] = $variant;
            $position++;
        }

        // 5. Per-row images (singleFile collection replaces the previous one).
        foreach ($this->matrixImages as $key => $file) {
            if ($file !== null && isset($byKey[(string) $key])) {
                $byKey[(string) $key]->addMedia($file->getRealPath())
                    ->usingFileName(UploadName::unguessable($file))
                    ->toMediaCollection('image');
            }
        }

        // 6. Prune values/options that no longer exist (their variants are gone by now).
        $options = $product->options()->orderBy('position')->get();

        foreach ($options as $index => $option) {
            if ($index >= count($this->optionGroups)) {
                $option->values()->delete();
                $option->delete();

                continue;
            }

            $option->values()->whereNotIn('value', $this->optionGroups[$index]['values'])->delete();
        }
    }

    private function assertRemovable(ProductVariant $variant): void
    {
        if ($variant->orderItems()->exists()) {
            throw ValidationException::withMessages([
                'matrix' => __('":label" has order history and can\'t be removed. Delist the product instead.', [
                    'label' => $variant->options_label ?? __('Default variant'),
                ]),
            ]);
        }
    }

    // ── Validation ─────────────────────────────────────────────────────

    private function validateForm(bool $publishing): void
    {
        $this->validate([
            'name.en' => ['required', 'string', 'max:255'],
            'name.ms' => ['nullable', 'string', 'max:255'],
            'name.vi' => ['nullable', 'string', 'max:255'],
            'description.en' => ['nullable', 'string', 'max:65000'],
            'description.ms' => ['nullable', 'string', 'max:65000'],
            'description.vi' => ['nullable', 'string', 'max:65000'],
            'brandId' => ['nullable', Rule::exists('brands', 'id')->where('is_active', true)],
            'condition' => ['required', Rule::enum(ProductCondition::class)],
            'taxClass' => ['required', Rule::enum(TaxClass::class)],
            'newImages' => ['array', 'max:'.self::MAX_IMAGES],
            'newImages.*' => ['image', 'max:4096'],
            'newVideo' => ['nullable', 'file', 'mimetypes:video/mp4,video/webm', 'max:30720'],
            'matrixImages.*' => ['nullable', 'image', 'max:4096'],
            // The add-button's count guard is UX only — a wire:model array is
            // client-writable, so the ceiling has to be a rule as well.
            'marketplaceLinks' => ['array', 'max:'.self::MAX_MARKETPLACE_LINKS],
            'marketplaceLinks.*.url' => ['nullable', 'string', 'max:'.MarketplaceLinkResolver::MAX_LENGTH],
            'marketplaceLinks.*.title' => ['nullable', 'string', 'max:80'],
            'weightGrams' => ['nullable', 'integer', 'min:0'],
            'lengthMm' => ['nullable', 'integer', 'min:0'],
            'widthMm' => ['nullable', 'integer', 'min:0'],
            'heightMm' => ['nullable', 'integer', 'min:0'],
            ...$this->attributeRules(),
        ], [
            'newVideo.mimetypes' => __('The video must be an MP4 or WebM file.'),
            'newVideo.max' => __('The video must be 30MB or smaller.'),
        ], [
            'name.en' => __('product name (English)'),
            'newImages.*' => __('image'),
            'newVideo' => __('video'),
            'attributeValueIds.*' => __('attribute'),
        ]);

        // validate() clears the error bag, so the uploads dropped on arrival are
        // reported here — once, then forgotten, or the seller could never save.
        $this->addRejectedImageErrors();
        $this->rejectedImages = [];

        $this->validateCategory();
        $this->validateImages($publishing);
        $this->validateSchedule();
        $this->validateMarketplaceLinks();

        if ($this->hasVariations) {
            $this->validateMatrix();
        } else {
            $this->validateSinglePricing();
        }

        if ($this->getErrorBag()->isNotEmpty()) {
            throw ValidationException::withMessages($this->getErrorBag()->getMessages());
        }
    }

    /**
     * Every URL must resolve to an allow-listed platform, and each platform may
     * appear once. Errors are per row so the seller sees which line is wrong.
     */
    /**
     * The link rows, checked one at a time.
     *
     * A seller may link ANYWHERE (Haze, 2026-08-20) — the allow-list no longer
     * decides what may be saved, only what counts as verified. So the gate here
     * is the URL's SHAPE, not its host: https, no embedded credentials, no
     * control characters. All of that is one isSafe() call, and it is the same
     * check the live-embed allow-list makes.
     *
     * Two links to the same site are fine now; the same URL twice is not, since
     * it would render as two identical dropdown entries.
     */
    private function validateMarketplaceLinks(): void
    {
        $resolver = app(MarketplaceLinkResolver::class);
        $seen = [];

        foreach ($this->marketplaceLinks as $index => $row) {
            $url = trim((string) ($row['url'] ?? ''));
            $title = trim((string) ($row['title'] ?? ''));

            // An empty row is the seller adding a row and changing their mind;
            // a titled row with no URL is a half-filled one and says so.
            if ($url === '') {
                if ($title !== '') {
                    $this->addError("marketplaceLinks.{$index}.url", __('Add the link, or remove this row.'));
                }

                continue;
            }

            if (! $resolver->isSafe($url)) {
                $this->addError(
                    "marketplaceLinks.{$index}.url",
                    __('Enter a full https:// web address, with no username or password in it.'),
                );

                continue;
            }

            if ($title === '') {
                $this->addError(
                    "marketplaceLinks.{$index}.title",
                    __('Give this link a name — shoppers see it, not the address.'),
                );
            }

            // Compared on the normalised host + the raw rest, so the same
            // listing pasted as HTTPS://Shopee.com.my/p and https://shopee.com.my/p
            // is caught as the duplicate it is.
            $key = mb_strtolower($url);

            if (isset($seen[$key])) {
                $this->addError("marketplaceLinks.{$index}.url", __('You have already added this link.'));

                continue;
            }

            $seen[$key] = true;
        }
    }

    private function validateCategory(): void
    {
        $categoryId = $this->selectedCategoryId();

        if ($categoryId === null) {
            $this->addError('category', __('Choose a category.'));

            return;
        }

        $category = Category::query()->active()->find($categoryId);

        if ($category === null) {
            $this->addError('category', __('Choose a category.'));

            return;
        }

        if ($category->children()->active()->exists()) {
            $this->addError('category', __('Pick the most specific category — this one has sub-categories.'));
        }
    }

    private function validateImages(bool $publishing): void
    {
        $existingCount = $this->loadedProduct()?->media()->where('collection_name', 'images')->count() ?? 0;
        $total = $existingCount + count($this->newImages);

        if ($total > self::MAX_IMAGES) {
            $this->addError('newImages', __('A product can have up to :max images — remove :excess.', [
                'max' => self::MAX_IMAGES,
                'excess' => $total - self::MAX_IMAGES,
            ]));
        }

        if ($publishing && $total < 1) {
            $this->addError('newImages', __('Add at least one image before publishing.'));
        }
    }

    private function validateSchedule(): void
    {
        $starts = $this->parseScheduleDate($this->saleStartsAt);
        $ends = $this->parseScheduleDate($this->saleEndsAt);

        if (trim($this->saleStartsAt) !== '' && $starts === null) {
            $this->addError('saleStartsAt', __('Enter a valid date and time.'));
        }

        if (trim($this->saleEndsAt) !== '' && $ends === null) {
            $this->addError('saleEndsAt', __('Enter a valid date and time.'));
        }

        if ($starts !== null && $ends !== null && $ends->lte($starts)) {
            $this->addError('saleEndsAt', __('The sale must end after it starts.'));
        }
    }

    private function validateSinglePricing(): void
    {
        $priceSen = $this->parseSen($this->price);

        if ($priceSen === null || $priceSen <= 0) {
            $this->addError('price', __('Enter a price above RM 0 — e.g. 19.90.'));
        }

        if (trim($this->salePrice) !== '') {
            $saleSen = $this->parseSen($this->salePrice);

            if ($saleSen === null || $saleSen <= 0) {
                $this->addError('salePrice', __('Enter a valid sale price — e.g. 15.90.'));
            } elseif ($priceSen !== null && $saleSen >= $priceSen) {
                $this->addError('salePrice', __('The sale price must be below the normal price.'));
            }
        }

        if (! ctype_digit($this->stock)) {
            $this->addError('stock', __('Stock must be 0 or more.'));
        }

        if (mb_strlen(trim($this->sku)) > 64) {
            $this->addError('sku', __('SKUs can be up to 64 characters.'));
        }
    }

    private function validateMatrix(): void
    {
        $groups = array_values($this->optionGroups);

        if ($groups === [] || count($groups) > self::MAX_OPTION_GROUPS) {
            $this->addError('optionGroups', __('Use 1 or 2 option groups.'));

            return;
        }

        $names = [];

        foreach ($groups as $index => $group) {
            $name = trim($group['name']);

            if ($name === '') {
                $this->addError("optionGroups.{$index}.name", __('Name this option — e.g. Colour or Size.'));
            } elseif (in_array(mb_strtolower($name), $names, true)) {
                $this->addError("optionGroups.{$index}.name", __('Option names must be different.'));
            }

            $names[] = mb_strtolower($name);

            if ($group['values'] === []) {
                $this->addError("optionGroups.{$index}.values", __('Add at least one value.'));
            }
        }

        if ($this->matrix === []) {
            $this->addError('matrix', __('Add option values to generate the variant table.'));

            return;
        }

        $seenSkus = [];

        foreach ($this->matrix as $key => $row) {
            $priceSen = $this->parseSen($row['price']);

            if ($priceSen === null || $priceSen <= 0) {
                $this->addError("matrix.{$key}.price", __('Price above RM 0 required.'));
            }

            if (trim($row['sale_price']) !== '') {
                $saleSen = $this->parseSen($row['sale_price']);

                if ($saleSen === null || $saleSen <= 0) {
                    $this->addError("matrix.{$key}.sale_price", __('Invalid sale price.'));
                } elseif ($priceSen !== null && $saleSen >= $priceSen) {
                    $this->addError("matrix.{$key}.sale_price", __('Must be below the price.'));
                }
            }

            if (! ctype_digit((string) $row['stock'])) {
                $this->addError("matrix.{$key}.stock", __('Stock must be 0 or more.'));
            }

            $sku = mb_strtolower(trim($row['sku']));

            if ($sku !== '') {
                if (mb_strlen($sku) > 64) {
                    $this->addError("matrix.{$key}.sku", __('Up to 64 characters.'));
                } elseif (in_array($sku, $seenSkus, true)) {
                    $this->addError("matrix.{$key}.sku", __('SKUs must be unique within this product.'));
                }

                $seenSkus[] = $sku;
            }
        }
    }

    // ── Helpers ────────────────────────────────────────────────────────

    private function loadedProduct(): ?Product
    {
        if ($this->productId === null) {
            return null;
        }

        return Product::query()
            ->where('store_id', $this->currentStore()->id)
            ->findOrFail($this->productId);
    }

    private function selectedCategoryId(): ?int
    {
        return $this->categoryLeaf ?? $this->categoryChild ?? $this->categoryTop;
    }

    /**
     * Filterable attributes (+ values) for the chosen category — the facet
     * picker (M1.3). Called from the form blade.
     *
     * @return Collection<int, Attribute>
     */
    public function availableAttributes(): Collection
    {
        $categoryId = $this->selectedCategoryId();

        if ($categoryId === null) {
            return collect();
        }

        // The view asks twice per render; read once per request.
        return $this->attributesFor[$categoryId] ??= Category::find($categoryId)?->attributes()
            ->where('is_filterable', true)
            ->with(['values' => fn ($values) => $values->orderBy('position')])
            ->get() ?? collect();
    }

    /** @var array<int, Collection<int, Attribute>> */
    private array $attributesFor = [];

    /**
     * RinggitInput::toSen() strips every non-[0-9.] character, so "-50.00"
     * would come back as 5000 sen — the seller's input silently reinterpreted.
     * Treat a signed amount as unparseable so validation rejects it (C17).
     */
    private function parseSen(string $value): ?int
    {
        return str_contains($value, '-') ? null : RinggitInput::toSen($value);
    }

    private function parseScheduleDate(string $value): ?Carbon
    {
        if (trim($value) === '') {
            return null;
        }

        try {
            return DisplayTime::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function applyToAllRows(string $field, string $value): void
    {
        $value = trim($value);

        if ($value === '' && $field !== 'sale_price') {
            return;
        }

        foreach (array_keys($this->matrix) as $key) {
            $this->matrix[$key][$field] = $value;
        }
    }

    private function fillFromProduct(Product $product): void
    {
        $product->load(['options.values', 'variants']);

        $this->name = ContentLocales::read($product, 'name');
        $this->description = ContentLocales::read($product, 'description');

        $this->fillCategorySelection($product->category_id);

        $this->brandId = $product->brand_id;
        $this->condition = $product->condition->value;
        $this->taxClass = $product->tax_class?->value ?? 'exempt';
        $this->attributeValueIds = $product->attributeValues->pluck('id')->all();
        $this->metafields = $product->metafields->pluck('value', 'key')->all();
        $this->marketplaceLinks = $product->marketplaceLinks->map(fn ($link) => ['url' => $link->url, 'title' => $link->title])->all();
        $this->marketplaceLinksAlwaysVisible = (bool) $product->marketplace_links_always_visible;
        $this->weightGrams = $product->weight_grams;
        $this->lengthMm = $product->length_mm;
        $this->widthMm = $product->width_mm;
        $this->heightMm = $product->height_mm;
        $this->codEnabled = $product->cod_enabled;

        $this->hasVariations = $product->options->isNotEmpty();

        if ($this->hasVariations) {
            $this->optionGroups = $product->options->map(fn (ProductOption $option) => [
                'name' => $option->name,
                'values' => $option->values->pluck('value')->all(),
                'draft' => '',
            ])->values()->all();

            $this->regenerateMatrix();

            foreach ($product->variants as $variant) {
                $key = $this->matrixKeyForVariant($product, $variant);

                if ($key === null || ! isset($this->matrix[$key])) {
                    continue;
                }

                $this->matrix[$key]['price'] = RinggitInput::fromSen($variant->price_sen);
                $this->matrix[$key]['sale_price'] = RinggitInput::fromSen($variant->sale_price_sen);
                $this->matrix[$key]['stock'] = (string) $variant->stock;
                $this->loadedStock[$variant->id] = (int) $variant->stock;
                $this->matrix[$key]['sku'] = $variant->sku ?? '';
                $this->matrix[$key]['variant_id'] = $variant->id;
            }
        } else {
            $variant = $product->variants->firstWhere('is_default', true) ?? $product->variants->first();

            if ($variant !== null) {
                $this->price = RinggitInput::fromSen($variant->price_sen);
                $this->salePrice = RinggitInput::fromSen($variant->sale_price_sen);
                $this->stock = (string) $variant->stock;
                $this->loadedStock[$variant->id] = (int) $variant->stock;
                $this->sku = $variant->sku ?? '';
            }
        }

        $scheduled = $product->variants->first(fn (ProductVariant $v) => $v->sale_starts_at !== null || $v->sale_ends_at !== null);

        if ($scheduled !== null) {
            $this->saleStartsAt = $scheduled->sale_starts_at?->display()->format('Y-m-d\TH:i') ?? '';
            $this->saleEndsAt = $scheduled->sale_ends_at?->display()->format('Y-m-d\TH:i') ?? '';
        }
    }

    private function fillCategorySelection(?int $categoryId): void
    {
        if ($categoryId === null) {
            return;
        }

        $chain = [];
        $node = Category::find($categoryId);

        while ($node !== null) {
            array_unshift($chain, $node->id);
            $node = $node->parent;
        }

        $this->categoryTop = $chain[0] ?? null;
        $this->categoryChild = $chain[1] ?? null;
        $this->categoryLeaf = $chain[2] ?? null;
    }

    /** Map a variant's option_value_ids back to its matrix key (value indexes). */
    private function matrixKeyForVariant(Product $product, ProductVariant $variant): ?string
    {
        $valueIds = $variant->option_value_ids ?? [];

        if ($valueIds === []) {
            return null;
        }

        $indexes = [];

        foreach ($product->options as $option) {
            $index = $option->values->values()->search(
                fn ($value) => in_array($value->id, $valueIds, true),
            );

            if ($index === false) {
                return null;
            }

            $indexes[] = $index;
        }

        return implode('-', $indexes);
    }

    /**
     * Cartesian product of group values.
     *
     * @param  array<int, array<int, string>>  $groups
     * @return array<int, array<int, array{index: int, value: string}>>
     */
    private function combinations(array $groups): array
    {
        $result = [[]];

        foreach ($groups as $values) {
            $next = [];

            foreach ($result as $combo) {
                foreach ($values as $index => $value) {
                    $next[] = [...$combo, ['index' => $index, 'value' => $value]];
                }
            }

            $result = $next;
        }

        return $result;
    }
}
