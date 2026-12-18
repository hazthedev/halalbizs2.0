<?php

use App\Enums\GatewayPaymentStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SubOrderStatus;
use App\Enums\VoucherScope;
use App\Enums\VoucherType;
use App\Models\Address;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use App\Models\Voucher;
use App\Services\CartService;
use App\Services\CheckoutService;
use App\Services\Ipay88Service;
use App\Settings\Ipay88Settings;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestCase;

beforeEach(function () {
    $this->seed(RoleSeeder::class);

    // Production starts every request in a fresh PHP process, on the 'web'
    // guard. This test app is shared across requests: auth:sanctum's
    // shouldUse('sanctum') on an API call stays the default guard, so the next
    // web request (the app's browser hand-off) reaches #223's session check
    // (AuthenticateBrowserSession) with Sanctum's RequestGuard, which has no
    // viaRemember(). Reset after every request, as production does.
    app('events')->listen(RequestHandled::class, fn () => app('auth')->shouldUse('web'));
});

/** @return array{0: User, 1: Address, 2: TestCase} */
function apiCheckoutBuyer(bool $verified = true): array
{
    $user = $verified ? User::factory()->create() : User::factory()->unverified()->create();
    $user->assignRole('buyer');
    $address = Address::factory()->default()->create(['user_id' => $user->id, 'state' => 'Selangor']);

    app('auth')->forgetGuards();

    return [$user, $address, test()->withToken($user->createToken('pest-phone')->plainTextToken)];
}

function apiCheckoutCart(User $user, int $qty = 2, int $priceSen = 10000): Product
{
    $product = Product::factory()->create(['cod_enabled' => true]);
    $product->variants->first()->update(['price_sen' => $priceSen, 'sale_price_sen' => null, 'stock' => 5]);
    app(CartService::class)->addItem($user, $product->variants->first(), $qty);

    return $product;
}

function apiCheckoutRealGateway(): void
{
    $settings = app(Ipay88Settings::class);
    $settings->merchant_code = 'M00001';
    $settings->merchant_key = 'TestKey123';
    $settings->sandbox = true;
    $settings->save();
}

function apiCheckoutMockGateway(): void
{
    $settings = app(Ipay88Settings::class);
    $settings->merchant_code = '';
    $settings->merchant_key = '';
    $settings->save();
    config(['services.ipay88.allow_mock' => true]);
}

/** @return array<string, string> */
function apiCheckoutBackendPayload(Payment $payment, string $status = '1'): array
{
    return [
        'MerchantCode' => 'M00001',
        'PaymentId' => '2',
        'RefNo' => $payment->ref_no,
        'Amount' => Ipay88Service::formatAmount($payment->amount_sen),
        'Currency' => 'MYR',
        'Remark' => '',
        'TransId' => 'T123456',
        'AuthCode' => 'A1',
        'Status' => $status,
        'ErrDesc' => '',
        'Signature' => app(Ipay88Service::class)->responseSignature('2', $payment->ref_no, $payment->amount_sen, 'MYR', $status),
    ];
}

test('quote has the CheckoutQuote::toArray shape and the same numbers as the service', function () {
    [$user, $address, $http] = apiCheckoutBuyer();
    apiCheckoutCart($user);

    $expected = app(CheckoutService::class)->quote($user, $address, null, null, null, 0, PaymentMethod::Cod)->toArray();

    $http->postJson('/api/v1/checkout/quote', ['address_id' => $address->id, 'payment_method' => 'cod'])
        ->assertOk()
        ->assertJsonPath('data', $expected)
        ->assertJsonPath('data.subtotal_sen', 20000)
        ->assertJsonPath('data.groups.0.lines.0.qty', 2);

    // No address yet: shipping is unknown, the quote still answers.
    $http->postJson('/api/v1/checkout/quote', [])->assertOk()->assertJsonPath('data.groups.0.shipping_fee_sen', null);

    // Someone else's address is a 404.
    $other = Address::factory()->create(['user_id' => User::factory()->create()->id]);
    $http->postJson('/api/v1/checkout/quote', ['address_id' => $other->id])->assertNotFound();
});

