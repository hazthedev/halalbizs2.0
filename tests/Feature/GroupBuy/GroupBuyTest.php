<?php

use App\Enums\ActorType;
use App\Enums\GroupBuyMemberStatus;
use App\Enums\GroupBuyStatus;
use App\Enums\GroupBuyTeamStatus;
use App\Enums\PaymentMethod;
use App\Enums\SubOrderStatus;
use App\Exceptions\CheckoutException;
use App\Livewire\Storefront\Checkout;
use App\Livewire\Storefront\GroupBuy\Panel;
use App\Livewire\Storefront\GroupBuy\Team;
use App\Models\Address;
use App\Models\GroupBuy;
use App\Models\GroupBuyMember;
use App\Models\GroupBuyTeam;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Services\CartService;
use App\Services\CheckoutService;
use App\Services\GroupBuyService;
use App\Services\OrderService;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    config(['groupbuy.enabled' => true]);
});

function gbDeal(int $groupPriceSen = 6000, int $target = 2, int $normalSen = 10_000): GroupBuy
{
    $product = Product::factory()->create(['cod_enabled' => true]);
    $product->store->update(['shipping_mode' => 'flat', 'shipping_flat_fee_sen' => 0, 'free_shipping_over_sen' => null]);
    $product->variants->first()->update(['price_sen' => $normalSen, 'sale_price_sen' => null, 'stock' => 20]);

    return GroupBuy::create([
        'store_id' => $product->store_id,
        'product_id' => $product->id,
        'product_variant_id' => $product->variants->first()->id,
        'group_price_sen' => $groupPriceSen,
        'target_size' => $target,
        'team_window_hours' => 24,
        'status' => GroupBuyStatus::Active,
        'starts_at' => now()->subHour(),
        'ends_at' => now()->addWeek(),
    ]);
}

function gbBuyer(): array
{
    $buyer = User::factory()->create();
    $buyer->assignRole('buyer');
    $address = Address::factory()->default()->create(['user_id' => $buyer->id, 'state' => 'Selangor']);

    return [$buyer, $address];
}

test('starting a team adds the initiator and stays forming below target', function () {
    $team = app(GroupBuyService::class)->startTeam(User::factory()->create(), gbDeal(target: 3));

    expect($team->status)->toBe(GroupBuyTeamStatus::Forming)
        ->and($team->members()->count())->toBe(1);
});

test('the target-th join unlocks the team', function () {
    $deal = gbDeal(target: 2);
    $svc = app(GroupBuyService::class);

    $team = $svc->startTeam(User::factory()->create(), $deal);
    $svc->joinTeam(User::factory()->create(), $team);

    expect($team->fresh()->status)->toBe(GroupBuyTeamStatus::Unlocked)
        ->and($team->fresh()->completed_at)->not->toBeNull();
});

test('joining is idempotent for an existing member', function () {
    $deal = gbDeal(target: 3);
    $svc = app(GroupBuyService::class);
    $user = User::factory()->create();

    $team = $svc->startTeam($user, $deal);
    $svc->joinTeam($user, $team);

    expect($team->fresh()->members()->count())->toBe(1);
});

test('an expired team can no longer be joined', function () {
    $svc = app(GroupBuyService::class);
    $team = $svc->startTeam(User::factory()->create(), gbDeal(target: 3));
    $team->update(['expires_at' => now()->subHour()]);

    $svc->joinTeam(User::factory()->create(), $team);
})->throws(CheckoutException::class);

test('expiring closes lapsed forming teams but leaves unlocked teams alone', function () {
    $svc = app(GroupBuyService::class);

    $forming = $svc->startTeam(User::factory()->create(), gbDeal(target: 3));
    $forming->update(['expires_at' => now()->subHour()]);

    $unlocked = $svc->startTeam(User::factory()->create(), gbDeal(target: 1)); // unlocks immediately
    expect($unlocked->fresh()->status)->toBe(GroupBuyTeamStatus::Unlocked);

    expect($svc->expireDueTeams())->toBe(1)
        ->and($forming->fresh()->status)->toBe(GroupBuyTeamStatus::Expired)
        ->and($unlocked->fresh()->status)->toBe(GroupBuyTeamStatus::Unlocked);
});

