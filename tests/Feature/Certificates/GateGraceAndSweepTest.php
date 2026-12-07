<?php

// HB-GATE1 (audit HBA-U07-01 and HBA-U07-02, 2026-12). Copied from the audit's
// hunter and checker red checks and renamed to say the behaviour they keep.
// WHIP is never contacted: the directory is mocked, or `whip` points at
// in-memory SQLite inside the test.

use App\Enums\CertificateStatus;
use App\Enums\ProductStatus;
use App\Livewire\Admin\Catalog\Certificates as AdminCertificates;
use App\Livewire\Seller\Certificates\Form as CertificateForm;
use App\Livewire\Seller\Products\Index as SellerProducts;
use App\Models\Category;
use App\Models\HalalCertificate;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Notifications\HalalCertificateDecision;
use App\Notifications\HalalCertificateWatch;
use App\Services\ProductPublishPolicy;
use App\Services\Whip\WhipDirectory;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    config(['halal.gate_enforced_from' => now()->subDay()->toDateString()]);
});

function gate1Seller(array $store = []): User
{
    Role::firstOrCreate(['name' => 'seller', 'guard_name' => 'web']);
    $user = User::factory()->create();
    $user->assignRole('seller');
    Store::factory()->approved()->create(['user_id' => $user->id] + $store);

    return $user->fresh();
}

function gate1Admin(): User
{
    test()->seed(RoleSeeder::class);
    $admin = User::factory()->create(['two_factor_method' => 'email']);
    $admin->assignRole('admin');
    $admin->syncPermissions(['certificates.manage']);

    return $admin->fresh();
}

function gate1Cert(int $storeId, CertificateStatus $status, array $force = []): HalalCertificate
{
    $cert = HalalCertificate::create([
        'store_id' => $storeId,
        'number' => 'MY-JKM-'.fake()->unique()->numberBetween(1000, 9999).'-707',
        'issuing_body' => 'JAKIM',
        'issuing_body_name' => 'JAKIM',
        'holder_name' => 'Gate Holder',
        'valid_from' => now()->subMonth(),
        'valid_to' => now()->addYear(),
    ]);
    $cert->forceFill(['status' => $status] + $force)->save();

    return $cert;
}

function gate1Category(?bool $gated = true): Category
{
    return Category::factory()->create(['requires_halal_certificate' => $gated]);
}

