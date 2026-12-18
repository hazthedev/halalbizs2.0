<?php

use App\Enums\DocumentStatus;
use App\Enums\LedgerEntryStatus;
use App\Enums\LedgerEntryType;
use App\Enums\StoreStatus;
use App\Livewire\Admin\Sellers\Applications;
use App\Livewire\Admin\Sellers\StoreDetail;
use App\Livewire\Admin\Sellers\Stores;
use App\Models\Store;
use App\Models\StoreDocument;
use App\Models\User;
use App\Notifications\SellerApplicationDecision;
use App\Notifications\StoreReinstated;
use App\Notifications\StoreSuspended;
use App\Services\LedgerService;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
});

function sellersAdmin(): User
{
    $user = User::factory()->create(['two_factor_method' => 'email']); // admins need 2FA (EnsureAdmin)
    makeAdmin($user);

    return $user;
}

test('guests are redirected and non-admins get 403 on admin seller routes', function () {
    $this->get(route('admin.sellers.applications'))->assertRedirect(route('admin.login'));

    $buyer = User::factory()->create();
    $buyer->assignRole('buyer');

    $this->actingAs($buyer)->get(route('admin.sellers.applications'))->assertForbidden();
    $this->actingAs($buyer)->get(route('admin.sellers.stores'))->assertForbidden();

    $store = Store::factory()->approved()->create();
    $this->actingAs($buyer)->get(route('admin.sellers.stores.show', $store))->assertForbidden();
});

test('an admin can open the applications queue and the stores list', function () {
    $admin = sellersAdmin();

    $this->actingAs($admin)->get(route('admin.sellers.applications'))->assertOk();
    $this->actingAs($admin)->get(route('admin.sellers.stores'))->assertOk();
});

test('the applications queue lists pending stores only', function () {
    Store::factory()->create(['name' => 'Pending Mart']);
    Store::factory()->approved()->create(['name' => 'Approved Mart']);
    Store::factory()->create(['name' => 'Rejected Mart', 'status' => StoreStatus::Rejected]);

    Livewire::actingAs(sellersAdmin())
        ->test(Applications::class)
        ->assertSee('Pending Mart')
        ->assertDontSee('Approved Mart')
        ->assertDontSee('Rejected Mart');
});

test('approving an application approves the store, grants the seller role and notifies the owner', function () {
    Notification::fake();

    $store = Store::factory()->create();

    Livewire::actingAs(sellersAdmin())
        ->test(Applications::class)
        ->call('approve', $store->id)
        ->assertHasNoErrors();

    $store->refresh();

    expect($store->status)->toBe(StoreStatus::Approved)
        ->and($store->approved_at)->not->toBeNull()
        ->and($store->rejection_reason)->toBeNull()
        ->and($store->user->fresh()->hasRole('seller'))->toBeTrue();

    Notification::assertSentTo(
        $store->user,
        SellerApplicationDecision::class,
        fn (SellerApplicationDecision $notification) => $notification->decision === 'approved',
    );
});

test('rejecting an application requires a reason and stores it', function () {
    Notification::fake();

    $store = Store::factory()->create();

    $component = Livewire::actingAs(sellersAdmin())
        ->test(Applications::class)
        ->call('reject', $store->id)
        ->assertHasErrors(['rejectionReason' => 'required']);

    expect($store->fresh()->status)->toBe(StoreStatus::Pending);
    Notification::assertNothingSent();

    $component
        ->set('rejectionReason', 'SSM certificate was unreadable.')
        ->call('reject', $store->id)
        ->assertHasNoErrors();

    $store->refresh();

    expect($store->status)->toBe(StoreStatus::Rejected)
        ->and($store->rejection_reason)->toBe('SSM certificate was unreadable.')
        ->and($store->user->fresh()->hasRole('seller'))->toBeFalse();

    Notification::assertSentTo(
        $store->user,
        SellerApplicationDecision::class,
        fn (SellerApplicationDecision $notification) => $notification->decision === 'rejected'
            && $notification->reason === 'SSM certificate was unreadable.',
    );
});

test('application documents can be verified and rejected with notes', function () {
    $store = Store::factory()->create();
    $ssm = StoreDocument::create(['store_id' => $store->id, 'type' => 'ssm', 'status' => DocumentStatus::Pending]);
    $ic = StoreDocument::create(['store_id' => $store->id, 'type' => 'ic', 'status' => DocumentStatus::Pending]);

    Livewire::actingAs(sellersAdmin())
        ->test(Applications::class)
        ->call('verifyDocument', $ssm->id)
        ->set('docNotes.'.$ic->id, 'Too blurry to read.')
        ->call('rejectDocument', $ic->id);

    expect($ssm->fresh()->status)->toBe(DocumentStatus::Verified)
        ->and($ic->fresh()->status)->toBe(DocumentStatus::Rejected)
        ->and($ic->fresh()->notes)->toBe('Too blurry to read.');
});