test('an unlocked membership prices the line at the group price and burns the membership', function () {
    [$buyer, $address] = gbBuyer();
    $deal = gbDeal(6000, 2);

    $svc = app(GroupBuyService::class);
    $team = $svc->startTeam($buyer, $deal);
    $svc->joinTeam(User::factory()->create(), $team);
    expect($team->fresh()->status)->toBe(GroupBuyTeamStatus::Unlocked);

    app(CartService::class)->addItem($buyer, $deal->variant, 1);
    $order = app(CheckoutService::class)->place($buyer, $address, PaymentMethod::Cod);

    $item = $order->subOrders->first()->items->first();
    expect($item->unit_price_sen)->toBe(6000)
        ->and($item->group_buy_id)->toBe($deal->id)
        ->and($order->grand_total_sen)->toBe(6000); // group price, no shipping/tax

    $member = GroupBuyMember::where('group_buy_team_id', $team->id)->where('user_id', $buyer->id)->first();
    expect($member->status)->toBe(GroupBuyMemberStatus::Purchased)
        ->and($member->sub_order_id)->toBe($order->subOrders->first()->id)
        ->and($deal->variant->fresh()->stock)->toBe(19);
});

test('unlocked group-buy order passes after five regular attempts', function () {
    [$buyer] = gbBuyer();
    $deal = gbDeal(6000, 2);

    $svc = app(GroupBuyService::class);
    $team = $svc->startTeam($buyer, $deal);
    $svc->joinTeam(User::factory()->create(), $team);
    app(CartService::class)->addItem($buyer, $deal->variant, 1);

    $key = 'checkout:'.$buyer->id;
    RateLimiter::clear($key);
    RateLimiter::hit($key, 3600);
    RateLimiter::hit($key, 3600);
    RateLimiter::hit($key, 3600);
    RateLimiter::hit($key, 3600);
    RateLimiter::hit($key, 3600);

    Livewire::actingAs($buyer)
        ->test(Checkout::class)
        ->call('placeOrder')
        ->assertDispatched('cart-updated', count: 0);

    $member = GroupBuyMember::where('group_buy_team_id', $team->id)
        ->where('user_id', $buyer->id)
        ->firstOrFail();

    expect($member->status)->toBe(GroupBuyMemberStatus::Purchased)
        ->and($member->sub_order_id)->not->toBeNull()
        ->and(RateLimiter::attempts($key))->toBe(5);
});

test('a forming (not-yet-unlocked) team does not change the checkout price', function () {
    [$buyer, $address] = gbBuyer();
    $deal = gbDeal(6000, 3); // needs 3, only the buyer joins → forming

    app(GroupBuyService::class)->startTeam($buyer, $deal);
    app(CartService::class)->addItem($buyer, $deal->variant, 1);
    $order = app(CheckoutService::class)->place($buyer, $address, PaymentMethod::Cod);

    $item = $order->subOrders->first()->items->first();
    expect($item->unit_price_sen)->toBe(10_000)
        ->and($item->group_buy_id)->toBeNull();
});

test('AL-M3: an unlocked membership no longer prices at the group price once the campaign window has ended', function () {
    [$buyer, $address] = gbBuyer();
    $deal = gbDeal(6000, 2);

    $svc = app(GroupBuyService::class);
    $team = $svc->startTeam($buyer, $deal);
    $svc->joinTeam(User::factory()->create(), $team);
    expect($team->fresh()->status)->toBe(GroupBuyTeamStatus::Unlocked);

    // The deal's campaign window closes — nothing flips group_buys.status
    // (group-buy:expire only expires TEAMS), so status alone still reads
    // Active. Only starts_at/ends_at say the deal is over.
    $deal->update(['ends_at' => now()->subMinute()]);

    app(CartService::class)->addItem($buyer, $deal->variant, 1);
    $order = app(CheckoutService::class)->place($buyer, $address, PaymentMethod::Cod);

    $item = $order->subOrders->first()->items->first();
    expect($item->unit_price_sen)->toBe(10_000) // normal price, group price refused
        ->and($item->group_buy_id)->toBeNull();

    // The membership is untouched — still redeemable if the deal were live again.
    $member = GroupBuyMember::where('group_buy_team_id', $team->id)->where('user_id', $buyer->id)->first();
    expect($member->status)->toBe(GroupBuyMemberStatus::Joined);
});

