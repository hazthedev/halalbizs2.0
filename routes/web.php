<?php

use App\Enums\PaymentStatus;
use App\Http\Controllers\AffiliateReferralController;
use App\Http\Controllers\AfterShipWebhookController;
use App\Http\Controllers\AppWebSignInController;
use App\Http\Controllers\EasyParcelWebhookController;
use App\Http\Controllers\GoogleAuthController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\Ipay88Controller;
use App\Http\Controllers\NewsletterController;
use App\Http\Controllers\PreferenceController;
use App\Http\Controllers\ReturnPhotoController;
use App\Http\Middleware\LimitRequestBody;
use App\Livewire\Seller\ApplicationStatus;
use App\Livewire\Seller\Apply;
use App\Livewire\Storefront;
use App\Models\Order;
use App\Support\SopGuide;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

// ===== Store subdomains ({slug}.halalbizs2.0.test) =====
// Registered FIRST: the plain '/' route below has no host constraint and
// would otherwise swallow subdomain requests. Skipped entirely when no base
// domain can be resolved (AL-C10) — registering `Route::domain('{store:slug}.')`
// with an empty base would be a broken/ambiguous host constraint.
if (config('app.store_subdomain_base')) {
    // HB-G178: "www" is never a store (a reserved slug), so www.<base> falls
    // through to the normal site; live also 301s it in public/.htaccess.
    Route::domain('{store:slug}.'.config('app.store_subdomain_base'))->where(['store' => '(?!www\.)[^.]+'])->group(function () {
        Route::get('/', Storefront\StorePage::class)->name('store.subdomain');
    });
}

// ===== Storefront =====
Route::get('/', Storefront\Home::class)->name('home');
Route::get('/c/{category:slug}', Storefront\Listing::class)->name('category.show');
Route::get('/search', Storefront\Listing::class)->middleware('throttle:60,1')->name('search');
Route::get('/search/visual', Storefront\VisualSearch::class)->middleware('throttle:10,1')->name('search.visual');
Route::get('/p/{product:slug}', Storefront\ProductDetail::class)->name('product.show');
Route::get('/s/{store:slug}', Storefront\StorePage::class)->name('store.show');
Route::get('/cart', Storefront\CartPage::class)->name('cart');
Route::get('/flash-sale', Storefront\FlashSale::class)->name('flash-sale');
Route::get('/group-buy/{team:code}', Storefront\GroupBuy\Team::class)->name('group-buy.team');
Route::get('/live', Storefront\Live\Index::class)->name('live.index');
Route::get('/live/{session:slug}', Storefront\Live\Room::class)->name('live.room');
Route::get('/page/{slug}', Storefront\StaticPage::class)->name('page.show');
Route::get('/welcome', Storefront\Landing::class)->name('landing');

// Public certificate register. Unauthenticated by design: a verification tool
// that requires a login verifies nothing for the person who needs it.
Route::get('/certificate-register', Storefront\CertificateRegister::class)->name('certificate.register');

// ===== Preferences & newsletter =====
Route::post('/preferences/locale', [PreferenceController::class, 'locale'])->middleware('throttle:30,1')->name('preferences.locale');
Route::post('/preferences/currency', [PreferenceController::class, 'currency'])->middleware('throttle:30,1')->name('preferences.currency');
Route::post('/newsletter', [NewsletterController::class, 'subscribe'])->middleware('throttle:10,1')->name('newsletter.subscribe');

// ===== Auth =====
// Not guest-only: a signed-in Google sign-up sets their first password here (HB-G226).
Route::get('/forgot-password', Storefront\Auth\ForgotPassword::class)->name('password.request');
Route::get('/reset-password/{token}', Storefront\Auth\ResetPassword::class)->name('password.reset');

Route::middleware('guest')->group(function () {
    Route::get('/login', Storefront\Auth\Login::class)->name('login');
    Route::get('/register', Storefront\Auth\Register::class)->name('register');

    // Branded entrances. Same components; `context` only reframes copy + landing
    // (App\Enums\AuthContext) and grants no privilege. Admin is login-only by
    // design — accounts are minted in Staff & roles, never self-registered.
    Route::get('/seller/login', Storefront\Auth\Login::class)->defaults('context', 'seller')->name('seller.login');
    Route::get('/seller/register', Storefront\Auth\Register::class)->defaults('context', 'seller')->name('seller.register');
    Route::get('/admin/login', Storefront\Auth\Login::class)->defaults('context', 'admin')->name('admin.login');
});

Route::middleware('auth')->group(function () {
    Route::get('/verify-email', Storefront\Auth\VerifyEmailNotice::class)->name('verification.notice');

    Route::get('/verify-email/{id}/{hash}', function (EmailVerificationRequest $request) {
        $request->fulfill();

        // Honour a parked destination (e.g. a seller signup heading to the
        // application) before falling back to the storefront.
        return redirect()->intended(route('home'));
    })->middleware('signed')->name('verification.verify');

    Route::post('/logout', function (Request $request) {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    })->name('logout');
});

// ===== Checkout =====
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/checkout', Storefront\Checkout::class)->name('checkout');
    Route::get('/checkout/success/{order:order_no}', Storefront\CheckoutSuccess::class)->name('checkout.success');
});

// ===== iPay88 (docs/06 §D) =====
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/pay/{order:order_no}', [Ipay88Controller::class, 'pay'])->name('payments.ipay88.pay');
    // Built-in payment simulator confirm — only active when no merchant code is set (Ipay88Service::isMock).
    Route::post('/pay/{order:order_no}/mock/{result}', [Ipay88Controller::class, 'mockConfirm'])
        ->whereIn('result', ['success', 'fail'])
        ->name('payments.ipay88.mock');
    Route::get('/payments/processing/{order:order_no}', [Ipay88Controller::class, 'processing'])->name('payments.ipay88.processing');
    Route::get('/payments/status/{order:order_no}', function (Request $request, Order $order) {
        abort_unless($order->user_id === $request->user()->id, 403);

        return response()->json(['paid' => $order->payment_status === PaymentStatus::Paid]);
    })->name('payments.ipay88.status');
});

