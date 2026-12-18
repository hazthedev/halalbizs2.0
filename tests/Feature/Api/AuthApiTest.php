<?php

use App\Livewire\Admin\Buyers\Detail;
use App\Livewire\Storefront\Auth\Login;
use App\Livewire\Storefront\Auth\TwoFactorChallenge;
use App\Models\User;
use App\Notifications\TwoFactorCodeNotification;
use App\Services\OtpService;
use App\Services\TwoFactorVerifier;
use App\Support\Totp;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(fn () => $this->seed(RoleSeeder::class));

/** Pull the most recent 2FA code out of the faked notification channel. */
function apiLatestTwoFactorCode(User $user): string
{
    $codes = [];

    Notification::assertSentTo($user, TwoFactorCodeNotification::class, function (TwoFactorCodeNotification $notification) use (&$codes) {
        $codes[] = $notification->code;

        return true;
    });

    return end($codes);
}

function apiLogin(User $user, string $password = 'password')
{
    return test()->postJson('/api/v1/auth/login', [
        'email' => $user->email,
        'password' => $password,
        'device_name' => 'pest-phone',
    ]);
}

// ── Register ────────────────────────────────────────────────────────────

test('register creates a buyer, sends the verification email and returns a token', function () {
    Notification::fake();
    Http::fake(); // the breach check: an empty HIBP answer means "not compromised"

    $response = $this->postJson('/api/v1/auth/register', [
        'name' => 'Aisha binti Ali',
        'email' => 'aisha@example.com',
        'password' => 'correct-horse-battery',
        'password_confirmation' => 'correct-horse-battery',
        'device_name' => 'pest-phone',
        'terms' => true,
    ]);

    $response->assertCreated()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('data.user.email', 'aisha@example.com')
        ->assertJsonPath('data.user.email_verified', false)
        ->assertJsonPath('data.user.roles', ['buyer']);

    $user = User::where('email', 'aisha@example.com')->firstOrFail();

    expect($user->hasRole('buyer'))->toBeTrue()
        ->and($user->tokens()->where('name', 'pest-phone')->count())->toBe(1);

    Notification::assertSentTo($user, VerifyEmail::class);
});

test('register stores when the buyer agreed and which privacy notice they saw (PDPA proof)', function () {
    Notification::fake();
    Http::fake();
    config(['app.privacy_notice_version' => '2026-06-24']);
    $this->travelTo('2026-11-23 10:15:00');

    $this->postJson('/api/v1/auth/register', [
        'name' => 'Aisha binti Ali',
        'email' => 'aisha@example.com',
        'password' => 'correct-horse-battery',
        'password_confirmation' => 'correct-horse-battery',
        'device_name' => 'pest-phone',
        'terms' => true,
    ])->assertCreated();

    $user = User::where('email', 'aisha@example.com')->firstOrFail();

    expect($user->privacy_consented_at?->toDateTimeString())->toBe('2026-11-23 10:15:00')
        ->and($user->privacy_notice_version)->toBe('2026-06-24');
});

test('register without consent is refused with a terms field error', function () {
    Http::fake();

    $this->postJson('/api/v1/auth/register', [
        'name' => 'Aisha binti Ali',
        'email' => 'aisha@example.com',
        'password' => 'correct-horse-battery',
        'password_confirmation' => 'correct-horse-battery',
        'device_name' => 'pest-phone',
    ])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonPath('error.fields.terms.0', 'Please agree to the terms and privacy policy to create an account.');

    expect(User::where('email', 'aisha@example.com')->exists())->toBeFalse();
});

test('register rejects a weak password with the validation envelope', function () {
    $this->postJson('/api/v1/auth/register', [
        'name' => 'Aisha',
        'email' => 'aisha@example.com',
        'password' => 'short7c',
        'password_confirmation' => 'short7c',
        'device_name' => 'pest-phone',
    ])
        ->assertStatus(422)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonStructure(['error' => ['code', 'message', 'fields' => ['password']]]);

    expect(User::where('email', 'aisha@example.com')->exists())->toBeFalse();
});

// ── Login ───────────────────────────────────────────────────────────────

