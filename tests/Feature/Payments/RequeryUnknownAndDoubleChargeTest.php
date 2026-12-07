<?php

/*
 * HB-PAY2 (HBT-01 + HBT-02): audit 2026-12 red checks, kept as real tests.
 *
 * HBT-01 (HBA-U13-01, HBA-U01-03): a requery that errors (non-2xx, timeout)
 * says nothing about whether the buyer paid. It must never read as "not paid":
 * the confirm job retries, expiry leaves that order alone, and one order's
 * outage does not stop the expiry run for the others.
 *
 * HBT-02 (HBA-Z21-01/-02/-03): a Success on an order another attempt already
 * settled (Paid, or since refunded) is a second charge. The order is left as
 * it is and the payment row is flagged "needs portal refund".
 *
 * Requery is faked with Http::fake; no real gateway.
 */

use App\Enums\GatewayPaymentStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Events\OrderPaid;
use App\Livewire\Admin\Orders\Payments;
use App\Livewire\Storefront\Account\OrderDetail;
use App\Models\Address;
use App\Models\CancellationReason;
use App\Models\EInvoiceDocument;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use App\Services\CartService;
use App\Services\CheckoutService;
use App\Services\Ipay88Service;
use App\Settings\Ipay88Settings;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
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

/** @return array{0: User, 1: Order} */
function payReqOrder(): array
{
    $buyer = User::factory()->create();
    $buyer->assignRole('buyer');
    $address = Address::factory()->default()->create(['user_id' => $buyer->id, 'state' => 'Selangor']);
    $product = Product::factory()->create(['cod_enabled' => true]);
    $product->store->update(['shipping_mode' => 'flat', 'shipping_flat_fee_sen' => 500, 'shipping_matrix' => null, 'free_shipping_over_sen' => null]);
    $product->variants->first()->update(['price_sen' => 10000, 'sale_price_sen' => null, 'sale_starts_at' => null, 'sale_ends_at' => null, 'stock' => 5]);
    app(CartService::class)->addItem($buyer, $product->variants->first(), 1);

    return [$buyer, app(CheckoutService::class)->place($buyer, $address, PaymentMethod::Ipay88)];
}

/** Signed BackendURL post exactly as iPay88 sends it. */
function payReqCallback(Payment $p, string $status, string $transId): void
{
    $sig = app(Ipay88Service::class)->responseSignature('2', $p->ref_no, $p->amount_sen, 'MYR', $status);
    test()->post(route('payments.ipay88.backend'), [
        'MerchantCode' => 'M00001', 'PaymentId' => '2', 'RefNo' => $p->ref_no,
        'Amount' => Ipay88Service::formatAmount($p->amount_sen), 'Currency' => 'MYR',
        'TransId' => $transId, 'AuthCode' => 'A1', 'Status' => $status,
        'ErrDesc' => $status === '1' ? '' : 'Bank declined', 'Signature' => $sig,
    ])->assertOk()->assertSee('RECEIVEOK');
}

/** Attempt 1 reported failed, buyer opens attempt 2. Gateway requery answers paid. @return array{0: User, 1: Order, 2: Payment, 3: Payment} */
function payReqTwoAttempts(): array
{
    Http::fake(['*' => Http::response('00')]);
    [$buyer, $order] = payReqOrder();
    $a1 = $order->payments()->sole();
    payReqCallback($a1, '0', 'T-FAIL-1');
    test()->actingAs($buyer)->get(route('payments.ipay88.pay', $order->order_no))->assertOk();
    $a2 = $order->payments()->whereKeyNot($a1->id)->sole();

    return [$buyer, $order, $a1, $a2];
}

/** Ref numbers of this order listed under the admin "Needs portal refund" filter (label shown too). */
function payReqNeedsRefundRefs(Order $order): array
{
    $lw = Livewire::actingAs(makeAdmin(User::factory()->create(['two_factor_method' => 'email'])))
        ->test(Payments::class)->set('needsPortalRefund', true)->assertSee('Needs portal refund');

    // The row list, not the HTML: the order number on a row equals attempt 1's ref.
    return $lw->viewData('payments')->getCollection()->where('order_id', $order->id)->pluck('ref_no')->values()->all();
}

/** Error-level log lines from here on (an object, so the caller sees later writes). */
function payReqErrorLogs(): ArrayObject
{
    $logs = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $e) use ($logs) {
        if ($e->level === 'error') {
            $logs[] = $e->message;
        }
    });

    return $logs;
}

// HBA-U13-01: buyer paid (signed Status=1), requery answers 503 at callback and again at expiry.
it('U13-01 a paid order is not cancelled when the requery answers 503 at callback and at expiry', function () {
    Http::fake(['*' => Http::response('<html>503 Service Unavailable</html>', 503)]);
    [, $order] = payReqOrder();
    $payment = $order->payment;

    payReqCallback($payment, '1', 'T-V13-01');
    expect($payment->fresh()->status)->toBe(GatewayPaymentStatus::Pending); // unknown, not failed

    $order->update(['expires_at' => now()->subMinute()]);
    $this->artisan('orders:expire-unpaid')->assertSuccessful();

    $o = $order->fresh();
    fwrite(STDERR, "U13-01 order={$o->payment_status->value} payment={$payment->fresh()->status->value} sub_orders=".$o->subOrders->pluck('status')->map->value->implode(',')."\n");
    expect($o->payment_status)->toBe(PaymentStatus::Pending)
        ->and($payment->fresh()->status)->toBe(GatewayPaymentStatus::Pending);
});

