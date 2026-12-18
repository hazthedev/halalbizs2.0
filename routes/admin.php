<?php

use App\Http\Controllers\HalalCertificateDocumentController;
use App\Http\Controllers\StoreDocumentController;
use App\Livewire\Admin;
use Illuminate\Support\Facades\Route;

// Admin panel — guarded by EnsureAdmin; sections gated by spatie permissions.
Route::get('/', Admin\Dashboard::class)->name('dashboard');
Route::get('/help', Admin\Guide::class)->name('help'); // HB-SOP admin guide, every admin

Route::middleware('can:sellers.manage')->group(function () {
    Route::get('/sellers/applications', Admin\Sellers\Applications::class)->name('sellers.applications');
    Route::get('/sellers/stores', Admin\Sellers\Stores::class)->name('sellers.stores');
    Route::get('/sellers/stores/{store}', Admin\Sellers\StoreDetail::class)->name('sellers.stores.show');
    // KYC document download — private disk, admin-only (replaces the old public /storage URL)
    Route::get('/sellers/documents/{storeDocument}', [StoreDocumentController::class, 'show'])->name('sellers.documents.show');
    Route::get('/buyers', Admin\Buyers\Index::class)->name('buyers.index');
    Route::get('/buyers/{user}', Admin\Buyers\Detail::class)->name('buyers.show');
});

Route::middleware('can:certificates.manage')->group(function () {
    Route::get('/catalog/certificates', Admin\Catalog\Certificates::class)->name('catalog.certificates');
    // The uploaded scan — private disk, admin-only, never linked publicly.
    Route::get('/catalog/certificates/{halalCertificate}/document', [HalalCertificateDocumentController::class, 'show'])
        ->name('catalog.certificates.document');
});

Route::middleware('can:products.moderate')->group(function () {
    Route::get('/catalog/categories', Admin\Catalog\Categories::class)->name('catalog.categories');
    Route::get('/catalog/attributes', Admin\Catalog\Attributes::class)->name('catalog.attributes');
    Route::get('/catalog/brands', Admin\Catalog\Brands::class)->name('catalog.brands');
    Route::get('/catalog/moderation', Admin\Catalog\Moderation::class)->name('catalog.moderation');
    Route::get('/catalog/halal-wording', Admin\Catalog\HalalWording::class)->name('catalog.halal-wording');
    Route::get('/catalog/reviews', Admin\Catalog\Reviews::class)->name('catalog.reviews');
});

Route::middleware('can:orders.manage')->group(function () {
    Route::get('/orders', Admin\Orders\Index::class)->name('orders.index');
    Route::get('/orders/returns', Admin\Orders\Returns::class)->name('orders.returns'); // before {subOrder}
    Route::get('/orders/{subOrder}', Admin\Orders\Detail::class)->name('orders.show');
    Route::get('/payments', Admin\Orders\Payments::class)->name('payments.index');
    Route::get('/subscriptions', Admin\Subscriptions\Index::class)->name('subscriptions.index'); // M2.8
});

Route::middleware('can:finance.manage')->group(function () {
    Route::get('/finance/commission', Admin\Finance\Commission::class)->name('finance.commission');
    Route::get('/finance/payouts', Admin\Finance\Payouts::class)->name('finance.payouts');
    Route::get('/finance/boosts', Admin\Finance\Boosts::class)->name('finance.boosts');
    Route::get('/coins', Admin\Coins\Index::class)->name('coins.index');                 // M2.1
    Route::get('/affiliates', Admin\Affiliates\Index::class)->name('affiliates.index');   // M2.5
});

Route::middleware('can:cms.manage')->group(function () {
    Route::get('/content/banners', Admin\Content\Banners::class)->name('content.banners');
    Route::get('/content/banners/create', Admin\Content\Banners\Form::class)->name('content.banners.create');
    Route::get('/content/banners/{banner}/edit', Admin\Content\Banners\Form::class)->name('content.banners.edit');
    Route::get('/content/home-sections', Admin\Content\HomeSections::class)->name('content.home-sections');
    Route::get('/content/pages', Admin\Content\Pages::class)->name('content.pages');
    Route::get('/content/pages/create', Admin\Content\Pages\Form::class)->name('content.pages.create');
    Route::get('/content/pages/{page}/edit', Admin\Content\Pages\Form::class)->name('content.pages.edit');
    Route::get('/content/site-info', Admin\Content\SiteInfo::class)->name('content.site-info');
    Route::get('/content/theme', Admin\Content\Theme::class)->name('content.theme');
    Route::get('/content/preview', Admin\Content\Preview::class)->name('content.preview');
    Route::get('/content/history', Admin\Content\History::class)->name('content.history');
    Route::get('/live', Admin\Live\Index::class)->name('live.index'); // M2.4
    Route::get('/support/articles', Admin\Support\Articles::class)->name('support.articles');
    Route::get('/support/articles/create', Admin\Support\Articles\Form::class)->name('support.articles.create');
    Route::get('/support/articles/{article}/edit', Admin\Support\Articles\Form::class)->name('support.articles.edit');
    Route::get('/support/tickets', Admin\Support\Tickets::class)->name('support.tickets');
});

Route::get('/notifications', Admin\Notifications::class)->name('notifications');

Route::middleware('can:vouchers.manage')->group(function () {
    Route::get('/content/vouchers', Admin\Content\Vouchers::class)->name('content.vouchers');
    Route::get('/content/vouchers/create', Admin\Content\Vouchers\Form::class)->name('content.vouchers.create');
    Route::get('/content/vouchers/{voucher}/edit', Admin\Content\Vouchers\Form::class)->name('content.vouchers.edit');
    Route::get('/content/flash-sales', Admin\Content\FlashSales::class)->name('content.flash-sales'); // HB-DEC-1204a: promo prices are vouchers.manage
});

Route::middleware('can:localization.manage')->group(function () {
    Route::get('/localization', Admin\Localization\Index::class)->name('localization');
});

Route::middleware('can:settings.manage')->group(function () {
    Route::get('/system/settings', Admin\System\Settings::class)->name('system.settings');
    Route::get('/system/staff', Admin\System\Staff::class)->name('system.staff');
    Route::get('/system/audit', Admin\System\AuditLog::class)->name('system.audit');
    Route::get('/system/search', Admin\System\SearchInsights::class)->name('system.search');
});