test('login returns a token and the user', function () {
    $user = User::factory()->create();
    $user->assignRole('buyer');

    apiLogin($user)
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('data.user.id', $user->id)
        ->assertJsonStructure(['data' => ['token', 'user' => ['id', 'name', 'email', 'email_verified', 'roles', 'store', 'unread_notifications', 'coins']]]);

    expect($user->tokens()->count())->toBe(1);
});

test('login with the wrong password is a 422 on the email field', function () {
    $user = User::factory()->create();

    apiLogin($user, 'nope-nope-nope')
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonPath('error.fields.email.0', __('These details don\'t match our records — check your email and password.'));

    expect($user->tokens()->count())->toBe(0);
});

test('login is throttled after five attempts for one email', function () {
    $user = User::factory()->create();

    foreach (range(1, 5) as $attempt) {
        apiLogin($user, 'wrong-password')->assertStatus(422);
    }

    apiLogin($user)
        ->assertStatus(429)
        ->assertJsonPath('error.code', 'throttled')
        ->assertHeader('Retry-After');
});

test('wrong passwords from one address cannot lock the owner out from another', function () {
    $user = User::factory()->create();
    $user->assignRole('buyer');
    $from = fn (string $ip) => test()->withServerVariables(['REMOTE_ADDR' => $ip]);

    // 20 wrong passwords in 4 minutes from one address: the per-minute cap
    // resets each minute, the per-hour cap of 20 then holds.
    foreach (range(1, 4) as $minute) {
        foreach (range(1, 5) as $attempt) {
            $from('203.0.113.5');
            apiLogin($user, 'wrong-password')->assertStatus(422);
        }
        $this->travel(61)->seconds();
    }

    $from('203.0.113.5');
    apiLogin($user)->assertStatus(429)->assertJsonPath('error.code', 'throttled')->assertHeader('Retry-After');

    $from('198.51.100.7');
    apiLogin($user)->assertOk()->assertJsonPath('data.user.id', $user->id);
});

test('successful logins do not count toward the login limit', function () {
    $user = User::factory()->create();
    $user->assignRole('buyer');

    foreach (range(1, 8) as $attempt) {
        apiLogin($user)->assertOk();
    }

    apiLogin($user, 'wrong-password')->assertStatus(422);
});

test('one address spraying many emails is stopped after 20 failures an hour', function () {
    foreach (range(1, 20) as $n) {
        $this->postJson('/api/v1/auth/login', ['email' => "spray{$n}@example.com", 'password' => 'guess', 'device_name' => 'p'])
            ->assertStatus(422);
    }

    $this->postJson('/api/v1/auth/login', ['email' => 'spray21@example.com', 'password' => 'guess', 'device_name' => 'p'])
        ->assertStatus(429)
        ->assertJsonPath('error.code', 'throttled');
});

test('a password holder gets at most 20 two-factor challenges an hour per account', function () {
    $user = User::factory()->create(['two_factor_method' => 'totp', 'two_factor_secret' => (new Totp)->generateSecret()]);

    // Four logins a minute stay under the per-minute cap; 202s are not failures.
    foreach (range(1, 5) as $minute) {
        foreach (range(1, 4) as $attempt) {
            apiLogin($user)->assertStatus(202);
        }
        $this->travel(61)->seconds();
    }

    apiLogin($user)->assertStatus(429)->assertJsonPath('error.code', 'throttled');
});

test('a non-string email is a validation error, not a server error', function () {
    $this->postJson('/api/v1/auth/login', ['email' => ['a@example.com'], 'password' => 'x', 'device_name' => 'p'])
        ->assertStatus(422);
});

test('a suspended user cannot log in', function () {
    $user = User::factory()->create();
    $user->forceFill(['status' => 'suspended'])->save();

    apiLogin($user)
        ->assertStatus(422)
        ->assertJsonPath('error.fields.email.0', __('Your account has been suspended.'));

    expect($user->tokens()->count())->toBe(0);
});

