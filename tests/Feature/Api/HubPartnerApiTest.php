<?php

use App\Enums\StoreStatus;
use App\Models\Page;
use App\Models\User;
use App\Services\ContentDrafts;
use App\Services\HubPartnerLinker;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\PersonalAccessToken;

require_once __DIR__.'/SellerApiHelpers.php';

/*
| Muslim Hub partner API (docs/API.md "Partner: Muslim Hub"): server-to-server
| linking with a shared key, buyer-only `muslim-hub` tokens, audit lines.
*/

const HUB_KEY = 'pest-hub-partner-key-0123456789abcdef0123456789';

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    config(['services.hub.partner_key' => HUB_KEY]);
});

function hubPartner(string $key = HUB_KEY)
{
    app('auth')->forgetGuards();

    return test()->withToken($key);
}

function hubLinkBody(array $overrides = []): array
{
    return array_merge([
        'email' => 'aisyah@example.com',
        'name' => 'Aisyah Rahman',
        'hub_user_id' => 'hub-uuid-0001',
        'email_verified_at' => '2026-12-18T01:00:00Z',
        'phone' => '+60123456789',
    ], $overrides);
}

/** A bearer request with a partner-issued token (a fresh guard, see sellerApiAs). */
function asHubToken(string $token)
{
    app('auth')->forgetGuards();

    return test()->withToken($token);
}

// ── users/link ───────────────────────────────────────────────────────────

test('link creates a verified buyer account marked as from the Hub and returns a buyer-only token', function () {
    Notification::fake();

    $r = hubPartner()->postJson('/api/v1/partner/hub/users/link', hubLinkBody())
        ->assertCreated()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('data.created', true);

    $user = User::where('email', 'aisyah@example.com')->firstOrFail();
    expect($r->json('data.halalbizs_user_id'))->toBe($user->id)
        ->and($user->hub_user_id)->toBe('hub-uuid-0001')
        ->and($user->source)->toBe(HubPartnerLinker::SOURCE)
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->password_set_at)->toBeNull()
        ->and($user->phone)->toBe('+60123456789')
        ->and($user->hasRole('buyer'))->toBeTrue();

    // The Hub already verified the address: no HalalBizs verification mail.
    Notification::assertNothingSent();

    $token = PersonalAccessToken::findToken($r->json('data.token'));
    expect($token->name)->toBe('muslim-hub')->and($token->abilities)->toBe(['buyer']);

    asHubToken($r->json('data.token'))->getJson('/api/v1/me')
        ->assertOk()->assertJsonPath('data.email', 'aisyah@example.com')->assertJsonPath('data.email_verified', true);
});

test('link finds an existing account by email (any case), keeps its password and other tokens, and revokes the earlier muslim-hub token', function () {
    $user = User::factory()->create(['email' => 'Aisyah@Example.com', 'email_verified_at' => null]);
    $user->assignRole('buyer');
    $hash = $user->password;
    $own = $user->createToken('own phone')->plainTextToken;

    $first = hubPartner()->postJson('/api/v1/partner/hub/users/link', hubLinkBody())
        ->assertOk()->assertJsonPath('data.created', false)->assertJsonPath('data.halalbizs_user_id', $user->id);
    $second = hubPartner()->postJson('/api/v1/partner/hub/users/link', hubLinkBody())->assertOk();

    expect(User::count())->toBe(1)
        ->and($user->fresh()->password)->toBe($hash)
        ->and($user->fresh()->hub_user_id)->toBe('hub-uuid-0001')
        ->and($user->fresh()->source)->toBeNull()
        ->and($user->fresh()->email_verified_at)->toBeNull() // an existing account's state is not changed
        ->and(PersonalAccessToken::findToken($first->json('data.token')))->toBeNull()
        ->and(PersonalAccessToken::findToken($second->json('data.token')))->not->toBeNull()
        ->and(PersonalAccessToken::findToken($own))->not->toBeNull();
});

test('a suspended account answers 409 account_suspended and a deleted one 409 account_deleted; neither gets a token', function () {
    $suspended = User::factory()->create(['email' => 'aisyah@example.com']);
    $suspended->forceFill(['status' => 'suspended'])->save();

    hubPartner()->postJson('/api/v1/partner/hub/users/link', hubLinkBody())
        ->assertStatus(409)->assertJsonPath('error.code', 'account_suspended');

    $deleted = User::factory()->create(['email' => 'gone@example.com']);
    $deleted->delete();

    hubPartner()->postJson('/api/v1/partner/hub/users/link', hubLinkBody(['email' => 'gone@example.com', 'hub_user_id' => 'hub-uuid-0002']))
        ->assertStatus(409)->assertJsonPath('error.code', 'account_deleted');

    expect(PersonalAccessToken::count())->toBe(0)->and(User::withTrashed()->count())->toBe(2);
});