// HBA-U01-03: one requery timeout must not abort the whole expiry run.
it('U01-03 one gateway requery timeout does not stop other unpaid orders from expiring', function () {
    [, $first] = payReqOrder();
    [, $second] = payReqOrder();
    Order::whereKey([$first->id, $second->id])->update(['expires_at' => now()->subMinute()]);
    $firstRef = $first->payment->ref_no;

    Http::fake(function ($request) use ($firstRef) {
        if ($request['RefNo'] === $firstRef) {
            throw new ConnectionException('cURL error 28: Operation timed out');
        }

        return Http::response('Record not found');
    });

    Artisan::call('orders:expire-unpaid');

    expect($second->fresh()->payment_status)->toBe(PaymentStatus::Expired)
        ->and($first->fresh()->payment_status)->toBe(PaymentStatus::Pending); // unknown: held, not cancelled
});

// HBA-Z21-01: buyer completes the still-open attempt 2 after attempt 1 settled late.
it('Z21-01 a second real charge on a paid order leaves the order alone and is flagged as owed', function () {
    [$buyer, $order, $a1, $a2] = payReqTwoAttempts();
    payReqCallback($a1, '1', 'T-LATE-1'); // attempt 1 settles late
    $paidAt = $order->fresh()->paid_at->toIso8601String();
    $paid = 0;
    Event::listen(OrderPaid::class, function () use (&$paid) { $paid++; });
    $logs = payReqErrorLogs();

    $this->travel(5)->minutes();
    payReqCallback($a2, '1', 'T-PAY-2');

    $f = $order->fresh();
    expect($a2->fresh()->status)->toBe(GatewayPaymentStatus::Success)
        ->and($a2->fresh()->gateway_refund_ok)->toBeFalse()
        ->and($a1->fresh()->gateway_refund_ok)->toBeNull()
        ->and($f->payment_status)->toBe(PaymentStatus::Paid)
        ->and($f->paid_at->toIso8601String())->toBe($paidAt)
        ->and($paid)->toBe(0)
        ->and(payReqNeedsRefundRefs($order))->toBe([$a2->ref_no])
        ->and(count($logs))->toBeGreaterThan(0);

    // Reviewer: once settled in the portal the row says so, not a bare "—".
    Livewire::actingAs(makeAdmin(User::factory()->create(['two_factor_method' => 'email'])))
        ->test(Payments::class)->call('markRefundSettled', $a2->id, 'PR-1')
        ->assertSee('Settled in portal');
});

// HBA-Z21-01 (admin path): Requery on a Failed row of an already paid order.
it('Z21-01a an admin requery that settles a Failed attempt on a paid order flags it as owed', function () {
    [, $order, $a1, $a2] = payReqTwoAttempts();
    payReqCallback($a2, '1', 'T-PAY-2');
    expect($order->fresh()->payment_status)->toBe(PaymentStatus::Paid);
    $logs = payReqErrorLogs();

    $lw = Livewire::actingAs(makeAdmin(User::factory()->create(['two_factor_method' => 'email'])))
        ->test(Payments::class)->call('requery', $a1->id);
    $toast = collect($lw->effects['dispatches'] ?? [])->pluck('params.message')->implode(' / ');

    expect($a1->fresh()->status)->toBe(GatewayPaymentStatus::Success)
        ->and($a1->fresh()->gateway_refund_ok)->toBeFalse()
        ->and($order->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and($toast)->toContain('refund')
        ->and(payReqNeedsRefundRefs($order))->toBe([$a1->ref_no])
        ->and(count($logs))->toBeGreaterThan(0);
});

// HBA-Z21-02: OrderPaid fired twice put one sale into two consolidated e-invoices.
it('Z21-02 a second settlement in a later month does not put the same sub-order into a second consolidated e-invoice', function () {
    $this->travelTo(now()->setDate(2026, 11, 20)->setTime(10, 0));
    [, $order, $a1, $a2] = payReqTwoAttempts();
    payReqCallback($a1, '1', 'T-LATE-1');
    $this->artisan('einvoice:consolidate', ['period' => '2026-11'])->assertSuccessful();

    $this->travelTo(now()->setDate(2026, 12, 5)->setTime(10, 0));
    payReqCallback($a2, '1', 'T-PAY-2');
    $this->artisan('einvoice:consolidate', ['period' => '2026-12'])->assertSuccessful();

    $storeId = $order->subOrders()->value('store_id');
    $docs = EInvoiceDocument::where('store_id', $storeId)->get(['period', 'total_sen']);
    expect((int) $docs->sum('total_sen'))->toBe((int) $order->subOrders()->sum('total_sen'));
});

// HBA-Z21-03: a refunded order flipped back to Paid when the other attempt settled.
it('Z21-03 an order the buyer cancelled and got refunded stays Refunded when the other attempt settles', function () {
    [$buyer, $order, $a1, $a2] = payReqTwoAttempts();
    payReqCallback($a1, '1', 'T-LATE-1');
    $reason = CancellationReason::create(['label' => 'Changed mind', 'is_active' => true, 'position' => 1]);
    foreach ($order->subOrders as $sub) {
        Livewire::actingAs($buyer)->test(OrderDetail::class, ['subOrder' => $sub])
            ->set('cancelReasonId', $reason->id)->call('cancel')->assertHasNoErrors();
    }
    expect($order->fresh()->payment_status)->toBe(PaymentStatus::Refunded);

    payReqCallback($a2, '1', 'T-PAY-2');

    expect($order->fresh()->payment_status)->toBe(PaymentStatus::Refunded)
        ->and($a2->fresh()->status)->toBe(GatewayPaymentStatus::Success);
});
