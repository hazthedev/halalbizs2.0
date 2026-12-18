<?php

namespace App\Livewire\Storefront\Auth;

use App\Enums\AuthContext;
use App\Enums\TwoFactorMethod;
use App\Models\User;
use App\Services\CartService;
use App\Services\DeviceGuard;
use App\Services\DeviceTrust;
use App\Services\OtpService;
use App\Services\TwoFactorVerifier;
use App\Support\ClientIp;
use App\Support\PostLoginRedirect;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Second step of the login: the password passed, the user is parked in
 * the session ('two_factor:user_id') and stays a guest until the code
 * (email / TOTP / recovery) checks out. Also the new-device check for
 * admins and sellers without 2FA ('two_factor:new_device'): an emailed code.
 */
#[Layout('layouts.landing', ['variant' => 'light'])]
class TwoFactorChallenge extends Component
{
    public string $code = '';

    public bool $useRecoveryCode = false;

    public string $recovery_code = '';

    /** "Trust this device for 30 days" — skip the code next time on this device. */
    public bool $trustDevice = false;

    public function mount(): void
    {
        if ($this->pendingUser() === null) {
            $this->abandon();
        }
    }

    public function verify(): void
    {
        $user = $this->pendingUser();

        if ($user === null) {
            $this->abandon();

            return;
        }

        $throttleKey = 'two-factor:'.$user->id.'|'.ClientIp::bucket();
        // Per-user and IP-INDEPENDENT. The key above contains request()->ip(),
        // which is attacker-chosen behind the trusted X-Forwarded-For proxy —
        // so a new spoofed address bought a fresh bucket of 5, and nothing
        // counted failures against the account itself. TOTP has no other
        // ceiling either: the email branch self-destructs its code after 5
        // misses (OtpService), but Totp::verify accepts any guess forever and
        // TwoFactorVerifier's replay memo only records a code once it has
        // ALREADY verified. 20/hour matches the broad buckets in Login::login().
        // The app's POST /auth/two-factor spends the same bucket.
        $userKey = TwoFactorVerifier::accountKey($user);

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $this->addError('code', __('Too many attempts. Try again in :seconds seconds.', [
                'seconds' => RateLimiter::availableIn($throttleKey),
            ]));

            return;
        }

        if (RateLimiter::tooManyAttempts($userKey, TwoFactorVerifier::ACCOUNT_MAX_MISSES)) {
            // Don't just refuse — end the parked challenge. Otherwise whoever
            // holds the stolen password keeps this screen open indefinitely and
            // simply waits out each window; sending them back to /login puts
            // them behind that form's own per-email hourly bucket.
            session()->flash('status', __('Too many two-factor attempts. Log in again to start a new check.'));
            $this->abandon();

            return;
        }

        if (! $this->attemptVerification($user)) {
            RateLimiter::hit($throttleKey);
            RateLimiter::hit($userKey, TwoFactorVerifier::ACCOUNT_MISS_DECAY_SECONDS);

            return;
        }

        RateLimiter::clear($throttleKey);
        RateLimiter::clear($userKey);

        $remember = (bool) session('two_factor:remember', false);
        $context = AuthContext::fromValue(session('two_factor:context'));
        session()->forget(['two_factor:user_id', 'two_factor:remember', 'two_factor:context', 'two_factor:new_device']);

        Auth::loginUsingId($user->id, $remember);
        session()->regenerate();

        app(CartService::class)->mergeSessionCart($user);

        // Unseen device? Record it and alert (silent on the first ever login;
        // an admin/seller's emailed code already told them).
        app(DeviceGuard::class)->record($user, request(), codeEmailed: $this->method($user) === TwoFactorMethod::Email);

        // If they asked, trust this device so the next login on it skips the
        // code. Runs after DeviceGuard::record so it reuses that same row.
        if ($this->trustDevice) {
            app(DeviceTrust::class)->remember($user, request());
        }

        // Role-aware: a stale intended URL must not walk an admin into the
        // seller application (or any section they can't enter).
        $this->redirect(PostLoginRedirect::url($user, $context), navigate: true);
    }

    private function attemptVerification(User $user): bool
    {
        if ($this->useRecoveryCode) {
            $this->validate(['recovery_code' => ['required', 'string']]);

            if (! $user->consumeRecoveryCode($this->recovery_code)) {
                $this->addError('recovery_code', __('That recovery code isn\'t valid — each code works once. Try another from your list.'));

                return false;
            }

            return true;
        }

        $this->validate(['code' => ['required', 'string']]);

        $error = app(TwoFactorVerifier::class)->check($user, $this->code);

        if ($error !== null) {
            $this->addError('code', $error);

            return false;
        }

        return true;
    }

    public function resend(): void
    {
        $user = $this->pendingUser();

        if ($user === null) {
            $this->abandon();

            return;
        }

        if ($this->method($user) !== TwoFactorMethod::Email) {
            return;
        }

        $otp = app(OtpService::class);

        if (! $otp->issue($user, OtpService::PURPOSE_2FA_EMAIL)) {
            $this->addError('code', __('A code was sent moments ago — wait :seconds seconds before requesting another.', [
                'seconds' => max($otp->availableIn($user, OtpService::PURPOSE_2FA_EMAIL), 1),
            ]));

            return;
        }

        $this->resetErrorBag();
        $this->dispatch('toast', message: __('New code sent — check your email.'));
    }

    public function toggleRecovery(): void
    {
        $user = $this->pendingUser();

        if ($user === null) {
            $this->abandon();

            return;
        }

        // Recovery codes exist for authenticator (TOTP) users only.
        if ($user->two_factor_method !== TwoFactorMethod::Totp) {
            return;
        }

        $this->useRecoveryCode = ! $this->useRecoveryCode;
        $this->reset('code', 'recovery_code');
        $this->resetErrorBag();
    }

    private function pendingUser(): ?User
    {
        $id = session('two_factor:user_id');

        if ($id === null) {
            return null;
        }

        $user = User::find($id);

        if ($user === null || $user->isSuspended() || (! $user->hasTwoFactor() && ! session('two_factor:new_device'))) {
            return null;
        }

        return $user;
    }

    private function abandon(): void
    {
        session()->forget(['two_factor:user_id', 'two_factor:remember', 'two_factor:context', 'two_factor:new_device']);

        $this->redirectRoute('login', navigate: true);
    }

    public function render()
    {
        $user = $this->pendingUser();

        return view('livewire.storefront.auth.two-factor-challenge', [
            'method' => $user ? $this->method($user) : null,
            'newDevice' => $user !== null && ! $user->hasTwoFactor(),
            'maskedEmail' => $user ? $this->maskEmail($user->email) : '',
        ])->title(__('Two-factor check'));
    }

    /** No 2FA set up = the new-device check, which always emails its code. */
    private function method(User $user): TwoFactorMethod
    {
        return $user->two_factor_method ?? TwoFactorMethod::Email;
    }

    private function maskEmail(string $email): string
    {
        [$local, $domain] = explode('@', $email, 2);

        $visible = mb_substr($local, 0, min(2, mb_strlen($local)));

        return $visible.str_repeat('•', max(mb_strlen($local) - mb_strlen($visible), 1)).'@'.$domain;
    }
}