test('placing a COD order writes the same totals the quote showed', function () {
    [$user, $address, $http] = apiCheckoutBuyer();
    $product = apiCheckoutCart($user);

    $quote = $http->postJson('/api/v1/checkout/quote', ['address_id' => $address->id, 'payment_method' => 'cod'])->json('data');

    $response = $http->postJson('/api/v1/checkout/place', [
        'address_id' => $address->id,
        'payment_method' => 'cod',
        'seller_notes' => [$product->store_id => 'Leave at the guard house'],
    ])
        ->assertCreated()
        ->assertJsonPath('data.payment_method', 'cod')
        ->assertJsonPath('data.total_sen', $quote['grand_total_sen'])
        ->assertJsonPath('data.payment_url', null)
        ->assertJsonPath('data.expires_at', null)
        ->assertJsonPath('data.sub_orders.0.store.id', $product->store_id)
        ->assertJsonPath('data.sub_orders.0.status', SubOrderStatus::Confirmed->value);

    $order = Order::where('order_no', $response->json('data.order_no'))->firstOrFail();

    expect($order->user_id)->toBe($user->id)
        ->and($order->grand_total_sen)->toBe($quote['grand_total_sen'])
        ->and($order->subtotal_sen)->toBe($quote['subtotal_sen'])
        ->and($order->shipping_total_sen)->toBe($quote['shipping_total_sen'])
        ->and($order->subOrders()->count())->toBe(1)
        ->and($order->subOrders->first()->items->first()->qty)->toBe(2)
        ->and($user->cart->items()->count())->toBe(0);
});

test('a duplicate submit inside a minute returns the same order (cart lock)', function () {
    [$user, $address, $http] = apiCheckoutBuyer();
    apiCheckoutCart($user);

    $payload = ['address_id' => $address->id, 'payment_method' => 'cod'];

    $first = $http->postJson('/api/v1/checkout/place', $payload)->assertCreated()->json('data.order_no');
    $second = $http->postJson('/api/v1/checkout/place', $payload)->assertCreated()->json('data.order_no');

    expect($second)->toBe($first)
        ->and(Order::where('user_id', $user->id)->count())->toBe(1);
});

test('checkout refuses an unverified email with 403 email_unverified', function () {
    [$user, $address, $http] = apiCheckoutBuyer(verified: false);
    apiCheckoutCart($user);

    $http->postJson('/api/v1/checkout/quote', ['address_id' => $address->id])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'email_unverified');

    $http->postJson('/api/v1/checkout/place', ['address_id' => $address->id, 'payment_method' => 'cod'])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'email_unverified');

    expect(Order::count())->toBe(0);
});

test('an empty cart is a 409 checkout_failed', function () {
    [, $address, $http] = apiCheckoutBuyer();

    $http->postJson('/api/v1/checkout/place', ['address_id' => $address->id, 'payment_method' => 'cod'])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'checkout_failed');
});

test("placing with someone else's address is a 404 and writes nothing", function () {
    [$user, , $http] = apiCheckoutBuyer();
    apiCheckoutCart($user);
    $other = Address::factory()->create(['user_id' => User::factory()->create()->id]);

    $http->postJson('/api/v1/checkout/place', ['address_id' => $other->id, 'payment_method' => 'cod'])
        ->assertNotFound()
        ->assertJsonPath('error.code', 'not_found');

    expect(Order::count())->toBe(0)->and($user->cart->items()->count())->toBe(1);
});

test('a selected line that went out of stock blocks place with the line named', function () {
    [$user, $address, $http] = apiCheckoutBuyer();
    $product = apiCheckoutCart($user);
    $variant = $product->variants->first();
    $variant->update(['stock' => 0]);

    $http->postJson('/api/v1/checkout/place', ['address_id' => $address->id, 'payment_method' => 'cod'])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'checkout_failed')
        ->assertJsonStructure(['error' => ['fields' => [(string) $variant->id]]]);

    expect(Order::count())->toBe(0);
});