test('KYC documents live on the private disk and only an admin can download them', function () {
    Storage::fake('local');

    $store = Store::factory()->create();
    $doc = StoreDocument::create(['store_id' => $store->id, 'type' => 'ic', 'status' => DocumentStatus::Pending]);
    $doc->addMediaFromString('%PDF-1.4 fake ic copy')
        ->usingFileName('ic.pdf')
        ->toMediaCollection('file');

    // Stored on the PRIVATE disk — never the web-served public one (no enumerable /storage URL).
    expect($doc->getFirstMedia('file')->disk)->toBe('local');

    $url = route('admin.sellers.documents.show', $doc);

    // Guest → login; buyer → 403; admin (sellers.manage) → streams the file.
    $this->get($url)->assertRedirect(route('admin.login'));

    $buyer = User::factory()->create();
    $buyer->assignRole('buyer');
    $this->actingAs($buyer)->get($url)->assertForbidden();

    $this->actingAs(sellersAdmin())->get($url)->assertOk();
});

test('the stores list shows decided stores, hides pending ones and searches by owner email', function () {
    $approved = Store::factory()->approved()->create(['name' => 'Approved Mart']);
    Store::factory()->approved()->create(['name' => 'Another Shop']);
    Store::factory()->create(['name' => 'Pending Mart']);

    Livewire::actingAs(sellersAdmin())
        ->test(Stores::class)
        ->assertSee('Approved Mart')
        ->assertSee('Another Shop')
        ->assertDontSee('Pending Mart')
        ->set('search', $approved->user->email)
        ->assertSee('Approved Mart')
        ->assertDontSee('Another Shop');
});

test('a store can be suspended with a reason and reinstated', function () {
    Notification::fake();

    $store = Store::factory()->approved()->create();
    $store->user->assignRole('seller');

    $component = Livewire::actingAs(sellersAdmin())
        ->test(StoreDetail::class, ['store' => $store])
        ->call('suspend')
        ->assertHasErrors(['suspendReason' => 'required']);

    expect($store->fresh()->status)->toBe(StoreStatus::Approved);

    $component
        ->set('suspendReason', 'Repeated counterfeit listings.')
        ->call('suspend')
        ->assertHasNoErrors();

    $store->refresh();

    expect($store->status)->toBe(StoreStatus::Suspended)
        ->and($store->rejection_reason)->toBe('Repeated counterfeit listings.');

    Notification::assertSentTo($store->user, StoreSuspended::class);

    $component->call('reinstate');

    $store->refresh();

    expect($store->status)->toBe(StoreStatus::Approved)
        ->and($store->rejection_reason)->toBeNull()
        ->and($store->user->hasRole('seller'))->toBeTrue();

    Notification::assertSentTo($store->user, StoreReinstated::class);
});

// HBT-15 (HBA-U10-01): Reinstate only undoes a suspension, never approves.
test('reinstate refuses a store that is not suspended and writes nothing', function (StoreStatus $status) {
    Notification::fake();
    $store = Store::factory()->create([
        'status' => $status,
        'approved_at' => $status === StoreStatus::Approved ? now() : null,
        'rejection_reason' => 'Kept as is',
    ]);

    Livewire::actingAs(sellersAdmin())->test(StoreDetail::class, ['store' => $store])
        ->call('reinstate')
        ->assertDispatched('toast', type: 'error');

    expect($store->fresh())->status->toBe($status)->rejection_reason->toBe('Kept as is');
    Notification::assertNothingSent();
})->with(['pending' => StoreStatus::Pending, 'rejected' => StoreStatus::Rejected, 'approved' => StoreStatus::Approved]);

test('a never-approved store goes back to its own status on reinstate, never live', function (StoreStatus $before) {
    Notification::fake();
    $owner = User::factory()->create();
    $store = Store::factory()->create(['user_id' => $owner->id, 'status' => $before]);
    $admin = sellersAdmin();

    Livewire::actingAs($admin)->test(StoreDetail::class, ['store' => $store])
        ->set('suspendReason', 'Parked while we check things')->call('suspend');
    expect($store->fresh()->status)->toBe(StoreStatus::Suspended);

    Livewire::actingAs($admin)->test(StoreDetail::class, ['store' => $store->fresh()])
        ->call('reinstate')
        ->assertDispatched('toast');

    expect($store->fresh()->status)->toBe($before)
        ->and($owner->fresh()->hasRole('seller'))->toBeFalse();
    Notification::assertNotSentTo($owner, StoreReinstated::class);
    // No redirect loop: the owner's status page renders.
    $this->actingAs($owner->fresh())->get(route('seller.status'))->assertOk();
})->with(['pending' => StoreStatus::Pending, 'rejected' => StoreStatus::Rejected]);