test('a redeemed membership is not applied twice', function () {
    [$buyer, $address] = gbBuyer();
    $deal = gbDeal(6000, 2);

    $svc = app(GroupBuyService::class);
    $team = $svc->startTeam($buyer, $deal);
    $svc->joinTeam(User::factory()->create(), $team);

    app(CartService::class)->addItem($buyer, $deal->variant, 1);
    app(CheckoutService::class)->place($buyer, $address, PaymentMethod::Cod);

    // Buy the same variant again — group price is spent, normal price applies.
    app(CartService::class)->addItem($buyer, $deal->variant, 1);
    $second = app(CheckoutService::class)->place($buyer, $address, PaymentMethod::Cod);

    expect($second->subOrders->first()->items->first()->unit_price_sen)->toBe(10_000);
});

// HBA-U08-02: one person cannot fill a team alone or repeat a deal.
test('HBA-U08-02: a buyer who bought at the team price cannot start a second team on the same deal', function () {
    [$buyer] = gbBuyer();
    [$friend] = gbBuyer();
    $deal = gbDeal(6000, 2);

    foreach ([1, 2] as $round) {
        Livewire::actingAs($buyer)->test(Panel::class, ['product' => $deal->product])->call('start', $deal->id);
        $team = GroupBuyTeam::where('group_buy_id', $deal->id)->where('initiator_id', $buyer->id)->latest('id')->first();
        Livewire::actingAs($friend)->test(Team::class, ['team' => $team])->call('join');
        app(CartService::class)->addItem($buyer, $deal->variant->fresh(), 1);
        Livewire::actingAs($buyer)->test(Checkout::class)->set('paymentMethod', 'cod')->call('placeOrder');
    }

    $teamPriceUnits = GroupBuyMember::where('user_id', $buyer->id)
        ->where('status', GroupBuyMemberStatus::Purchased)
        ->whereHas('team', fn ($q) => $q->where('group_buy_id', $deal->id))
        ->count();

    expect(GroupBuyTeam::where('group_buy_id', $deal->id)->where('initiator_id', $buyer->id)->count())->toBe(1)
        ->and($teamPriceUnits)->toBe(1);
});

test('HBA-U08-02: a member of a live team cannot start or join another team on the same deal', function () {
    $svc = app(GroupBuyService::class);
    $deal = gbDeal(target: 3);
    $user = User::factory()->create();
    $svc->startTeam($user, $deal);
    $other = $svc->startTeam(User::factory()->create(), $deal);

    expect(fn () => $svc->startTeam($user, $deal))->toThrow(CheckoutException::class, __('You are already in a group for this deal, or have bought at its group price.'))
        ->and(fn () => $svc->joinTeam($user, $other))->toThrow(CheckoutException::class)
        ->and($other->fresh()->members()->count())->toBe(1)
        // a different deal is fine
        ->and($svc->startTeam($user, gbDeal(target: 3))->members()->count())->toBe(1);
});

test('HBA-U08-02: a buyer whose team expired unfilled can start again on the same deal', function () {
    $svc = app(GroupBuyService::class);
    $deal = gbDeal(target: 3);
    $user = User::factory()->create();
    $svc->startTeam($user, $deal)->update(['expires_at' => now()->subMinute()]);

    expect($svc->startTeam($user, $deal)->status)->toBe(GroupBuyTeamStatus::Forming);
});

test('HBA-U08-02: an unverified account can neither start nor join a team', function () {
    $svc = app(GroupBuyService::class);
    $deal = gbDeal(target: 2);
    $team = $svc->startTeam(User::factory()->create(), $deal);
    $unverified = User::factory()->unverified()->create();

    expect(fn () => $svc->joinTeam($unverified, $team))->toThrow(CheckoutException::class, __('Verify your email address to start or join a group buy.'))
        ->and(fn () => $svc->startTeam($unverified, $deal))->toThrow(CheckoutException::class)
        ->and($team->fresh()->status)->toBe(GroupBuyTeamStatus::Forming)
        ->and($team->fresh()->members()->count())->toBe(1);

    $unverified->markEmailAsVerified();
    $svc->joinTeam($unverified->fresh(), $team);
    expect($team->fresh()->status)->toBe(GroupBuyTeamStatus::Unlocked);
});