test('one HalalBizs account belongs to one Hub user and one Hub user to one account (409 hub_link_conflict)', function () {
    hubPartner()->postJson('/api/v1/partner/hub/users/link', hubLinkBody())->assertCreated();

    hubPartner()->postJson('/api/v1/partner/hub/users/link', hubLinkBody(['hub_user_id' => 'hub-uuid-0009']))
        ->assertStatus(409)->assertJsonPath('error.code', 'hub_link_conflict');
    hubPartner()->postJson('/api/v1/partner/hub/users/link', hubLinkBody(['email' => 'other@example.com']))
        ->assertStatus(409)->assertJsonPath('error.code', 'hub_link_conflict');

    expect(User::count())->toBe(1);
});

test('link validates its body', function () {
    hubPartner()->postJson('/api/v1/partner/hub/users/link', hubLinkBody(['email' => 'not-an-email', 'hub_user_id' => 'bad id!', 'email_verified_at' => null]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email', 'hub_user_id', 'email_verified_at'], 'error.fields');
});

// ── Key, rate limit, audit ───────────────────────────────────────────────

test('a wrong, missing or unconfigured key answers 401 on every partner route', function () {
    hubPartner('wrong-key-wrong-key-wrong-key-wrong-key')->postJson('/api/v1/partner/hub/users/link', hubLinkBody())->assertUnauthorized();
    app('auth')->forgetGuards();
    test()->withoutToken()->postJson('/api/v1/partner/hub/users/hub-uuid-0001/token')->assertUnauthorized();
    hubPartner('')->deleteJson('/api/v1/partner/hub/users/hub-uuid-0001/link')->assertUnauthorized();

    // A configured key shorter than 32 characters opens nothing, not even with that key.
    config(['services.hub.partner_key' => 'short']);
    hubPartner('short')->postJson('/api/v1/partner/hub/users/link', hubLinkBody())->assertUnauthorized();
    config(['services.hub.partner_key' => null]);
    hubPartner('')->postJson('/api/v1/partner/hub/users/link', hubLinkBody())->assertUnauthorized();

    expect(User::count())->toBe(0);
});

test('every call writes one audit line with hub_user_id, action and result, never the key or the token', function () {
    Log::spy();

    $r = hubPartner()->postJson('/api/v1/partner/hub/users/link', hubLinkBody())->assertCreated();
    hubPartner('wrong-key-wrong-key-wrong-key-wrong-key')->postJson('/api/v1/partner/hub/users/hub-uuid-0001/token')->assertUnauthorized();

    $lines = [];
    Log::shouldHaveReceived('info')->withArgs(function ($message, $context = []) use (&$lines) {
        if ($message === 'hub-partner') {
            $lines[] = $context;
        }

        return true;
    });

    expect($lines)->toHaveCount(2)
        ->and($lines[0])->toMatchArray(['hub_user_id' => 'hub-uuid-0001', 'action' => 'link', 'result' => 'created'])
        ->and($lines[1])->toMatchArray(['hub_user_id' => 'hub-uuid-0001', 'result' => 'unauthorized']);

    $all = json_encode($lines);
    expect($all)->not->toContain(HUB_KEY)
        ->not->toContain('wrong-key')
        ->not->toContain((string) $r->json('data.token'))
        ->not->toContain('aisyah@example.com');
});

test('the hub-partner limiter answers 429 after 120 calls a minute from one connection', function () {
    for ($i = 0; $i < 120; $i++) {
        hubPartner()->deleteJson('/api/v1/partner/hub/users/nobody/link')->assertOk();
    }

    hubPartner()->deleteJson('/api/v1/partner/hub/users/nobody/link')->assertStatus(429);
});

// ── users/{id}/token and users/{id}/link ─────────────────────────────────

test('token re-issues the muslim-hub token and revokes the previous one; an unknown Hub user is 404 not_linked', function () {
    $link = hubPartner()->postJson('/api/v1/partner/hub/users/link', hubLinkBody())->assertCreated();

    $again = hubPartner()->postJson('/api/v1/partner/hub/users/hub-uuid-0001/token')
        ->assertOk()->assertJsonPath('data.halalbizs_user_id', $link->json('data.halalbizs_user_id'));

    expect(PersonalAccessToken::findToken($link->json('data.token')))->toBeNull()
        ->and(PersonalAccessToken::findToken($again->json('data.token'))?->abilities)->toBe(['buyer']);

    hubPartner()->postJson('/api/v1/partner/hub/users/hub-uuid-0404/token')
        ->assertNotFound()->assertJsonPath('error.code', 'not_linked');
});

test('token refuses a suspended account (409) and issues nothing', function () {
    hubPartner()->postJson('/api/v1/partner/hub/users/link', hubLinkBody())->assertCreated();
    User::where('hub_user_id', 'hub-uuid-0001')->first()->forceFill(['status' => 'suspended'])->save();

    hubPartner()->postJson('/api/v1/partner/hub/users/hub-uuid-0001/token')
        ->assertStatus(409)->assertJsonPath('error.code', 'account_suspended');
});

test('unlink revokes only the muslim-hub tokens, forgets the hub id and never deletes the account', function () {
    $link = hubPartner()->postJson('/api/v1/partner/hub/users/link', hubLinkBody())->assertCreated();
    $user = User::where('hub_user_id', 'hub-uuid-0001')->firstOrFail();
    $own = $user->createToken('own phone')->plainTextToken;

    hubPartner()->deleteJson('/api/v1/partner/hub/users/hub-uuid-0001/link')->assertOk()->assertJsonPath('data.revoked', 1);

    expect(PersonalAccessToken::findToken($link->json('data.token')))->toBeNull()
        ->and(PersonalAccessToken::findToken($own))->not->toBeNull()
        ->and($user->fresh())->not->toBeNull()
        ->and($user->fresh()->trashed())->toBeFalse()
        ->and($user->fresh()->hub_user_id)->toBeNull();

    // Idempotent, and a later link pairs again.
    hubPartner()->deleteJson('/api/v1/partner/hub/users/hub-uuid-0001/link')->assertOk()->assertJsonPath('data.revoked', 0);
    hubPartner()->postJson('/api/v1/partner/hub/users/link', hubLinkBody())->assertOk()->assertJsonPath('data.created', false);
});

// ── Ability scoping ──────────────────────────────────────────────────────

test('a seller may link, but the muslim-hub token stays buyer-only: no seller centre, no seller web sign-in', function () {
    $seller = sellerApiUser(StoreStatus::Approved);
    $seller->forceFill(['email_verified_at' => now()])->save();

    $link = hubPartner()->postJson('/api/v1/partner/hub/users/link', hubLinkBody(['email' => $seller->email]))
        ->assertOk()->assertJsonPath('data.created', false);
    $token = $link->json('data.token');

    asHubToken($token)->getJson('/api/v1/seller/dashboard')->assertForbidden()->assertJsonPath('error.code', 'buyer_token');
    asHubToken($token)->postJson('/api/v1/me/web-sign-in-link', ['to' => 'support'])->assertForbidden()->assertJsonPath('error.code', 'buyer_token');
    asHubToken($token)->getJson('/api/v1/cart')->assertOk();

    // The seller's own app token is unchanged.
    sellerApiAs($seller)->getJson('/api/v1/seller/dashboard')->assertOk();
});

test('a buyer-only token may open buyer web pages but no seller page', function () {
    $token = hubPartner()->postJson('/api/v1/partner/hub/users/link', hubLinkBody())->json('data.token');

    asHubToken($token)->postJson('/api/v1/me/web-sign-in-link', ['to' => 'support'])->assertOk();
    asHubToken($token)->postJson('/api/v1/me/web-sign-in-link', ['to' => 'seller-apply'])
        ->assertForbidden()->assertJsonPath('error.code', 'buyer_token');
});

test('a staff account linked through the Hub never previews drafts with its muslim-hub token', function () {
    $editor = contentEditor();
    $editor->forceFill(['email_verified_at' => now()])->save();
    Page::create(['slug' => 'about', 'title' => ['en' => 'About us'], 'body' => ['en' => '<p>x</p>'], 'is_active' => true]);

    $token = hubPartner()->postJson('/api/v1/partner/hub/users/link', hubLinkBody(['email' => $editor->email]))->json('data.token');

    asHubToken($token)->getJson('/api/v1/me')->assertOk();
    $viewer = User::find($editor->id)->withAccessToken(PersonalAccessToken::findToken($token));
    expect($viewer->usesBuyerOnlyToken())->toBeTrue()
        ->and(User::find($editor->id)->withAccessToken(PersonalAccessToken::findToken($editor->createToken('own')->plainTextToken))->usesBuyerOnlyToken())->toBeFalse();

    asHubToken($token)->getJson('/api/v1/pages/about?preview=1')->assertOk();
    expect(app(ContentDrafts::class)->previewing)->toBeFalse();
});
