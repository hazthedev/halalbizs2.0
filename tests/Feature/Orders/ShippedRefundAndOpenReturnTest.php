<?php

/*
 * HBT-04 (HBA-U03-06): an admin can refund a paid sub-order stuck in `shipped`.
 * HBT-05 (HBA-U03-01): confirm-received / auto-complete never complete a
 * sub-order with an open return. V01 and V06 are the audit checker's red checks
 * (audit 2026-12-02), kept as written.
 */

use App\Enums\ActorType;
use App\Enums\GatewayPaymentStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\ReturnStatus;
use App\Enums\SubOrderStatus;
use App\Exceptions\InvalidTransitionException;
use App\Livewire\Admin\Orders\Detail as AdminOrderDetail;
use App\Livewire\Admin\Orders\Returns as AdminReturns;
use App\Livewire\Storefront\Account\OrderDetail as BuyerOrderDetail;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ReturnReason;
use App\Models\ReturnRequest;
use App\Models\Store;
use App\Models\SubOrder;
use App\Models\User;
use App\Services\OrderService;
use App\Services\ReturnService;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    Notification::fake();
    Storage::fake('local');
    Storage::fake('public');
});

function hbsub1_buyer(): User
{
    $buyer = User::factory()->create();
    $buyer->assignRole('buyer');

    return $buyer;
}

function hbsub1_api(User $user)
{
    app('auth')->forgetGuards();

    return test()->withToken($user->createToken('pest-phone')->plainTextToken);
}

function hbsub1_reason(): ReturnReason
{
    return ReturnReason::firstOrCreate(['position' => 0], ['label' => ['en' => 'Damaged'], 'is_active' => true]);
}

function hbsub1_sub(Order $order, SubOrderStatus $status, array $attributes = []): SubOrder
{
    return SubOrder::factory()->status($status)->create(array_merge([
        'order_id' => $order->id,
        'store_id' => Store::factory()->approved()->create()->id,
        'items_subtotal_sen' => 10000,
        'shipping_fee_sen' => 500,
        'shop_discount_sen' => 0,
        'total_sen' => 10500,
        'commission_rate' => '5.00',
    ], $attributes));
}

function hbsub1_admin(): User
{
    return makeAdmin(User::factory()->create(['two_factor_method' => 'email']));
}

function hbsub1_paidShipped(User $buyer): SubOrder
{
    $order = Order::factory()->paid()->create(['user_id' => $buyer->id, 'payment_method' => PaymentMethod::Ipay88,
        'subtotal_sen' => 10000, 'shipping_total_sen' => 500, 'grand_total_sen' => 10500]);
    Payment::create(['order_id' => $order->id, 'gateway' => PaymentMethod::Ipay88, 'ref_no' => $order->order_no.'-1',
        'amount_sen' => 10500, 'currency' => 'MYR', 'status' => GatewayPaymentStatus::Success, 'paid_at' => now()]);

    return hbsub1_sub($order, SubOrderStatus::Shipped, ['shipped_at' => now()->subDays(45)]);
}

// V01 (checker): buyer files a return through the API, then confirm-received through the API.
test('V01 a return filed in the app stays refundable after the buyer taps confirm-received', function () {
    $buyer = hbsub1_buyer();
    $order = Order::factory()->paid()->create(['user_id' => $buyer->id, 'payment_method' => PaymentMethod::Cod]);
    $sub = hbsub1_sub($order, SubOrderStatus::Delivered, ['delivered_at' => now()->subDay(), 'return_closes_at' => now()->addDays(6)]);

    hbsub1_api($buyer)->post("/api/v1/orders/{$sub->id}/return", [
        'reason_id' => hbsub1_reason()->id, 'note' => 'cracked',
    ], ['Accept' => 'application/json'])->assertStatus(201);

    $confirm = hbsub1_api($buyer)->postJson("/api/v1/orders/{$sub->id}/confirm-received");
    fwrite(STDERR, "V01 confirm-received status={$confirm->status()} sub-order=".$sub->fresh()->status->value."\n");

    $request = ReturnRequest::where('sub_order_id', $sub->id)->firstOrFail();
    $request->update(['status' => ReturnStatus::Escalated]); // seller silent 48h → cron label

    Livewire::actingAs(hbsub1_admin())->test(AdminReturns::class)
        ->call('openResolve', $request->id)->call('refundBuyer');

    expect($sub->fresh()->status)->toBe(SubOrderStatus::Refunded);
});

// V06 (checker): paid sub-order stuck in shipped.
test('V06 an admin can resolve a paid sub-order stuck in shipped', function () {
    $buyer = hbsub1_buyer();
    $sub = hbsub1_paidShipped($buyer);

    $admin = hbsub1_admin();
    Livewire::actingAs($admin)->test(AdminOrderDetail::class, ['subOrder' => $sub])
        ->set('cancelReason', 'Parcel lost by courier')->call('forceCancel');
    Livewire::actingAs($admin)->test(AdminOrderDetail::class, ['subOrder' => $sub->fresh()])
        ->set('refundReference', 'PORTAL-LOST-9')->call('markRefunded');
    $buyerCancel = hbsub1_api($buyer)->postJson("/api/v1/orders/{$sub->id}/cancel");

    fwrite(STDERR, 'V06 status='.$sub->fresh()->status->value.' refunded_sen='.$sub->fresh()->refunded_sen." buyer-cancel={$buyerCancel->status()}\n");
    expect($sub->fresh()->status)->not->toBe(SubOrderStatus::Shipped);
});