test('suspending a user ends their bearer sessions: the admin screen deletes the tokens, and a leftover token is refused', function () {
    $user = User::factory()->create();
    $user->assignRole('buyer');
    $token = apiLogin($user)->assertOk()->json('data.token');

    app('auth')->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/me')->assertOk();

    // The admin screen revokes every token outright...
    $admin = makeAdmin(User::factory()->create());
    Livewire::actingAs($admin)
        ->test(Detail::class, ['user' => $user])
        ->set('suspendReason', 'Abuse pattern on returns')
        ->call('suspend')
        ->assertHasNoErrors();

    expect($user->tokens()->count())->toBe(0);

    // ...and a token minted some other way dies on its first request.
    $leftover = $user->createToken('leftover')->plainTextToken;

    app('auth')->forgetGuards();
    $this->withToken($leftover)->getJson('/api/v1/me')
        ->assertStatus(401)
        ->assertJsonPath('error.code', 'unauthenticated');

    expect($user->tokens()->count())->toBe(0);
});

// ── Two-factor ──────────────────────────────────────────────────────────

test('email 2FA: login answers 202 with a challenge, wrong codes 422, the right code a token', function () {
    Notification::fake();

    $user = User::factory()->create(['two_factor_method' => 'email']);

    $response = apiLogin($user)
        ->assertStatus(202)
        ->assertJsonPath('ok', true)
        ->assertJsonPath('data.two_factor.method', 'email')
        ->assertJsonMissingPath('data.token');

    $challenge = $response->json('data.two_factor.challenge');
    $code = apiLatestTwoFactorCode($user);
    $wrong = $code === '000000' ? '111111' : '000000';

    $this->postJson('/api/v1/auth/two-factor', ['challenge' => $challenge, 'code' => $wrong, 'device_name' => 'pest-phone'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonStructure(['error' => ['fields' => ['code']]]);

    expect($user->tokens()->count())->toBe(0);

    $this->postJson('/api/v1/auth/two-factor', ['challenge' => $challenge, 'code' => $code, 'device_name' => 'pest-phone'])
        ->assertOk()
        ->assertJsonPath('data.user.id', $user->id)
        ->assertJsonStructure(['data' => ['token']]);

    expect($user->tokens()->count())->toBe(1);

    // The challenge is single-use.
    $this->postJson('/api/v1/auth/two-factor', ['challenge' => $challenge, 'code' => $code, 'device_name' => 'pest-phone'])
        ->assertStatus(422)
        ->assertJsonStructure(['error' => ['fields' => ['challenge']]]);
});

test('TOTP 2FA: five wrong codes forget the challenge; a fresh challenge accepts the RFC 6238 code', function () {
    $totp = new Totp;
    $secret = $totp->generateSecret();

    $user = User::factory()->create(['two_factor_method' => 'totp', 'two_factor_secret' => $secret]);

    $challenge = apiLogin($user)->assertStatus(202)->json('data.two_factor.challenge');

    foreach (range(1, 5) as $attempt) {
        $this->postJson('/api/v1/auth/two-factor', ['challenge' => $challenge, 'code' => '000000', 'device_name' => 'pest-phone'])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['fields' => ['code']]]);
    }

    // Sixth try: the challenge itself is gone, even with the right code.
    $this->postJson('/api/v1/auth/two-factor', ['challenge' => $challenge, 'code' => $totp->code($secret), 'device_name' => 'pest-phone'])
        ->assertStatus(422)
        ->assertJsonStructure(['error' => ['fields' => ['challenge']]]);

    $this->travel(61)->seconds(); // past the per-minute login limiter

    $challenge = apiLogin($user)->assertStatus(202)->json('data.two_factor.challenge');

    $this->postJson('/api/v1/auth/two-factor', ['challenge' => $challenge, 'code' => $totp->code($secret), 'device_name' => 'pest-phone'])
        ->assertOk()
        ->assertJsonStructure(['data' => ['token']]);
});

