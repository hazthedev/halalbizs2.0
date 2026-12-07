<?php

/*
 * HB-PAY3 (HBT-03 = audit HBA-U01-02): once a buyer cancels an unpaid order,
 * nothing can start or complete a payment for it.
 *
 * The first two tests are the audit red checks (U01-02 web, V01-02 app API),
 * kept as real tests. The rest cover a gateway tab left open: a late Success
 * takes the HB-PAY2 "needs portal refund" path, the order stays cancelled, and
 * nothing the cancel gave back is taken again.
 *
 * Requery is faked with Http::fake; no real gateway.
 */

use App\Enums\GatewayPaymentStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SubOrderStatus;
use App\Livewire\Storefront\Account\Orders as AccountOrders;
use App\Models\Address;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Notifications\OrderExpiredNotification;
use App\Services\CartService;
use App\Services\CheckoutService;
use App\Services\Ipay88Service;
use App\Settings\Ipay88Settings;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    Notification::fake();
    $s = app(Ipay88Settings::class);
    $s->merchant_code = 'M00001';
    $s->merchant_key = 'TestKey123';
    $s->sandbox = true;
    $s->save();
});

/** An unpaid iPay88 order for one unit of a 5-stock variant. */
function pay3Order(): Order
{
    $buyer = User::factory()->create();
    $buyer->assignRole('buyer');
    $address = Address::factory()->default()->create(['user_id' => $buyer->id, 'state' => 'Selangor']);
    $product = Product::factory()->create(['cod_enabled' => true]);
    $product->store->update(['shipping_mode' => 'flat', 'shipping_flat_fee_sen' => 500, 'shipping_matrix' => null, 'free_shipping_over_sen' => null]);
    $product->variants->first()->update(['price_sen' => 10000, 'sale_price_sen' => null, 'sale_starts_at' => null, 'sale_ends_at' => null, 'stock' => 5]);
    app(CartService::class)->addItem($buyer, $product->variants->first(), 1);
    return app(CheckoutService::class)->place($buyer, $address, PaymentMethod::Ipay88);
}

/** The same order, cancelled by its buyer on the web before paying. */
function pay3CancelledOrder(): Order
{
    $order = pay3Order();

    Livewire::actingAs($order->user)->test(AccountOrders::class)->call('cancelUnpaidOrder', $order->id);

    return $order->fresh();
}

function pay3Stock(Order $order): int
{
    return $order->subOrders->first()->items->first()->variant->fresh()->stock;
}

/** Signed BackendURL Success exactly as iPay88 sends it. */
function pay3PaidCallback(Order $order): void
{
    $p = $order->payment;
    test()->post(route('payments.ipay88.backend'), [
        'MerchantCode' => 'M00001', 'PaymentId' => '2', 'RefNo' => $p->ref_no,
        'Amount' => Ipay88Service::formatAmount($p->amount_sen), 'Currency' => 'MYR',
        'TransId' => 'T-PAY3', 'AuthCode' => 'A1', 'Status' => '1', 'ErrDesc' => '',
        'Signature' => app(Ipay88Service::class)->responseSignature('2', $p->ref_no, $p->amount_sen, 'MYR', '1'),
    ])->assertOk()->assertSee('RECEIVEOK');
}

/** The cancel stands: order cancelled, every sub-order cancelled, nothing refunded, stock still given back. */
function pay3ExpectStillCancelled(Order $order): void
{
    $o = $order->fresh();
    expect($o->payment_status)->toBe(PaymentStatus::Cancelled)
        ->and($o->paid_at)->toBeNull()
        ->and($o->subOrders->every(fn ($s) => $s->status === SubOrderStatus::Cancelled && (int) $s->refunded_sen === 0))->toBeTrue()
        ->and(pay3Stock($o))->toBe(5);
}

// Audit red check U01-02 (web surface).
it('U01-02 an order the buyer cancelled before paying can no longer be paid', function () {
    $order = pay3CancelledOrder();

    expect($order->subOrders->every(fn ($s) => $s->status === SubOrderStatus::Cancelled))->toBeTrue();

    $this->actingAs($order->user)->get(route('payments.ipay88.pay', $order->order_no))
        ->assertNotFound()
        ->assertSee('This order was cancelled.');
    expect($order->payments()->count())->toBe(1); // no new attempt opened
});

// Audit red check V01-02 (app API surface, cancel through the API).
it('V01-02 after an API cancel of an unpaid order the app gets no retry_url and the hand-off refuses', function () {
    $order = pay3Order();
    $token = $order->user->createToken('pay3-phone')->plainTextToken;

    $this->withToken($token)->postJson('/api/v1/orders/'.$order->subOrders->first()->id.'/cancel')->assertOk();
    expect(pay3Stock($order))->toBe(5);

    $json = $this->withToken($token)->getJson('/api/v1/orders/'.$order->order_no.'/payment')->json('data');
    expect($json['retry_url'])->toBeNull()
        ->and($json['status'])->toBe('cancelled');

    // A hand-off link minted before the cancel no longer opens the gateway
    // (signed link, no session; the API call left sanctum as default guard).
    $this->app['auth']->shouldUse('web');
    $this->get(URL::temporarySignedRoute('app.pay', now()->addMinutes(15), ['order' => $order->order_no]))
        ->assertOk()->assertSee('This order was cancelled.');
    expect($order->payments()->count())->toBe(1);
});

it('a gateway Success that lands after the cancel is flagged for a portal refund and leaves the order cancelled', function () {
    Http::fake(['*' => Http::response('00')]);
    $order = pay3CancelledOrder();

    pay3PaidCallback($order);

    pay3ExpectStillCancelled($order);
    expect($order->payment->fresh())
        ->status->toBe(GatewayPaymentStatus::Success)
        ->gateway_refund_ok->toBeFalse();
});

it('expiry still asks the gateway about a cancelled order\'s open attempt: paid is flagged once, unpaid is closed', function () {
    // $paid: buyer paid in the open tab, callback lost. $unpaid: never paid.
    $paid = pay3CancelledOrder();
    $unpaid = pay3CancelledOrder();
    Order::whereKey([$paid->id, $unpaid->id])->update(['expires_at' => now()->subMinute()]);
    $paidRef = $paid->payment->ref_no;
    Http::fake(fn ($request) => Http::response($request['RefNo'] === $paidRef ? '00' : 'Record not found'));

    $this->artisan('orders:expire-unpaid')->assertSuccessful();
    $this->artisan('orders:expire-unpaid')->assertSuccessful(); // replay: nothing left to ask

    pay3ExpectStillCancelled($paid);
    expect($paid->payment->fresh())
        ->status->toBe(GatewayPaymentStatus::Success)
        ->gateway_refund_ok->toBeFalse();

    pay3ExpectStillCancelled($unpaid);
    expect($unpaid->payment->fresh()->status)->toBe(GatewayPaymentStatus::Expired);
    Notification::assertNotSentTo([$paid->user, $unpaid->user], OrderExpiredNotification::class);
    Http::assertSentCount(3); // expiry asks each once + the rescued confirm job asks again; the replay asks nothing
});