test('an iPay88 order hands off through a signed web URL that renders the entry form without a session', function () {
    apiCheckoutRealGateway();
    [$user, $address, $http] = apiCheckoutBuyer();
    apiCheckoutCart($user);

    $data = $http->postJson('/api/v1/checkout/place', ['address_id' => $address->id, 'payment_method' => 'ipay88'])
        ->assertCreated()
        ->assertJsonPath('data.payment_method', 'ipay88')
        ->assertJsonPath('data.sub_orders.0.status', SubOrderStatus::PendingPayment->value)
        ->json('data');

    expect($data['expires_at'])->not->toBeNull()
        ->and($data['payment_url'])->toStartWith(url("/app/pay/{$data['order_no']}"))
        ->and($data['payment_url'])->toContain('signature=');

    $order = Order::where('order_no', $data['order_no'])->firstOrFail();

    // Unauthenticated browser (the app's system browser): the same bridge the web renders.
    $page = $this->get($data['payment_url'])
        ->assertOk()
        ->assertSee('Continue to payment')
        ->assertSee('name="RefNo" value="'.$order->order_no.'"', false)
        ->assertSee('name="BackendURL" value="'.e(route('payments.ipay88.backend')).'"', false)
        ->assertSee(app(Ipay88Service::class)->requestSignature($order->order_no, $order->grand_total_sen));

    // ResponseURL is the app's signed return page, with a 24h expiry.
    preg_match('#name="ResponseURL" value="([^"]+)"#', $page->getContent(), $matches);
    $returnUrl = html_entity_decode($matches[1]);

    expect($returnUrl)->toStartWith(url("/app/pay/{$order->order_no}/return?expires="))
        ->and($returnUrl)->toContain('signature=');
    parse_str((string) parse_url($returnUrl, PHP_URL_QUERY), $query);
    expect((int) $query['expires'])->toBeGreaterThan(now()->addHours(23)->timestamp)->toBeLessThanOrEqual(now()->addDay()->timestamp);

    // The signature is the auth: tampered or expired → 403.
    $this->get($data['payment_url'].'x')->assertForbidden();
    $this->get("/app/pay/{$order->order_no}")->assertForbidden();
    $this->get(URL::temporarySignedRoute('app.pay', now()->subMinute(), ['order' => $order->order_no]))->assertForbidden();

    // The return page writes nothing (hard rule 4), whether iPay88 POSTs it or the simulator GETs it.
    $this->post($returnUrl, ['Status' => '1'])->assertOk()->assertSee('Return to the HalalBizs app')->assertSee("halalbizs://pay/{$order->order_no}");
    $this->get($returnUrl)->assertOk();

    $http->getJson("/api/v1/orders/{$order->order_no}/payment")
        ->assertOk()
        ->assertJsonPath('data.order_no', $order->order_no)
        ->assertJsonPath('data.method', 'ipay88')
        ->assertJsonPath('data.status', PaymentStatus::Pending->value)
        ->assertJsonPath('data.paid', false)
        ->assertJsonStructure(['data' => ['expires_at', 'retry_url']]);

    expect($http->getJson("/api/v1/orders/{$order->order_no}/payment")->json('data.retry_url'))->toContain('signature=');

    // Only the BackendURL callback (+ requery) settles it.
    Http::fake(['*' => Http::response('00')]);
    $this->post('/payments/ipay88/backend', apiCheckoutBackendPayload($order->payment))->assertOk();

    $http->getJson("/api/v1/orders/{$order->order_no}/payment")
        ->assertOk()
        ->assertJsonPath('data.status', PaymentStatus::Paid->value)
        ->assertJsonPath('data.paid', true)
        ->assertJsonPath('data.retry_url', null);

    expect($order->fresh()->subOrders->first()->status)->toBe(SubOrderStatus::Confirmed);

    // Paid orders get the plain refusal page, not the form.
    $this->get(URL::temporarySignedRoute('app.pay', now()->addMinutes(15), ['order' => $order->order_no]))
        ->assertOk()
        ->assertDontSee('Continue to payment')
        ->assertSee('no longer be paid');

    // Someone else's order number is a 404 on the API.
    [, , $stranger] = apiCheckoutBuyer();
    $stranger->getJson("/api/v1/orders/{$order->order_no}/payment")->assertNotFound();
});

