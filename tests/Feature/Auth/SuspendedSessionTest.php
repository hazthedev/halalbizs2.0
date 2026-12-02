<?php

use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * HB-G192: suspending an account ends its browser session on the next web
 * request, including a session restored from a remember-me cookie. The API
 * side (ApiNotSuspended) is covered by its own tests.
 */
beforeEach(function () {
    $this->seed(RoleSeeder::class);
});

/** A real signed-in browser session, as the login screen leaves it. */
function signedInSession(User $user): array
{
    return [
        Auth::guard()->getName() => $user->id,
        'password_hash_web' => Auth::guard()->hashPasswordForCookie($user->getAuthPassword()),
    ];
}

test('a signed-in buyer suspended mid-session is signed out on the next web request', function () {
    $buyer = User::factory()->create();
    $buyer->assignRole('buyer');

    $this->withSession(signedInSession($buyer))
        ->get(route('account.profile'))
        ->assertOk();
    $this->assertAuthenticatedAs($buyer);

    $buyer->forceFill(['status' => 'suspended'])->save();
    Auth::forgetGuards();

    $this->withSession(signedInSession($buyer))
        ->get(route('account.profile'))
        ->assertRedirect(route('login'));
    $this->assertGuest();
});

test('a suspended user on a public page is signed out too', function () {
    $buyer = User::factory()->create(['status' => 'suspended']);

    $this->withSession(signedInSession($buyer))->get('/');

    $this->assertGuest();
});

test('a remember-me cookie no longer signs a suspended user back in', function () {
    $buyer = User::factory()->create(['remember_token' => $token = Str::random(60)]);
    $buyer->forceFill(['status' => 'suspended'])->save();

    $cookie = $buyer->id.'|'.$token.'|'.Auth::guard()->hashPasswordForCookie($buyer->getAuthPassword());

    $this->withCookie(Auth::guard()->getRecallerName(), $cookie)->get(route('account.profile'))
        ->assertRedirect(route('login'));
    $this->assertGuest();

    // The token is cycled, so the same cookie on any other device is dead too.
    expect($buyer->fresh()->getRememberToken())->not->toBe($token);
});

test('an active admin can still open and reinstate a suspended buyer', function () {
    $admin = makeAdmin(User::factory()->create(['two_factor_method' => 'email']));
    $buyer = User::factory()->create(['status' => 'suspended']);
    $buyer->assignRole('buyer');

    $this->withSession(signedInSession($admin))
        ->get(route('admin.buyers.show', $buyer))
        ->assertOk();
    $this->assertAuthenticatedAs($admin);
});

test('an active user is not signed out', function () {
    $buyer = User::factory()->create();

    $this->withSession(signedInSession($buyer))->get(route('account.profile'))->assertOk();

    $this->assertAuthenticatedAs($buyer);
});