// HBA-U02-01: a fresh challenge used to bring 5 fresh guesses, so a password
// holder guessed about 100 codes an hour on the app. Wrong codes now count per
// ACCOUNT in the web step's own bucket (20 an hour), checked before the code.
test('TOTP 2FA: wrong codes are capped per account across challenges, and over the cap even the right code is refused', function () {
    $totp = new Totp;
    $secret = $totp->generateSecret();
    $user = User::factory()->create(['two_factor_method' => 'totp', 'two_factor_secret' => $secret]);
    $wrong = fn () => $totp->code($secret) === '123456' ? '654321' : '123456';

    foreach (range(1, 4) as $round) {
        $challenge = apiLogin($user)->assertStatus(202)->json('data.two_factor.challenge');

        foreach (range(1, 5) as $miss) {
            $this->postJson('/api/v1/auth/two-factor', ['challenge' => $challenge, 'code' => $wrong(), 'device_name' => 'pest-phone'])
                ->assertStatus(422)
                ->assertJsonStructure(['error' => ['fields' => ['code']]]);
        }
    }

    // 21st wrong code, on a brand-new challenge: refused before it is checked.
    $challenge = apiLogin($user)->assertStatus(202)->json('data.two_factor.challenge');
    $this->postJson('/api/v1/auth/two-factor', ['challenge' => $challenge, 'code' => $wrong(), 'device_name' => 'pest-phone'])
        ->assertStatus(429)
        ->assertJsonPath('error.code', 'throttled')
        ->assertHeader('Retry-After');

    // The right code is refused the same way, and the verifier never saw it
    // (its replay memo stays empty), so the answer is no oracle.
    $code = $totp->code($secret);
    $challenge = apiLogin($user)->assertStatus(202)->json('data.two_factor.challenge');
    $this->postJson('/api/v1/auth/two-factor', ['challenge' => $challenge, 'code' => $code, 'device_name' => 'pest-phone'])
        ->assertStatus(429)
        ->assertJsonPath('error.code', 'throttled')
        ->assertHeader('Retry-After');

    expect(Cache::has('totp-used:'.$user->id.':'.$code))->toBeFalse()
        ->and($user->tokens()->count())->toBe(0);

    // The window passes: the right code works again and clears the count.
    $this->travel(3601)->seconds();
    $challenge = apiLogin($user)->assertStatus(202)->json('data.two_factor.challenge');
    $this->postJson('/api/v1/auth/two-factor', ['challenge' => $challenge, 'code' => $totp->code($secret), 'device_name' => 'pest-phone'])
        ->assertOk();

    expect(RateLimiter::attempts('two-factor-user:'.$user->id))->toBe(0);
});

test('2FA: the web challenge and the app share one per-account budget of wrong codes', function () {
    $totp = new Totp;
    $secret = $totp->generateSecret();
    $user = User::factory()->create(['two_factor_method' => 'totp', 'two_factor_secret' => $secret]);
    $wrong = fn () => $totp->code($secret) === '123456' ? '654321' : '123456';

    // 10 wrong codes on the web step (its per-IP bucket of 5 cleared between,
    // so only the per-account bucket is in play).
    Livewire::test(Login::class)->set('email', $user->email)->set('password', 'password')->call('login');
    foreach (range(1, 10) as $miss) {
        RateLimiter::clear('two-factor:'.$user->id.'|'.request()->ip());
        Livewire::test(TwoFactorChallenge::class)->set('code', $wrong())->call('verify')->assertHasErrors('code');
    }

    // 10 more on the app: 20 in all.
    foreach (range(1, 2) as $round) {
        $challenge = apiLogin($user)->assertStatus(202)->json('data.two_factor.challenge');
        foreach (range(1, 5) as $miss) {
            $this->postJson('/api/v1/auth/two-factor', ['challenge' => $challenge, 'code' => $wrong(), 'device_name' => 'pest-phone'])
                ->assertStatus(422);
        }
    }

    // The app sees the web's misses...
    $challenge = apiLogin($user)->assertStatus(202)->json('data.two_factor.challenge');
    $this->postJson('/api/v1/auth/two-factor', ['challenge' => $challenge, 'code' => $totp->code($secret), 'device_name' => 'pest-phone'])
        ->assertStatus(429)
        ->assertJsonPath('error.code', 'throttled');

    // ...and the web sees the app's: its parked challenge is ended.
    RateLimiter::clear('two-factor:'.$user->id.'|'.request()->ip());
    Livewire::test(TwoFactorChallenge::class)->set('code', $totp->code($secret))->call('verify')->assertRedirect(route('login'));
    $this->assertGuest();
});