test('HBA-U08-02: checkout gives the group price once per deal even with a second unlocked membership', function () {
    [$buyer, $address] = gbBuyer();
    $deal = gbDeal(6000, 2);
    $svc = app(GroupBuyService::class);
    $team = $svc->startTeam($buyer, $deal);
    $svc->joinTeam(User::factory()->create(), $team);
    app(CartService::class)->addItem($buyer, $deal->variant, 1);
    app(CheckoutService::class)->place($buyer, $address, PaymentMethod::Cod);

    // A second unlocked seat on the same deal made before this fix (old data).
    $old = GroupBuyTeam::create(['group_buy_id' => $deal->id, 'initiator_id' => $buyer->id, 'code' => 'OLDTEAM1',
        'status' => GroupBuyTeamStatus::Unlocked, 'expires_at' => now()->addDay(), 'completed_at' => now()]);
    $old->members()->create(['user_id' => $buyer->id, 'status' => GroupBuyMemberStatus::Joined]);

    app(CartService::class)->addItem($buyer, $deal->variant, 1);
    $second = app(CheckoutService::class)->place($buyer, $address, PaymentMethod::Cod);

    expect($second->subOrders->first()->items->first()->unit_price_sen)->toBe(10_000);
});

test('HBA-U08-02 gate: cancel then rebuy leaves one live team-price unit, and no second team', function () {
    [$buyer, $address] = gbBuyer();
    $deal = gbDeal(6000, 2);
    $svc = app(GroupBuyService::class);
    $svc->joinTeam(User::factory()->create(), $svc->startTeam($buyer, $deal));

    app(CartService::class)->addItem($buyer, $deal->variant, 1);
    $first = app(CheckoutService::class)->place($buyer, $address, PaymentMethod::Cod);
    app(OrderService::class)->cancel($first->subOrders->first(), ActorType::Buyer, $buyer->id);

    // The seat came back (HB-G003) but it is still a seat on this deal.
    expect(fn () => $svc->startTeam($buyer, $deal))->toThrow(CheckoutException::class);

    app(CartService::class)->addItem($buyer, $deal->variant, 1);
    $second = app(CheckoutService::class)->place($buyer, $address, PaymentMethod::Cod);

    $liveTeamPriceUnits = OrderItem::where('group_buy_id', $deal->id)
        ->whereHas('subOrder', fn ($q) => $q->where('status', '!=', SubOrderStatus::Cancelled)->whereHas('order', fn ($o) => $o->where('user_id', $buyer->id)))
        ->sum('qty');

    expect($second->subOrders->first()->items->first()->unit_price_sen)->toBe(6000)
        ->and((int) $liveTeamPriceUnits)->toBe(1);
});

test('HBA-U08-02 gate: a buyer of an ended deal may join a new deal on the same product', function () {
    [$buyer, $address] = gbBuyer();
    $old = gbDeal(6000, 2);
    $svc = app(GroupBuyService::class);
    $svc->joinTeam(User::factory()->create(), $svc->startTeam($buyer, $old));
    app(CartService::class)->addItem($buyer, $old->variant, 1);
    app(CheckoutService::class)->place($buyer, $address, PaymentMethod::Cod);
    $old->update(['ends_at' => now()->subMinute()]);

    $new = GroupBuy::create(array_merge($old->only('store_id', 'product_id', 'product_variant_id', 'team_window_hours'), [
        'group_price_sen' => 7000, 'target_size' => 2, 'status' => GroupBuyStatus::Active,
        'starts_at' => now()->subMinute(), 'ends_at' => now()->addWeek(),
    ]));
    $svc->joinTeam(User::factory()->create(), $svc->startTeam($buyer, $new));
    app(CartService::class)->addItem($buyer, $new->variant, 1);

    expect(app(CheckoutService::class)->place($buyer, $address, PaymentMethod::Cod)->subOrders->first()->items->first()->unit_price_sen)->toBe(7000);
});