// ===== Mobile payment hand-off (mobile plan §4) =====
// Reached from the app through URLs the API signs; the signature is the auth
// (no session). The return page is CSRF-exempt in bootstrap/app.php because
// iPay88 POSTs to it; it writes nothing (hard rule 4).
Route::middleware('signed')->prefix('app/pay')->group(function () {
    Route::get('/{order:order_no}', [Ipay88Controller::class, 'appPay'])->name('app.pay');
    Route::post('/{order:order_no}/mock/{result}', [Ipay88Controller::class, 'appMock'])
        ->whereIn('result', ['success', 'fail'])
        ->name('app.pay.mock');
    Route::match(['get', 'post'], '/{order:order_no}/return', [Ipay88Controller::class, 'appReturn'])->name('app.pay.return');
});

// One-time web sign-in from the app (AppWebSignInController): the signature
// plus a single-use nonce bound to the user is the auth.
// Opening the link only asks "Continue as <name>"; the POST signs in.
Route::get('/app/sign-in', [AppWebSignInController::class, 'show'])->middleware('signed')->name('app.web-sign-in');
Route::post('/app/sign-in', [AppWebSignInController::class, 'confirm'])->middleware('signed')->name('app.web-sign-in.confirm');

// Gateway callbacks — CSRF-exempt (bootstrap/app.php), signature-gated instead.
// HB-G191: 60/min per address per route (AppServiceProvider) and a 64 KB body
// cap; iPay88 posts a few hundred bytes of form fields.
Route::middleware(['throttle:ipay88-callback', LimitRequestBody::class.':65536'])->group(function () {
    Route::post('/payments/ipay88/response', [Ipay88Controller::class, 'response'])->name('payments.ipay88.response');
    Route::post('/payments/ipay88/backend', [Ipay88Controller::class, 'backend'])->name('payments.ipay88.backend');
});

// Courier tracking webhooks (provider-authenticated, CSRF-exempt in bootstrap/app.php).
Route::post('/shipping/easyparcel/tracking', [EasyParcelWebhookController::class, 'tracking'])->name('shipping.easyparcel.tracking');
Route::post('/shipping/aftership/tracking', [AfterShipWebhookController::class, 'tracking'])->name('shipping.aftership.tracking');

// ===== Affiliate share links (M2.5) =====
Route::get('/r/{code}', [AffiliateReferralController::class, 'refer'])->middleware('throttle:60,1')->name('affiliate.refer');

// ===== Help center =====
Route::get('/help', Storefront\Help\Index::class)->name('help.index');
Route::get('/help/article/{article}', Storefront\Help\Article::class)->name('help.article');
// HB-SOP user guides (resources/sop). Public, so applicants can read the seller guide before applying.
Route::get('/help/{guide}', Storefront\Help\Guide::class)->whereIn('guide', SopGuide::PUBLIC)->name('help.guide');
Route::get('/support', Storefront\Help\Tickets::class)->middleware('auth')->name('help.tickets');
Route::get('/returns/{returnRequest}/photos/{media}', ReturnPhotoController::class)->middleware('auth')->name('returns.photo');

// ===== Two-factor + social auth (M-FE wave 1) =====
Route::get('/two-factor-challenge', Storefront\Auth\TwoFactorChallenge::class)->name('two-factor.challenge');
Route::get('/auth/google/redirect', [GoogleAuthController::class, 'redirect'])->middleware('guest')->name('auth.google.redirect');
Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback'])->middleware('guest')->name('auth.google.callback');
Route::get('/auth/google/consent', [GoogleAuthController::class, 'consent'])->middleware('guest')->name('auth.google.consent');
Route::post('/auth/google/consent', [GoogleAuthController::class, 'storeConsent'])->middleware('guest')->name('auth.google.consent.store');

// ===== Buyer account =====
Route::middleware(['auth'])->prefix('account')->name('account.')->group(function () {
    Route::get('/dashboard', Storefront\Account\Dashboard::class)->name('dashboard');
    Route::get('/', Storefront\Account\Profile::class)->name('profile');
    Route::get('/messages', Storefront\Account\Messages::class)->name('messages');
    Route::get('/addresses', Storefront\Account\Addresses::class)->name('addresses');
    Route::get('/wishlist', Storefront\Account\WishlistPage::class)->name('wishlist');
    Route::get('/following', Storefront\Account\FollowedShopsPage::class)->name('following');
    Route::get('/coins', Storefront\Account\Coins::class)->name('coins');
    Route::get('/affiliate', Storefront\Account\Affiliate::class)->name('affiliate');
    Route::get('/subscriptions', Storefront\Account\Subscriptions::class)->name('subscriptions');
    Route::get('/notifications', Storefront\Account\Notifications::class)->name('notifications');
    Route::get('/orders', Storefront\Account\Orders::class)->name('orders');
    Route::get('/orders/{subOrder}', Storefront\Account\OrderDetail::class)->name('orders.show');
    Route::get('/orders/{subOrder}/invoice', [InvoiceController::class, 'buyer'])->name('orders.invoice');
});

// ===== Seller application (outside the approved-seller group) =====
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/seller/apply', Apply::class)->name('seller.apply');
    Route::get('/seller/status', ApplicationStatus::class)->name('seller.status');
});