test('2FA: requests with an unknown or expired challenge never spend an account\'s guess budget', function () {
    $totp = new Totp;
    $secret = $totp->generateSecret();
    $user = User::factory()->create(['two_factor_method' => 'totp', 'two_factor_secret' => $secret]);

    $expired = apiLogin($user)->assertStatus(202)->json('data.two_factor.challenge');
    $this->travel(11)->minutes();

    foreach (range(1, 21) as $try) {
        $challenge = $try % 2 ? (string) Str::uuid() : $expired;
        $this->postJson('/api/v1/auth/two-factor', ['challenge' => $challenge, 'code' => '000000', 'device_name' => 'pest-phone'])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['fields' => ['challenge']]]);
    }

    expect(RateLimiter::attempts('two-factor-user:'.$user->id))->toBe(0);

    $challenge = apiLogin($user)->assertStatus(202)->json('data.two_factor.challenge');
    $this->postJson('/api/v1/auth/two-factor', ['challenge' => $challenge, 'code' => $totp->code($secret), 'device_name' => 'pest-phone'])
        ->assertOk();
});

// Check-then-count let parallel posts on several challenges all pass one stale
// check (up to one extra guess per open challenge). The app now counts the try
// before the verifier runs, so a parallel request already sees it.
test('2FA: the app counts a try against the account before the code is checked', function () {
    $totp = new Totp;
    $secret = $totp->generateSecret();
    $user = User::factory()->create(['two_factor_method' => 'totp', 'two_factor_secret' => $secret]);
    $wrong = fn () => $totp->code($secret) === '123456' ? '654321' : '123456';
    $seen = new ArrayObject;

    app()->instance(TwoFactorVerifier::class, new class(new Totp, app(OtpService::class), $seen) extends TwoFactorVerifier
    {
        public function __construct(Totp $totp, OtpService $otp, private ArrayObject $seen)
        {
            parent::__construct($totp, $otp);
        }

        public function check(User $user, string $code): ?string
        {
            $this->seen[] = RateLimiter::attempts(self::accountKey($user));

            return parent::check($user, $code);
        }
    });

    $challenge = apiLogin($user)->assertStatus(202)->json('data.two_factor.challenge');
    $this->postJson('/api/v1/auth/two-factor', ['challenge' => $challenge, 'code' => $wrong(), 'device_name' => 'pest-phone'])->assertStatus(422);
    $this->postJson('/api/v1/auth/two-factor', ['challenge' => $challenge, 'code' => $totp->code($secret), 'device_name' => 'pest-phone'])->assertOk();

    expect($seen->getArrayCopy())->toBe([1, 2])
        ->and(RateLimiter::attempts('two-factor-user:'.$user->id))->toBe(0);
});

// ── Logout, forgot password, resend ─────────────────────────────────────

test('logout revokes only the current token', function () {
    $user = User::factory()->create();
    $phone = $user->createToken('phone')->plainTextToken;
    $user->createToken('tablet');

    $this->withToken($phone)->postJson('/api/v1/auth/logout')->assertOk()->assertJsonPath('ok', true);

    expect($user->tokens()->pluck('name')->all())->toBe(['tablet']);

    app('auth')->forgetGuards(); // one app per test: drop the guard's cached user
    $this->withToken($phone)->getJson('/api/v1/me')
        ->assertStatus(401)
        ->assertJsonPath('error.code', 'unauthenticated');
});

test('forgot password always answers 200 and sends the reset link when the account exists', function () {
    Notification::fake();
    $user = User::factory()->create();

    $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertOk()->assertJsonPath('ok', true);
    $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.com'])->assertOk()->assertJsonPath('ok', true);

    Notification::assertSentTo($user, ResetPassword::class);

    // Five per hour per (email, connection), then 429.
    foreach (range(1, 4) as $attempt) {
        $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertOk();
    }
    $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])
        ->assertStatus(429)
        ->assertJsonPath('error.code', 'throttled');
});

test('verification resend sends the email for an unverified user only', function () {
    Notification::fake();

    $unverified = User::factory()->unverified()->create();
    $verified = User::factory()->create();

    $this->withToken($unverified->createToken('p')->plainTextToken)
        ->postJson('/api/v1/auth/verification/resend')
        ->assertOk()
        ->assertJsonPath('data.verified', false);

    app('auth')->forgetGuards(); // one app per test: drop the guard's cached user
    $this->withToken($verified->createToken('p')->plainTextToken)
        ->postJson('/api/v1/auth/verification/resend')
        ->assertOk()
        ->assertJsonPath('data.verified', true);

    Notification::assertSentTo($unverified, VerifyEmail::class);
    Notification::assertNotSentTo($verified, VerifyEmail::class);
});