function gate1WhipTables(string $certNo, string $ssm): void
{
    config(['database.connections.whip' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
    DB::purge('whip');
    $s = Schema::connection('whip');
    $s->create('halal_applications', function ($t) {
        $t->id();
        $t->unsignedBigInteger('user_id')->default(1);
        $t->string('application_no')->default('A');
        $t->unsignedBigInteger('certification_body_id')->default(1);
        $t->string('status');
    });
    $s->create('halal_application_certificates', function ($t) {
        $t->id();
        $t->unsignedBigInteger('application_id');
        $t->string('certificate_no')->nullable();
        $t->date('valid_from')->nullable();
        $t->date('valid_to')->nullable();
        $t->text('services_text')->nullable();
    });
    $s->create('halal_application_company_profiles', function ($t) {
        $t->id();
        $t->unsignedBigInteger('user_id')->default(1);
        $t->unsignedBigInteger('application_id');
        $t->string('company_name')->nullable();
        $t->string('registration_number')->nullable();
    });
    $s->create('halal_application_products', function ($t) {
        $t->id();
        $t->unsignedBigInteger('application_id');
        $t->string('product_name');
        $t->string('brand_name')->nullable();
        $t->string('barcode')->nullable();
    });
    $s->create('certification_bodies', function ($t) {
        $t->id();
        $t->string('name');
    });
    $w = DB::connection('whip');
    $w->table('certification_bodies')->insert(['id' => 1, 'name' => 'Test CB']);
    $app = $w->table('halal_applications')->insertGetId(['status' => 'certified']);
    $w->table('halal_application_certificates')->insert([
        'application_id' => $app, 'certificate_no' => $certNo,
        'valid_from' => now()->subMonth()->toDateString(), 'valid_to' => now()->addYear()->toDateString(),
    ]);
    $w->table('halal_application_company_profiles')->insert([
        'application_id' => $app, 'company_name' => 'U07C Foods Sdn Bhd', 'registration_number' => $ssm,
    ]);
}

// ── HBA-U07-01: the review grace belongs to a certificate under review ─────

// Checker red check U07C-01.
it('ends the grace when an admin rejects a certificate, and an unchanged re-send buys no new grace', function () {
    $this->mock(WhipDirectory::class, fn ($m) => $m->shouldReceive('check')->andReturn(['not_found', null]));
    $seller = gate1Seller();
    $admin = gate1Admin();
    $product = Product::factory()->create([
        'store_id' => $seller->store->id,
        'category_id' => gate1Category()->id,
        'status' => ProductStatus::Delisted,
    ]);

    Livewire::actingAs($seller)->test(CertificateForm::class)
        ->set('number', 'FAKE-0001')->set('issuingBody', 'JAKIM')->set('holderName', 'Nobody Sdn Bhd')
        ->set('validFrom', now()->subMonth()->toDateString())->set('validTo', now()->addYear()->toDateString())
        ->set('document', UploadedFile::fake()->create('blank.pdf', 10, 'application/pdf'))
        ->set('covered', [$product->id])
        ->call('save')->assertHasNoErrors();
    $cert = HalalCertificate::where('number', 'FAKE-0001')->firstOrFail();

    Livewire::actingAs($admin)->test(AdminCertificates::class)
        ->set('filter', 'pending')
        ->set('rejectionReason', 'This is not a certificate')
        ->call('reject', $cert->id)->assertHasNoErrors();
    expect($cert->fresh()->status)->toBe(CertificateStatus::Rejected);

    Livewire::actingAs($seller)->test(SellerProducts::class)->call('relist', $product->id);
    $afterReject = $product->fresh()->status;

    Product::whereKey($product->id)->update(['status' => ProductStatus::Delisted]);
    $this->travel(30)->days();
    Livewire::actingAs($seller)->test(CertificateForm::class, ['certificate' => $cert->fresh()])
        ->call('save')->assertHasNoErrors();
    Livewire::actingAs($seller)->test(SellerProducts::class)->call('relist', $product->id);
    $afterResend = $product->fresh()->status;

    expect([$afterReject->value, $afterResend->value])->toBe(['delisted', 'delisted']);
});

// Hunter red check 2.
it('does not let a gated product relist on a certificate rejected inside its grace window', function () {
    $seller = gate1Seller();
    $cert = gate1Cert($seller->store->id, CertificateStatus::Rejected, [
        'submitted_at' => now()->subDays(2), 'reviewed_at' => now()->subDay(), 'review_note' => 'Not your company',
    ]);
    $product = Product::factory()->create([
        'store_id' => $seller->store->id, 'category_id' => gate1Category()->id,
        'halal_certificate_id' => $cert->id, 'status' => ProductStatus::Delisted,
    ]);

    Livewire::actingAs($seller)->test(SellerProducts::class)->call('relist', $product->id);

    expect($product->fresh()->status)->toBe(ProductStatus::Delisted);
});

it('starts a new grace when the seller re-sends with a new scan or after an approval', function () {
    $this->mock(WhipDirectory::class, fn ($m) => $m->shouldReceive('check')->andReturn(['not_found', null]));
    $seller = gate1Seller();
    $rejected = gate1Cert($seller->store->id, CertificateStatus::Rejected, ['submitted_at' => now()->subDays(30)]);
    $approved = gate1Cert($seller->store->id, CertificateStatus::Approved, ['submitted_at' => now()->subYear()]);
    $approved->addMedia(UploadedFile::fake()->create('scan.pdf', 10, 'application/pdf'))->toMediaCollection('document');

    Livewire::actingAs($seller)->test(CertificateForm::class, ['certificate' => $rejected])
        ->set('document', UploadedFile::fake()->create('clearer.pdf', 10, 'application/pdf'))
        ->call('save')->assertHasNoErrors();
    Livewire::actingAs($seller)->test(CertificateForm::class, ['certificate' => $approved->fresh()])
        ->call('save')->assertHasNoErrors();

    expect($rejected->fresh()->submitted_at->isToday())->toBeTrue()
        ->and($approved->fresh()->status)->toBe(CertificateStatus::Pending)
        ->and($approved->fresh()->submitted_at->isToday())->toBeTrue();
});

// ── HBA-U07-02: the daily watch takes blocked listings off sale ────────────

// Hunter red check 3, plus the seller notice and the relist on approval.
it('takes a live gated product off sale after its certificate is rejected, tells the seller, and relists on approval', function () {
    Notification::fake();
    $admin = gate1Admin();
    $seller = gate1Seller();
    $cert = gate1Cert($seller->store->id, CertificateStatus::Approved, ['submitted_at' => now()->subMonths(2)]);
    $product = Product::factory()->create([
        'store_id' => $seller->store->id, 'category_id' => gate1Category()->id,
        'halal_certificate_id' => $cert->id, 'status' => ProductStatus::Live,
    ]);

    Livewire::actingAs($admin)->test(AdminCertificates::class)
        ->set('filter', 'approved')
        ->set('rejectionReason', 'Certificate withdrawn by JAKIM')
        ->call('reject', $cert->id)->assertHasNoErrors();
    expect($cert->fresh()->status)->toBe(CertificateStatus::Rejected);

    Artisan::call('certificates:watch-expiry');
    Artisan::call('certificates:watch-expiry'); // a second run changes nothing

    expect($product->fresh()->status)->toBe(ProductStatus::Delisted)
        ->and($product->fresh()->halal_delisted_at)->not->toBeNull();
    Notification::assertSentToTimes($seller, HalalCertificateWatch::class, 1);
    Notification::assertSentTo($seller, HalalCertificateWatch::class,
        fn ($n) => $n->state === 'blocked' && $n->affectedProducts === 1 && $n->certificate?->is($cert));

    // Approval relists it, exactly as a renewal does after expiry.
    $cert->fresh()->forceFill(['status' => CertificateStatus::Approved])->save();
    Artisan::call('certificates:watch-expiry');

    expect($product->fresh()->status)->toBe(ProductStatus::Live)
        ->and($product->fresh()->halal_delisted_at)->toBeNull();
});

// Checker red check U07C-02.
it('takes a gated product out of the buyer catalogue when the WHIP sync withdraws its certificate', function () {
    gate1WhipTables('WH-U07C-2', '202001-000772');
    DB::connection('whip')->table('halal_applications')->update(['status' => 'revoked']);
    $seller = gate1Seller(['registration_no' => '202001000772', 'registration_verified_at' => now()]);
    $cert = HalalCertificate::create([
        'store_id' => $seller->store->id, 'number' => 'WH-U07C-2', 'issuing_body' => 'WHIP',
        'issuing_body_name' => 'WHIP', 'holder_name' => 'U07C Foods Sdn Bhd',
        'valid_from' => now()->subMonth(), 'valid_to' => now()->addYear(),
    ]);
    $cert->forceFill([
        'status' => CertificateStatus::Approved, 'source' => 'whip', 'whip_answer' => 'verified',
        'whip_synced_at' => now(), 'submitted_at' => now()->subMonths(2), 'reviewed_at' => now()->subMonths(2),
        'whip_application_id' => 1,
    ])->save();
    $product = Product::factory()->create([
        'store_id' => $seller->store->id,
        'category_id' => gate1Category()->id,
        'halal_certificate_id' => $cert->id, 'status' => ProductStatus::Live,
    ]);

    Artisan::call('certificates:sync-whip');
    expect($cert->fresh()->status)->toBe(CertificateStatus::Rejected);

    expect(Product::query()->live()->whereKey($product->id)->exists())->toBeFalse();
});

it('takes down a pre-gate listing with no certificate, under a gated parent, and nothing outside gated categories', function () {
    Notification::fake();
    $seller = gate1Seller();
    $rejected = gate1Cert($seller->store->id, CertificateStatus::Rejected);
    $child = Category::factory()->create(['parent_id' => gate1Category()->id, 'requires_halal_certificate' => null]);
    $uncertified = Product::factory()->create(['store_id' => $seller->store->id, 'category_id' => $child->id, 'status' => ProductStatus::Live]);
    $prayerMat = Product::factory()->create([
        'store_id' => $seller->store->id, 'category_id' => gate1Category(false)->id,
        'halal_certificate_id' => $rejected->id, 'status' => ProductStatus::Live,
    ]);
    // Another store: this one has a rejection, which ends grace store-wide (HB-GATE2).
    $other = gate1Seller()->store;
    $inGrace = Product::factory()->create([
        'store_id' => $other->id, 'category_id' => gate1Category()->id, 'status' => ProductStatus::Live,
        'halal_certificate_id' => gate1Cert($other->id, CertificateStatus::Pending, ['submitted_at' => now()->subDay()])->id,
    ]);

    Artisan::call('certificates:watch-expiry');

    expect($uncertified->fresh()->status)->toBe(ProductStatus::Delisted)
        ->and($prayerMat->fresh()->status)->toBe(ProductStatus::Live)
        ->and($inGrace->fresh()->status)->toBe(ProductStatus::Live);
    Notification::assertSentTo($seller, HalalCertificateWatch::class,
        fn ($n) => $n->state === 'blocked' && $n->certificate === null && $n->affectedProducts === 1);

    // Report-only gate: the sweep touches nothing.
    config(['halal.gate_enforced_from' => null]);
    Product::whereKey($uncertified->id)->update(['status' => ProductStatus::Live, 'halal_delisted_at' => null]);
    Artisan::call('certificates:watch-expiry');
    expect($uncertified->fresh()->status)->toBe(ProductStatus::Live);
});

it('tells the seller on rejection that gated products come off sale', function () {
    $seller = gate1Seller();
    $cert = gate1Cert($seller->store->id, CertificateStatus::Rejected);

    $mail = (new HalalCertificateDecision($cert, 'rejected', 'Blurry scan'))->toMail($seller);

    expect(implode(' ', $mail->introLines))->not->toContain('stay on sale')
        ->toContain('off sale');
});

// Reviewer (HB-GATE1 gate): halal_delisted_at marks "the watch took this
// down". A seller who relists in the grace and then delists on purpose must
// not be relisted by the restore sweep when the certificate is approved.
it('does not relist a product the seller delisted on purpose after relisting it', function () {
    Notification::fake();
    $this->mock(WhipDirectory::class, fn ($m) => $m->shouldReceive('check')->andReturn(['not_found', null]));
    $seller = gate1Seller();
    // Grace run out, never rejected: a rejection would end grace store-wide
    // until an approval (HB-GATE2), and this test needs the new-scan grace.
    $cert = gate1Cert($seller->store->id, CertificateStatus::Pending, ['submitted_at' => now()->subDays(30)]);
    $cert->addMedia(UploadedFile::fake()->create('scan.pdf', 10, 'application/pdf'))->toMediaCollection('document');
    $product = Product::factory()->create([
        'store_id' => $seller->store->id, 'category_id' => gate1Category()->id,
        'halal_certificate_id' => $cert->id, 'status' => ProductStatus::Live,
    ]);

    Artisan::call('certificates:watch-expiry');
    expect($product->fresh()->halal_delisted_at)->not->toBeNull();

    // New scan: a new grace, so the seller may relist; then takes it down.
    Livewire::actingAs($seller)->test(CertificateForm::class, ['certificate' => $cert->fresh()])
        ->set('document', UploadedFile::fake()->create('clearer.pdf', 10, 'application/pdf'))
        ->set('covered', [$product->id])
        ->call('save')->assertHasNoErrors();
    Livewire::actingAs($seller)->test(SellerProducts::class)->call('relist', $product->id);
    expect($product->fresh()->status)->toBe(ProductStatus::Live)
        ->and($product->fresh()->halal_delisted_at)->toBeNull();
    Livewire::actingAs($seller)->test(SellerProducts::class)->call('delist', $product->id);

    $cert->fresh()->forceFill(['status' => CertificateStatus::Approved])->save();
    Artisan::call('certificates:watch-expiry');

    expect($product->fresh()->status)->toBe(ProductStatus::Delisted);
});

// ── HB-GATE2 (HB-DEC-1204a ruling 1): no grace after a rejection ───────────
// A seller with no real certificate re-submitted with a new number or a new
// row and got a fresh 14 days on sale, again and again. After any rejection
// the store's gated products get no grace on any certificate until one of its
// certificates is approved.

function gate2Submit(User $seller, ?HalalCertificate $cert, string $number, array $covered): HalalCertificate
{
    $form = Livewire::actingAs($seller)->test(CertificateForm::class, $cert ? ['certificate' => $cert] : [])
        ->set('number', $number)->set('covered', $covered);
    if ($cert === null) {
        $form->set('issuingBody', 'JAKIM')->set('holderName', 'Nobody Sdn Bhd')
            ->set('validFrom', now()->subMonth()->toDateString())->set('validTo', now()->addYear()->toDateString())
            ->set('document', UploadedFile::fake()->create('scan.pdf', 10, 'application/pdf'));
    }
    $form->call('save')->assertHasNoErrors();

    return HalalCertificate::where('number', $number)->firstOrFail();
}

it('gives no grace on a new row or a changed number once the store has a rejection', function () {
    $this->mock(WhipDirectory::class, fn ($m) => $m->shouldReceive('check')->andReturn(['not_found', null]));
    $seller = gate1Seller();
    $rejected = gate1Cert($seller->store->id, CertificateStatus::Rejected, ['submitted_at' => now()->subDays(3)]);
    $rejected->addMedia(UploadedFile::fake()->create('scan.pdf', 10, 'application/pdf'))->toMediaCollection('document');
    $onNew = Product::factory()->create(['store_id' => $seller->store->id, 'category_id' => gate1Category()->id]);
    $onEdited = Product::factory()->create(['store_id' => $seller->store->id, 'category_id' => gate1Category()->id]);

    gate2Submit($seller, null, 'FAKE-NEW-0002', [$onNew->id]);
    gate2Submit($seller, $rejected->fresh(), 'FAKE-EDIT-0003', [$onEdited->id]);

    $policy = app(ProductPublishPolicy::class);
    expect($policy->blockedReason($onNew->fresh()))->not->toBeNull()
        ->and($policy->blockedReason($onEdited->fresh()))->not->toBeNull();
});

it('keeps grace on a renewal of an approved certificate, and any approval brings grace back', function () {
    $this->mock(WhipDirectory::class, fn ($m) => $m->shouldReceive('check')->andReturn(['not_found', null]));
    $admin = gate1Admin();
    $seller = gate1Seller();
    $approved = gate1Cert($seller->store->id, CertificateStatus::Approved, ['submitted_at' => now()->subYear(), 'reviewed_at' => now()->subYear()]);
    $approved->addMedia(UploadedFile::fake()->create('scan.pdf', 10, 'application/pdf'))->toMediaCollection('document');
    gate1Cert($seller->store->id, CertificateStatus::Rejected);
    $renewed = Product::factory()->create(['store_id' => $seller->store->id, 'category_id' => gate1Category()->id]);
    $fresh = Product::factory()->create(['store_id' => $seller->store->id, 'category_id' => gate1Category()->id]);
    $policy = app(ProductPublishPolicy::class);

    gate2Submit($seller, $approved->fresh(), $approved->number, [$renewed->id]);
    $new = gate2Submit($seller, null, 'FAKE-NEW-0004', [$fresh->id]);
    expect($approved->fresh()->status)->toBe(CertificateStatus::Pending)
        ->and($policy->blockedReason($renewed->fresh()))->toBeNull()
        ->and($policy->blockedReason($fresh->fresh()))->not->toBeNull();

    Livewire::actingAs($admin)->test(AdminCertificates::class)
        ->set('filter', 'pending')->call('approve', $approved->id)->assertHasNoErrors();

    expect($new->fresh()->status)->toBe(CertificateStatus::Pending)
        ->and($policy->blockedReason($fresh->fresh()))->toBeNull();
});

it('lets the nightly sweep take down a listing in grace once the store has a rejection', function () {
    Notification::fake();
    $seller = gate1Seller();
    $product = Product::factory()->create([
        'store_id' => $seller->store->id, 'category_id' => gate1Category()->id, 'status' => ProductStatus::Live,
        'halal_certificate_id' => gate1Cert($seller->store->id, CertificateStatus::Pending, ['submitted_at' => now()->subDay()])->id,
    ]);
    gate1Cert($seller->store->id, CertificateStatus::Rejected);

    Artisan::call('certificates:watch-expiry');

    expect($product->fresh()->status)->toBe(ProductStatus::Delisted);
});

it('says on the reject mail and the seller form that gated products stay off sale until a certificate is approved', function () {
    $seller = gate1Seller();
    $cert = gate1Cert($seller->store->id, CertificateStatus::Rejected);

    $mail = (new HalalCertificateDecision($cert, 'rejected', 'Blurry scan'))->toMail($seller);

    expect(implode(' ', $mail->introLines))->toContain('until we approve a certificate');
    // fresh(): the cached store relation predates the rejection, as a new request would not.
    Livewire::actingAs($seller->fresh())->test(CertificateForm::class)->assertSee('until we approve a certificate');
});

// Reviewer (HB-GATE2 gate): an approved certificate edited to another number
// or body is another certificate, not a renewal. Otherwise a store with a
// rejection ticks the rejected certificate's products onto it, types a fresh
// number, and gets 14 days on sale again.
it('gives no grace when an approved certificate is edited to a new number or body after a rejection', function () {
    $this->mock(WhipDirectory::class, fn ($m) => $m->shouldReceive('check')->andReturn(['not_found', null]));
    $seller = gate1Seller();
    $approved = gate1Cert($seller->store->id, CertificateStatus::Approved, ['submitted_at' => now()->subYear(), 'reviewed_at' => now()->subYear()]);
    $approved->addMedia(UploadedFile::fake()->create('scan.pdf', 10, 'application/pdf'))->toMediaCollection('document');
    $rejected = gate1Cert($seller->store->id, CertificateStatus::Rejected);
    $moved = Product::factory()->create(['store_id' => $seller->store->id, 'category_id' => gate1Category()->id, 'halal_certificate_id' => $rejected->id]);

    Livewire::actingAs($seller)->test(CertificateForm::class, ['certificate' => $approved->fresh()])
        ->set('number', 'FAKE-OTHER-0005')->set('issuingBody', 'MUIS')
        ->set('document', UploadedFile::fake()->create('other.pdf', 10, 'application/pdf'))
        ->set('covered', [$moved->id])->call('save')->assertHasNoErrors();

    expect($moved->fresh()->halal_certificate_id)->toBe($approved->id)
        ->and($approved->fresh()->reviewed_at)->toBeNull()
        ->and(app(ProductPublishPolicy::class)->blockedReason($moved->fresh()))->not->toBeNull();
});