test('the commission override saves, clears and validates the range', function () {
    $store = Store::factory()->approved()->create();

    $component = Livewire::actingAs(sellersAdmin())
        ->test(StoreDetail::class, ['store' => $store])
        ->set('commissionRate', '7.5')
        ->call('saveCommission')
        ->assertHasNoErrors();

    expect($store->fresh()->commission_rate)->toBe('7.50');

    $component->set('commissionRate', '150')
        ->call('saveCommission')
        ->assertHasErrors(['commissionRate' => 'max']);

    expect($store->fresh()->commission_rate)->toBe('7.50');

    $component->set('commissionRate', '')
        ->call('saveCommission')
        ->assertHasNoErrors();

    expect($store->fresh()->commission_rate)->toBeNull();
});

// HBT-07 (HB-DEC-1204a ruling 7): commission and settlement are finance-only.

function sellersOnlyAdmin(): User
{
    $user = User::factory()->create(['two_factor_method' => 'email']);
    $user->assignRole('admin');
    $user->syncPermissions(['sellers.manage']);

    return $user->fresh();
}

function owingStore(int $sen = 5000): Store
{
    $store = Store::factory()->approved()->create(['commission_rate' => '10.00']);
    $store->ledgerEntries()->create(['type' => LedgerEntryType::Commission, 'amount_sen' => -$sen, 'status' => LedgerEntryStatus::Available, 'description' => 'debt']);

    return $store;
}

test('a sellers.manage-only admin opens the store page but sees no commission or settlement form', function () {
    $store = owingStore();

    $this->actingAs(sellersOnlyAdmin())->get(route('admin.sellers.stores.show', $store))
        ->assertOk()
        ->assertSee('Suspend store')
        ->assertDontSee('Save override')
        ->assertDontSee('Record settlement');
});

test('a sellers.manage-only admin cannot save a store commission rate', function () {
    $store = owingStore();

    Livewire::actingAs(sellersOnlyAdmin())
        ->test(StoreDetail::class, ['store' => $store])
        ->set('commissionRate', '0')
        ->call('saveCommission')
        ->assertForbidden();

    expect($store->fresh()->commission_rate)->toBe('10.00');
});

test('a sellers.manage-only admin cannot record a settlement', function () {
    $store = owingStore(5000);

    Livewire::actingAs(sellersOnlyAdmin())
        ->test(StoreDetail::class, ['store' => $store])
        ->set('settleAmount', '50.00')->set('settleReference', 'TX1')
        ->call('recordSettlement')
        ->assertForbidden();

    expect($store->ledgerEntries()->where('type', LedgerEntryType::Settlement)->exists())->toBeFalse();
});

test('a settlement records the acting admin in the activity log', function () {
    $store = owingStore(5000);
    $admin = sellersAdmin();

    Livewire::actingAs($admin)
        ->test(StoreDetail::class, ['store' => $store])
        ->set('settleAmount', '30.00')->set('settleReference', 'TX7')
        ->call('recordSettlement')
        ->assertHasNoErrors();

    $log = Activity::query()->where('log_name', 'ledger')->sole();

    expect($log->causer_id)->toBe($admin->id)
        ->and($log->subject_id)->toBe($store->id)
        ->and($log->properties['amount_sen'])->toBe(3000)
        ->and($log->properties['reference'])->toBe('TX7');
});

test('a settlement note longer than the ledger description fits is a validation error, not a 500', function () {
    $store = owingStore(5000);

    Livewire::actingAs(sellersAdmin())
        ->test(StoreDetail::class, ['store' => $store])
        ->set('settleAmount', '30.00')->set('settleReference', str_repeat('R', 100))->set('settleNote', str_repeat('n', 121))
        ->call('recordSettlement')
        ->assertHasErrors(['settleNote' => 'max']);
});

test('a superadmin with no section grants still saves commission and records a settlement', function () {
    $store = owingStore(5000);
    $super = User::factory()->create(['two_factor_method' => 'email']);
    $super->assignRole('admin');
    $super->forceFill(['is_superadmin' => true])->save();

    Livewire::actingAs($super->fresh())
        ->test(StoreDetail::class, ['store' => $store])
        ->set('commissionRate', '8')->call('saveCommission')->assertHasNoErrors()
        ->set('settleAmount', '50.00')->set('settleReference', 'TX2')->call('recordSettlement')->assertHasNoErrors();

    expect($store->fresh()->commission_rate)->toBe('8.00')
        ->and(app(LedgerService::class)->owedSen($store))->toBe(0);
});