test('in mock mode the signed simulator settles the order exactly like the web simulator', function () {
    apiCheckoutMockGateway();
    [$user, $address, $http] = apiCheckoutBuyer();
    apiCheckoutCart($user);

    $data = $http->postJson('/api/v1/checkout/place', ['address_id' => $address->id, 'payment_method' => 'ipay88'])->assertCreated()->json('data');
    $order = Order::where('order_no', $data['order_no'])->firstOrFail();

    $page = $this->get($data['payment_url'])->assertOk()->assertSee('Payment simulator');

    preg_match('#action="([^"]+/app/pay/[^"]+/mock/success[^"]*)"#', $page->getContent(), $matches);
    $successUrl = html_entity_decode($matches[1]);

    $this->post($successUrl)->assertRedirect();

    expect($order->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and($order->fresh()->payment->status)->toBe(GatewayPaymentStatus::Success)
        ->and($order->fresh()->subOrders->first()->status)->toBe(SubOrderStatus::Confirmed);

    $http->getJson("/api/v1/orders/{$order->order_no}/payment")->assertJsonPath('data.paid', true);

    // Replaying the signed simulator POST after settlement writes nothing (hard rule 4).
    $paymentBefore = $order->fresh()->payment->toArray();
    $this->post($successUrl)->assertNotFound();
    expect($order->fresh()->payment->toArray())->toBe($paymentBefore)
        ->and($order->fresh()->payments()->count())->toBe(1);

    // Unsigned simulator POST is refused.
    $this->post("/app/pay/{$order->order_no}/mock/success")->assertForbidden();
});

// HB-APP-STATES gap 2: a failed attempt leaves the order payable (pending), so
// the app needs the attempt's own status to say "did not go through".
test('the payment status names the latest attempt, so the app can show a failed payment', function () {
    apiCheckoutRealGateway();
    [$user, $address, $http] = apiCheckoutBuyer();
    apiCheckoutCart($user);

    $data = $http->postJson('/api/v1/checkout/place', ['address_id' => $address->id, 'payment_method' => 'ipay88'])->assertCreated()->json('data');
    $order = Order::where('order_no', $data['order_no'])->firstOrFail();

    $http->getJson("/api/v1/orders/{$order->order_no}/payment")->assertJsonPath('data.attempt_status', 'pending');

    // The BackendURL callback reports the attempt failed (iPay88 Status 0).
    $this->post('/payments/ipay88/backend', apiCheckoutBackendPayload($order->payment, '0'))->assertOk();

    $status = $http->getJson("/api/v1/orders/{$order->order_no}/payment")
        ->assertJsonPath('data.status', PaymentStatus::Pending->value)
        ->assertJsonPath('data.paid', false)
        ->assertJsonPath('data.attempt_status', GatewayPaymentStatus::Failed->value)
        ->json('data');
    expect($status['retry_url'])->toContain('signature=');
});

test('the signed simulator route is a 404 when a real gateway is configured', function () {
    apiCheckoutRealGateway();
    [$user, $address, $http] = apiCheckoutBuyer();
    apiCheckoutCart($user);

    $data = $http->postJson('/api/v1/checkout/place', ['address_id' => $address->id, 'payment_method' => 'ipay88'])->assertCreated()->json('data');
    $order = Order::where('order_no', $data['order_no'])->firstOrFail();

    $this->post(URL::temporarySignedRoute('app.pay.mock', now()->addMinutes(15), ['order' => $order->order_no, 'result' => 'success']))
        ->assertNotFound();

    expect($order->fresh()->payment_status)->toBe(PaymentStatus::Pending)
        ->and($order->fresh()->payment->status)->toBe(GatewayPaymentStatus::Pending);
});

// Independent review 2026-11-07: the one-minute cart heuristic above is not a
// contract. A retry minutes later (or after the basket was refilled) must
// replay the original order when it carries the same Idempotency-Key.
test('the same Idempotency-Key replays the original order even after the cart was refilled', function () {
    [$user, $address, $http] = apiCheckoutBuyer();
    apiCheckoutCart($user);
    $payload = ['address_id' => $address->id, 'payment_method' => 'cod'];

    $first = $http->withHeader('Idempotency-Key', 'phone-attempt-0001')
        ->postJson('/api/v1/checkout/place', $payload)->assertCreated()->json('data.order_no');

    apiCheckoutCart($user);
    test()->travel(2)->minutes();

    $replay = $http->withHeader('Idempotency-Key', 'phone-attempt-0001')
        ->postJson('/api/v1/checkout/place', $payload)->assertCreated()->json('data.order_no');
    $second = $http->withHeader('Idempotency-Key', 'phone-attempt-0002')
        ->postJson('/api/v1/checkout/place', $payload)->assertCreated()->json('data.order_no');

    expect($replay)->toBe($first)
        ->and($second)->not->toBe($first)
        ->and(Order::where('user_id', $user->id)->count())->toBe(2)
        ->and(Order::where('order_no', $first)->value('idempotency_key'))->toBe('phone-attempt-0001');
});

test('a malformed Idempotency-Key is a 422', function () {
    [$user, $address, $http] = apiCheckoutBuyer();
    apiCheckoutCart($user);

    $http->withHeader('Idempotency-Key', 'bad key!')
        ->postJson('/api/v1/checkout/place', ['address_id' => $address->id, 'payment_method' => 'cod'])
        ->assertStatus(422)
        ->assertJsonStructure(['error' => ['fields' => ['idempotency_key']]]);
});

test('a two-shop checkout names each shop order on place and on the payment status', function () {
    [$user, $address, $http] = apiCheckoutBuyer();
    apiCheckoutCart($user);
    apiCheckoutCart($user);

    $placed = $http->postJson('/api/v1/checkout/place', ['address_id' => $address->id, 'payment_method' => 'cod'])->assertCreated()->json('data');
    $order = Order::where('order_no', $placed['order_no'])->with('subOrders.store')->firstOrFail();
    $expected = $order->subOrders->map(fn ($s) => ['sub_order_no' => $s->sub_order_no, 'store' => $s->store->name])->all();

    expect($order->subOrders)->toHaveCount(2)
        ->and(collect($placed['sub_orders'])->map(fn ($s) => ['sub_order_no' => $s['sub_order_no'], 'store' => $s['store']['name']])->all())->toBe($expected);

    $status = $http->getJson("/api/v1/orders/{$order->order_no}/payment")->assertOk()->json('data');
    expect($status['total_sen'])->toBe($order->grand_total_sen)
        ->and(collect($status['sub_orders'])->map(fn ($s) => ['sub_order_no' => $s['sub_order_no'], 'store' => $s['store']['name']])->all())->toBe($expected)
        ->and($status['sub_orders'][0])->toHaveKey('id');
});

test('the app return page hands back to the app by itself so the in-app browser sheet closes', function () {
    [$user, $address, $http] = apiCheckoutBuyer();
    apiCheckoutCart($user);
    $order = Order::where('order_no', $http->postJson('/api/v1/checkout/place', ['address_id' => $address->id, 'payment_method' => 'cod'])->json('data.order_no'))->firstOrFail();

    $this->get(URL::temporarySignedRoute('app.pay.return', now()->addDay(), ['order' => $order->order_no]))
        ->assertOk()
        ->assertSee('location.replace("halalbizs:\/\/pay\/'.$order->order_no.'")', false)
        ->assertSee('href="halalbizs://pay/'.$order->order_no.'"', false);
});

test('POST checkout/quote applies a free-shipping voucher sent as shipping_code', function () {
    [$user, $address, $client] = apiCheckoutBuyer();
    $product = apiCheckoutCart($user, 1);
    $product->store->update(['shipping_mode' => 'flat', 'shipping_flat_fee_sen' => 700, 'free_shipping_over_sen' => null]);
    Voucher::create([
        'scope' => VoucherScope::Platform, 'code' => 'FREESHIP', 'type' => VoucherType::FreeShipping,
        'quota' => 5, 'per_user_limit' => 1, 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(), 'is_active' => true,
    ]);

    $client->postJson('/api/v1/checkout/quote', ['address_id' => $address->id, 'shipping_code' => 'FREESHIP'])
        ->assertOk()
        ->assertJsonPath('data.vouchers.shipping.code', 'FREESHIP')
        ->assertJsonPath('data.shipping_total_sen', 0);
});

test('HBT-10: an expected_total_sen that no longer matches is a 409 total_changed with the new total', function () {
    [$user, $address, $http] = apiCheckoutBuyer();
    $product = apiCheckoutCart($user);
    $payload = ['address_id' => $address->id, 'payment_method' => 'cod'];

    $seen = $http->postJson('/api/v1/checkout/quote', $payload)->json('data.grand_total_sen');
    $product->variants->first()->update(['price_sen' => 12000]);
    $now = app(CheckoutService::class)->quote($user, $address, method: PaymentMethod::Cod)->grandTotalSen;

    $http->postJson('/api/v1/checkout/place', $payload + ['expected_total_sen' => $seen])
        ->assertStatus(409)
        ->assertJsonPath('error.code', 'total_changed')
        ->assertJsonPath('error.total_sen', $now);

    expect(Order::count())->toBe(0)
        ->and($user->cart->items()->count())->toBe(1);

    $http->postJson('/api/v1/checkout/place', $payload + ['expected_total_sen' => $now])
        ->assertCreated()
        ->assertJsonPath('data.total_sen', $now);
});
