<?php

namespace App\Livewire\Seller\Products;

use App\Enums\ProductStatus;
use App\Enums\StockMovementType;
use App\Livewire\Concerns\CurrentStore;
use App\Models\Category;
use App\Models\Product;
use App\Services\StockService;
use App\Support\Csv;
use App\Support\HtmlSanitizer;
use App\Support\RinggitInput;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Bulk product import (docs/ROADMAP.md M1.6). Sellers upload a CSV; each valid
 * row becomes a DRAFT product (+ default variant) for review before publishing.
 * Money is RM in the file → integer sen. A template download seeds the format.
 */
#[Layout('layouts.seller')]
class BulkImport extends Component
{
    use CurrentStore, WithFileUploads;

    public const COLUMNS = ['name_en', 'name_ms', 'name_vi', 'description_en', 'description_ms', 'description_vi', 'category_id', 'price_rm', 'stock', 'sku'];

    public $csv;

    /** @var array{created: int, errors: array<int, string>}|null */
    public ?array $result = null;

    public function downloadTemplate(): StreamedResponse
    {
        return Csv::stream('product-import-template.csv', self::COLUMNS, [
            ['Cotton Tee', 'Baju Kapas', 'Áo thun cotton', 'Soft everyday cotton tee.', 'Baju kapas lembut untuk dipakai setiap hari.', 'Áo thun cotton mềm mại dùng hằng ngày.', '1', '39.90', '100', 'TEE-001'],
        ]);
    }

    public function import(): void
    {
        $this->validate(['csv' => ['required', 'file', 'mimes:csv,txt', 'max:4096']]);

        $store = $this->currentStore();
        $created = 0;
        $errors = [];

        $handle = fopen($this->csv->getRealPath(), 'r');
        $header = fgetcsv($handle, 0, ',', '"', '');
        $row = 1;

        while (($cells = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            $row++;

            if (count(array_filter($cells, fn ($c) => trim((string) $c) !== '')) === 0) {
                continue; // blank line
            }

            $data = @array_combine($header, array_pad($cells, count($header), null));
            $nameEn = trim((string) ($data['name_en'] ?? ''));
            $priceSen = RinggitInput::toSen($data['price_rm'] ?? null);
            $categoryId = (int) ($data['category_id'] ?? 0);

            if ($nameEn === '' || $priceSen === null || $priceSen <= 0) {
                $errors[] = __('Row :n: missing name or price.', ['n' => $row]);

                continue;
            }

            if (! Category::whereKey($categoryId)->exists()) {
                $errors[] = __('Row :n: unknown category id :id.', ['n' => $row, 'id' => $categoryId]);

                continue;
            }

            $product = Product::create([
                'store_id' => $store->id,
                'category_id' => $categoryId,
                'name' => array_filter([
                    'en' => $nameEn,
                    'ms' => trim((string) ($data['name_ms'] ?? '')),
                    'vi' => trim((string) ($data['name_vi'] ?? '')),
                ], fn (string $value, string $locale): bool => $locale === 'en' || $value !== '', ARRAY_FILTER_USE_BOTH),
                // M-16: the PDP renders this column with {!! !!}, so Form.php runs
                // every description through the sanitizer. This writer is the
                // second one the C2 fix never reached — same column, same risk.
                'description' => array_filter([
                    'en' => HtmlSanitizer::clean(trim((string) ($data['description_en'] ?? ''))),
                    'ms' => HtmlSanitizer::clean(trim((string) ($data['description_ms'] ?? ''))),
                    'vi' => HtmlSanitizer::clean(trim((string) ($data['description_vi'] ?? ''))),
                ], fn (string $value, string $locale): bool => $locale === 'en' || $value !== '', ARRAY_FILTER_USE_BOTH),
                'condition' => 'new',
                'status' => ProductStatus::Draft, // never auto-publish
                'cod_enabled' => true,
            ]);

            $variant = $product->variants()->create([
                'sku' => trim((string) ($data['sku'] ?? '')) ?: null,
                'options_label' => null,
                'option_value_ids' => [],
                'price_sen' => $priceSen,
                'is_default' => true,
                'position' => 0,
            ]);

            // Opening stock through the one stock path (HB-G202), so it leaves
            // a movement row like every other change. A new draft row has no
            // concurrent sale to lock against.
            if (($stock = max(0, (int) ($data['stock'] ?? 0))) > 0) {
                app(StockService::class)->apply($variant, $stock, StockMovementType::Adjustment, 'seller-import');
            }

            $created++;
        }

        fclose($handle);

        $this->result = ['created' => $created, 'errors' => $errors];
        $this->reset('csv');
        $this->dispatch('toast', message: __(':n products imported as drafts.', ['n' => $created]));
    }

    public function render(): View
    {
        return view('livewire.seller.products.bulk-import')->title(__('Bulk import'));
    }
}
