<?php

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SubOrderStatus;
use App\Livewire\Storefront\Account\Profile;
use App\Models\Order;
use App\Models\Store;
use App\Models\SubOrder;
use App\Models\User;
use App\Services\AccountDeletionService;
use App\Services\LedgerService;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;

// HB-DEL4 (HBT-06 = audit HBA-Z22-01): a seller cannot delete the account
// while the shop has an open sub-order or a completed one still inside its
// return window. VZ22-01a/01b are the audit checker's red checks
// (red-checks/Z22-HBA-Z22-01.php.txt), kept as they were written.

beforeEach(fn () => $this->seed(RoleSeeder::class));

function hbDel4Store(): Store
{
    $owner = User::factory()->create();
    $owner->assignRole('seller');

    return Store::factory()->approved()->create(['user_id' => $owner->id]);
}

function hbDel4Sub(Store $store, SubOrderStatus $status, PaymentMethod $method = PaymentMethod::Ipay88, array $extra = []): SubOrder
{
    $paid = $method !== PaymentMethod::Cod;
    $order = Order::factory()->create([
        'payment_method' => $method,
        'payment_status' => $paid ? PaymentStatus::Paid : PaymentStatus::Pending,
        'paid_at' => $paid ? now() : null,
        'placed_at' => now(),
        'subtotal_sen' => 20000,
        'shipping_total_sen' => 0,
        'discount_total_sen' => 0,
        'grand_total_sen' => 20000,
    ]);

    return SubOrder::factory()->status($status)->create(array_merge([
        'order_id' => $order->id,
        'store_id' => $store->id,
        'items_subtotal_sen' => 20000,
        'shipping_fee_sen' => 0,
        'total_sen' => 20000,
        'commission_rate' => '10.00',
    ], $extra));
}

function hbDel4Trashed(User $user): bool
{
    return User::withTrashed()->find($user->id)->trashed();
}

it('VZ22-01a API DELETE /me refuses a seller whose store has a paid sub-order not yet shipped', function () {
    $store = hbDel4Store();
    hbDel4Sub($store, SubOrderStatus::Confirmed);
    $owner = $store->user;

    $response = $this->withToken($owner->createToken('vz2-phone')->plainTextToken)
        ->deleteJson('/api/v1/me', ['password' => 'password']);

    expect($response->status())->toBe(409)
        ->and($response->json('error.message'))->toContain('1 open order')
        ->and(hbDel4Trashed($owner))->toBeFalse();
});

it('VZ22-01b a COD commission booked after the owner deleted the account is still chased', function () {
    $gone = hbDel4Store();
    $live = hbDel4Store();
    $deliveredAttrs = ['auto_complete_at' => now()->subMinute(), 'return_closes_at' => now()->addDays(7)];
    hbDel4Sub($gone, SubOrderStatus::Delivered, PaymentMethod::Cod, $deliveredAttrs);
    hbDel4Sub($live, SubOrderStatus::Delivered, PaymentMethod::Cod, $deliveredAttrs);
    $owner = $gone->user;

    Livewire::actingAs($owner)->test(Profile::class)
        ->set('delete_confirm', 'DELETE')
        ->set('delete_password', 'password')
        ->call('deleteAccount');

    Artisan::call('orders:auto-complete');
    Artisan::call('ledger:send-statements');
    $out = trim(Artisan::output());
    $ledger = app(LedgerService::class);

    // Correct: either the delete was refused, or the owed commission reaches someone.
    expect(hbDel4Trashed($owner) && $ledger->owedSen($gone->fresh()) > 0 && $out === 'Sent 1 statement(s).')->toBeFalse();
});

it('refuses the web profile delete with the count of open shop orders, every open status counts', function (SubOrderStatus $status) {
    $store = hbDel4Store();
    hbDel4Sub($store, $status);
    hbDel4Sub($store, SubOrderStatus::Shipped);
    $owner = $store->user;

    Livewire::actingAs($owner)->test(Profile::class)
        ->set('delete_confirm', 'DELETE')
        ->set('delete_password', 'password')
        ->call('deleteAccount')
        ->assertHasNoErrors()
        ->assertDispatched('toast', type: 'error', message: trans_choice('Your shop still has :count open order — wait until it is completed, cancelled or refunded and past its return window before deleting your account.|Your shop still has :count open orders — wait until they are completed, cancelled or refunded and past their return window before deleting your account.', 2));

    expect(hbDel4Trashed($owner))->toBeFalse();
})->with([
    'pending payment' => SubOrderStatus::PendingPayment,
    'confirmed' => SubOrderStatus::Confirmed,
    'processing' => SubOrderStatus::Processing,
    'delivered' => SubOrderStatus::Delivered,
    'return requested' => SubOrderStatus::ReturnRequested,
    'returned' => SubOrderStatus::Returned,
]);

it('a completed sub-order blocks until its return window closes, then the delete goes through as before', function () {
    $store = hbDel4Store();
    $owner = $store->user;
    $completed = hbDel4Sub($store, SubOrderStatus::Completed, extra: ['return_closes_at' => now()->addDay()]);
    // Delivered before return_closes_at existed: the window is delivered_at + today's setting.
    $legacy = hbDel4Sub($store, SubOrderStatus::Completed, extra: ['delivered_at' => now()->subDays(2), 'return_closes_at' => null]);
    hbDel4Sub($store, SubOrderStatus::Cancelled);
    hbDel4Sub($store, SubOrderStatus::Refunded);
    $deletion = app(AccountDeletionService::class);

    expect($deletion->blocker($owner))->toContain('2 open order');

    $completed->forceFill(['return_closes_at' => now()->subMinute()])->save();
    expect($deletion->blocker($owner))->toContain('1 open order');

    $legacy->forceFill(['delivered_at' => now()->subDays(60)])->save();
    expect($deletion->deleteUnlessBlocked($owner))->toBeNull()
        ->and(hbDel4Trashed($owner))->toBeTrue();
});

it('another shop\'s open orders never block a seller', function () {
    $store = hbDel4Store();
    hbDel4Sub(hbDel4Store(), SubOrderStatus::Processing);

    expect(app(AccountDeletionService::class)->deleteUnlessBlocked($store->user))->toBeNull();
});
