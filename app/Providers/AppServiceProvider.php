<?php

namespace App\Providers;

use App\Events\OrderPaid;
use App\Events\ProductRestocked;
use App\Events\SubOrderStatusChanged;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureSeller;
use App\Listeners\DispatchOrderWebhooks;
use App\Listeners\NotifyBackInStockSubscribers;
use App\Models\Banner;
use App\Models\Category;
use App\Models\FlashSale;
use App\Models\FlashSaleItem;
use App\Models\HomeSection;
use App\Models\Order;
use App\Models\Page;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\Product;
use App\Models\ProductBoost;
use App\Models\ProductMetafield;
use App\Models\ReturnRequest;
use App\Models\Store;
use App\Models\ThemeAsset;
use App\Observers\AdminAlertObserver;
use App\Observers\AffiliateAttributionObserver;
use App\Observers\HalalCertificateBindingObserver;
use App\Observers\ProductEmbeddingObserver;
use App\Observers\ProductMetafieldObserver;
use App\Observers\SlugRedirectObserver;
use App\Services\ContentDrafts;
use App\Services\EInvoice\EInvoiceProvider;
use App\Services\EInvoice\MyInvoisProvider;
use App\Services\EInvoice\NullProvider;
use App\Services\HomeLayout;
use App\Services\Search\EmbeddingProvider;
use App\Services\Search\LocalHashEmbedder;
use App\Services\Search\RemoteEmbedder;
use App\Services\Sms\LogSmsSender;
use App\Services\Sms\SmsSender;
use App\Services\Sms\WhatsAppSender;
use App\Settings\SecuritySettings;
use App\Settings\ThemeSettings;
use App\Support\ClientIp;
use App\Support\DisplayTime;
use App\Support\Money;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Livewire\Livewire;
use Spatie\LaravelSettings\Events\SettingsSaved;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One per request: it remembers whether this request is a staff preview.
        $this->app->scoped(ContentDrafts::class);

        // Phone-verification delivery. WhatsApp (Cloud API, free tier) once its
        // token + phone-number id are configured; the log stub otherwise, so a
        // preview/dev without Meta credentials still works. Same graceful
        // cutover shape as mail (log→SMTP) and iPay88 (mock→live).
        $this->app->bind(SmsSender::class, function ($app) {
            $wa = config('services.whatsapp');

            $driver = filled($wa['token']) && filled($wa['phone_number_id'])
                ? WhatsAppSender::class
                : LogSmsSender::class;

            return $app->make($driver);
        });

        // E-invoicing provider, selected by config. Defaults to the no-op
        // NullProvider until LHDN MyInvois credentials + cert are supplied.
        $this->app->bind(EInvoiceProvider::class, function () {
            return match (config('einvoice.provider', 'null')) {
                'myinvois' => new MyInvoisProvider((array) config('einvoice.myinvois')),
                default => new NullProvider,
            };
        });

        // Text embeddings (M2.3): a real model in prod, deterministic local
        // embedder for dev/tests. The remote driver self-falls-back when unkeyed.
        $this->app->bind(EmbeddingProvider::class, function () {
            return config('search.driver') === 'remote'
                ? $this->app->make(RemoteEmbedder::class)
                : $this->app->make(LocalHashEmbedder::class);
        });
    }

    public function boot(): void
    {
        // `$stored->display()->format(...)`: the one spelling for rendering a stored time.
        Carbon::macro('display', fn () => DisplayTime::show($this));

        // Production hardening (docs/10): force HTTPS URL generation behind the
        // TLS-terminating proxy. Local/dev/tests keep their scheme untouched.
        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }

        // A mass-assigned key missing from $fillable is silently dropped by
        // default — the failure mode that makes shrinking $fillable dangerous
        // (the write "succeeds" and the column never changes). Outside
        // production a discarded key throws instead, so the suite catches any
        // writer the L3 fillable trim missed. Production stays lenient: better
        // a stale column than a 500 on a path no test covered.
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        // CMS: the app's cached home (HomeLayout::forApp) is cleared the moment
        // any content it is built from is saved, so an admin sees the change
        // at once. Product and stock changes are not listed: they ride the TTL.
        foreach ([Banner::class, HomeSection::class, Category::class, Page::class, ProductBoost::class, FlashSale::class, FlashSaleItem::class, ThemeAsset::class, Media::class] as $content) {
            $content::saved(fn () => HomeLayout::flush());
            $content::deleted(fn () => HomeLayout::flush());
        }
        Event::listen(SettingsSaved::class, fn (SettingsSaved $event) => $event->settings instanceof ThemeSettings ? HomeLayout::flush() : null);

        // Public API rate limit (docs/10): 60 req/min per IP. Auth login already
        // self-throttles in the Login component (5 attempts).
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(60)->by(ClientIp::bucket($request->ip())));

        // Mobile login (mobile plan §4, HBT-26): failed attempts only, keyed on
        // (email, IP) 5/min and 20/hour, plus per-IP 20/hour that catches one
        // password sprayed across many emails. No email-only bucket: one keyed
        // on the email alone let anyone who knew an address lock its owner out
        // of the app. Successes (2xx) are not counted, so a real user's logins
        // never use up the cap. Named limiters keep their own counters: web and
        // app failures do not add up. Turnstile has no browser to run in, so
        // these limiters are the bot defence here.
        // The 4th bucket counts 2FA challenges (202) per email: only someone
        // with the right password can fill it, so a stranger still cannot lock
        // the owner out, but a password holder gets at most 20 challenges (5
        // codes each) an hour, as before this change, not one per request.
        RateLimiter::for('api-login', function (Request $request) {
            // A non-string email (e.g. an array) is a 422 from the controller, not a 500 here.
            $email = Str::lower(is_string($request->input('email')) ? $request->input('email') : '');
            $ip = ClientIp::bucket($request->ip());
            $failed = fn ($response) => ! $response->isSuccessful();

            return [
                Limit::perMinute(5)->by('login:'.$email.'|'.$ip)->after($failed),
                Limit::perHour(20)->by('login-email:'.$email.'|'.$ip)->after($failed),
                Limit::perHour(20)->by('login-ip:'.$ip)->after($failed),
                Limit::perHour(20)->by('login-2fa:'.$email)->after(fn ($response) => $response->getStatusCode() === 202),
            ];
        });

        // Mirrors Register::register()'s 5/hour per connection: bounds account
        // creation and the verification-email spend that comes with it.
        RateLimiter::for('api-register', fn (Request $request) => Limit::perHour(5)->by('register:'.ClientIp::bucket($request->ip())));

        // Mobile checkout and reviews mirror the web's hand-kept buckets
        // (Checkout::place 5/hour, ReviewOrder::submit 3/min), keyed per user.
        RateLimiter::for('api-checkout', fn (Request $request) => Limit::perHour(5)->by('api-checkout:'.$request->user()?->id));
        RateLimiter::for('api-review', fn (Request $request) => Limit::perMinute(3)->by('api-review:'.$request->user()?->id));
        RateLimiter::for('api-chat', fn (Request $request) => Limit::perMinute(30)->by('api-chat:'.$request->user()?->id));

        // iPay88 callbacks (HB-G191): 60/min per address, per route; ResponseURL
        // (buyer browsers) and BackendURL keep separate buckets. The BackendURL
        // posts for EVERY order come from iPay88's few servers, so on that route
        // 60/min per address would be a site-wide cap on payments: a 429'd
        // callback waits for the expiry command's requery (unpaid_expiry_minutes,
        // 60 by default). There the 60/min is per payment (RefNo) instead, under
        // a 600/min per-address flood cap.
        RateLimiter::for('ipay88-callback', function (Request $request) {
            $key = 'ipay88-callback:'.$request->route()?->getName().'|'.ClientIp::bucket($request->ip());

            if ($request->route()?->getName() !== 'payments.ipay88.backend') {
                return Limit::perMinute(60)->by($key);
            }

            return [
                // json_encode: RefNo is caller input and may arrive as an array.
                Limit::perMinute(60)->by($key.'|'.json_encode($request->post('RefNo'))),
                Limit::perMinute(600)->by($key),
            ];
        });

        // Reset-link requests per (email, connection). ForgotPassword::sendResetLink()
        // allows 5/minute; an hour here because every hit is an email to the victim.
        RateLimiter::for('api-forgot', fn (Request $request) => Limit::perHour(5)->by(
            'forgot-password:'.Str::lower((string) $request->input('email')).'|'.ClientIp::bucket($request->ip()),
        ));

        // Register and ResetPassword both validate with Password::defaults(), but
        // nothing ever CONFIGURED the defaults — so the whole marketplace's rule
        // was `min(8)` and the reset form accepted `12345678` (found 2026-08-10
        // on the live preview's superadmin). Length alone stops nothing: the
        // common-password lists are all 8+ characters.
        //
        // uncompromised() is a k-anonymity check — only the first 5 characters of
        // the SHA-1 leave the server, never the password — and it FAILS OPEN if
        // the API is unreachable, so it can never lock a customer out.
        //
        // ponytail: uses the framework's default 30s HTTP timeout. Outbound HTTPS
        // is known good on this host (iPay88, EasyParcel, WhatsApp all call out),
        // so a hang is unlikely; if registration ever stalls, bind
        // UncompromisedVerifier to a NotPwnedVerifier with a short timeout.
        // The breach check is admin-switchable (security.breached_password_check,
        // default ON). Read INSIDE the closure, never at boot: this runs only when
        // a password is actually validated, so a fresh install still migrates
        // before the settings table exists, and flipping the toggle takes effect
        // without a deploy or a cache clear.
        //
        // min(8) sits outside the branch on purpose — the toggle turns off the
        // breach list, not the length floor. Switching it off must not quietly
        // restore the `12345678` rule that caused all of this.
        Password::defaults(function () {
            $rule = Password::min(8);

            return app(SecuritySettings::class)->breached_password_check
                ? $rule->uncompromised()
                : $rule;
        });

        // Superadmin bypass (bug #1). The `admin` role carries NO permissions —
        // it only gets you past EnsureAdmin — so every admin section is gated on
        // its own per-person grant. A superadmin sits above that and passes any
        // check, which is what keeps Staff itself reachable after the role was
        // emptied. Returning null (not false) for everyone else is deliberate:
        // it means "no opinion", so the normal permission resolution continues.
        Gate::before(fn ($user) => $user->is_superadmin ? true : null);

        // Section guards must survive the Livewire round trip. /livewire/update
        // re-applies only the middleware on Livewire's persistent list —
        // Authenticate and Authorize (`can:`) — so a component whose route is
        // guarded ONLY by EnsureAdmin/EnsureSeller (the admin dashboard and
        // notifications) stayed drivable from a leaked or stale snapshot after
        // the role was revoked. Both guards re-run per update from here.
        Livewire::addPersistentMiddleware([
            EnsureAdmin::class,
            EnsureSeller::class,
            // M-1: Livewire re-applies only its persistent list on
            // POST /livewire/update. Authenticate and Authorize are on its
            // defaults, so every `can:` survives — EnsureEmailIsVerified is not,
            // so an unverified user bounced at the page door could still drive
            // every action on it.
            EnsureEmailIsVerified::class,
        ]);

        // /up readiness probe (docs/10): the built-in health route dispatches
        // DiagnosingHealth — fail it if the database is unreachable.
        Event::listen(DiagnosingHealth::class, fn () => DB::connection()->getPdo());

        // Outbound order webhooks (M1.7) — explicit single registration.
        Event::listen(OrderPaid::class, [DispatchOrderWebhooks::class, 'onOrderPaid']);
        Event::listen(ProductRestocked::class, NotifyBackInStockSubscribers::class);
        Event::listen(SubOrderStatusChanged::class, [DispatchOrderWebhooks::class, 'onSubOrderStatusChanged']);

        // Affiliate last-click attribution snapshot at order creation (M2.5).
        Order::observe(AffiliateAttributionObserver::class);

        // Search embeddings stay fresh on product + metafield changes (M2.3).
        Product::observe(ProductEmbeddingObserver::class);
        ProductMetafield::observe(ProductMetafieldObserver::class);

        // A product may only cite its OWN store's halal certificate (H-6).
        // On the model, not in the form: the seller screen, the bulk importer
        // and every seeder reach the same column, and a rule enforced at one
        // call site is not an invariant.
        Product::observe(HalalCertificateBindingObserver::class);

        // Slug changes leave a 301 behind (docs/09 §F).
        Product::observe(SlugRedirectObserver::class);
        Store::observe(SlugRedirectObserver::class);
        Category::observe(SlugRedirectObserver::class);

        // Admin bell alerts (database only): pending stores, payout
        // requests, escalated/disputed returns, iPay88 signature mismatches.
        Store::observe(AdminAlertObserver::class);
        Payout::observe(AdminAlertObserver::class);
        ReturnRequest::observe(AdminAlertObserver::class);
        Payment::observe(AdminAlertObserver::class);

        // Plain MYR amount: @money($sen)
        Blade::directive('money', function (string $expression) {
            return "<?php echo \App\Support\Money::format($expression); ?>";
        });

        // Display-currency amount (≈ converted when non-MYR): @price($sen)
        Blade::directive('price', function (string $expression) {
            return "<?php echo app(\App\Services\CurrencyConverter::class)->display($expression); ?>";
        });
    }
}