test('a shipped refund goes through RefundService: refunded status, refunded_sen, payment and order flipped', function () {
    $sub = hbsub1_paidShipped(hbsub1_buyer());

    Livewire::actingAs(hbsub1_admin())->test(AdminOrderDetail::class, ['subOrder' => $sub])
        ->assertSee(__('Mark refunded'))
        ->set('refundReference', 'PORTAL-LOST-9')->call('markRefunded');

    $sub->refresh();
    expect($sub->status)->toBe(SubOrderStatus::Refunded)
        ->and((int) $sub->refunded_sen)->toBe(10500)
        ->and((int) $sub->order->payment->refunded_sen)->toBe(10500)
        ->and($sub->order->fresh()->payment_status)->toBe(PaymentStatus::Refunded)
        ->and($sub->statusHistories()->get()->last()->actor_type)->toBe(ActorType::Admin);
});

test('a shipped COD sub-order was never paid, so the admin cannot refund it', function () {
    $order = Order::factory()->create(['payment_method' => PaymentMethod::Cod, 'payment_status' => PaymentStatus::Pending]);
    $sub = hbsub1_sub($order, SubOrderStatus::Shipped);

    Livewire::actingAs(hbsub1_admin())->test(AdminOrderDetail::class, ['subOrder' => $sub])
        ->assertDontSee(__('Mark refunded'))
        ->set('refundReference', 'COD-NOTHING')->call('markRefunded');

    expect($sub->fresh()->status)->toBe(SubOrderStatus::Shipped)
        ->and((int) $sub->fresh()->refunded_sen)->toBe(0);
});

test('web confirm-received on a stale delivered page refuses once a return is open', function () {
    $buyer = hbsub1_buyer();
    $order = Order::factory()->paid()->create(['user_id' => $buyer->id, 'payment_method' => PaymentMethod::Cod]);
    $sub = hbsub1_sub($order, SubOrderStatus::Delivered, ['delivered_at' => now()->subDay(), 'return_closes_at' => now()->addDays(6)]);

    $page = Livewire::actingAs($buyer)->test(BuyerOrderDetail::class, ['subOrder' => $sub]); // second tab, still `delivered`
    app(ReturnService::class)->request($sub->fresh(), $buyer, hbsub1_reason(), 'broken', []);

    $page->call('confirmReceived')
        ->assertDispatched('toast', type: 'error');

    expect($sub->fresh()->status)->toBe(SubOrderStatus::ReturnRequested);
});

test('confirm-received twice is a no-op the second time', function () {
    $buyer = hbsub1_buyer();
    $order = Order::factory()->paid()->create(['user_id' => $buyer->id, 'payment_method' => PaymentMethod::Cod]);
    $sub = hbsub1_sub($order, SubOrderStatus::Delivered, ['delivered_at' => now()->subDay()]);

    app(OrderService::class)->confirmReceived($sub, $buyer->id);
    app(OrderService::class)->confirmReceived($sub, $buyer->id); // stale model, double tap

    expect($sub->fresh()->status)->toBe(SubOrderStatus::Completed)
        ->and($sub->statusHistories()->where('to_status', 'completed')->count())->toBe(1);
});

test('auto-complete skips a sub-order whose return landed after the batch read', function () {
    $buyer = hbsub1_buyer();
    $order = Order::factory()->paid()->create(['user_id' => $buyer->id, 'payment_method' => PaymentMethod::Cod]);
    $sub = hbsub1_sub($order, SubOrderStatus::Delivered, ['delivered_at' => now()->subDays(8), 'auto_complete_at' => now()->subHour()]);
    $other = hbsub1_sub($order, SubOrderStatus::Delivered, ['delivered_at' => now()->subDays(8), 'auto_complete_at' => now()->subHour()]);

    // The buyer files a return between the cron's batch read and its row lock.
    $flipped = false;
    SubOrder::retrieved(function (SubOrder $row) use ($sub, &$flipped) {
        if (! $flipped && $row->id === $sub->id) {
            $flipped = true;
            DB::table('sub_orders')->where('id', $sub->id)->update(['status' => SubOrderStatus::ReturnRequested->value]);
        }
    });

    test()->artisan('orders:auto-complete')->assertSuccessful();

    expect($sub->fresh()->status)->toBe(SubOrderStatus::ReturnRequested)
        ->and($other->fresh()->status)->toBe(SubOrderStatus::Completed);
});

test('the service refuses to complete a return_requested sub-order for the buyer', function () {
    $buyer = hbsub1_buyer();
    $order = Order::factory()->paid()->create(['user_id' => $buyer->id, 'payment_method' => PaymentMethod::Cod]);
    $sub = hbsub1_sub($order, SubOrderStatus::ReturnRequested, ['delivered_at' => now()->subDay()]);

    expect(fn () => app(OrderService::class)->confirmReceived($sub, $buyer->id))
        ->toThrow(InvalidTransitionException::class);
});
