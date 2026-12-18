<?php

namespace App\Models;

use App\Enums\TwoFactorMethod;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements MustVerifyEmail
{
    use HasApiTokens, HasFactory, HasRoles, Notifiable, SoftDeletes;

    protected $fillable = [
        'name',
        'email',
        'password',
        'phone',
        'phone_verified_at',
        'preferred_locale',
        'preferred_currency',
        // status (active/suspended) is deliberately NOT fillable (audit L3) —
        // suspension moves only through explicit forceFill in the admin path.
        'google_id',
        'tin',
        'privacy_consented_at',
        'privacy_notice_version',
        // HB-G226: set when the user chooses a password (sign-up, reset, change);
        // NULL = random password nobody knows (Google sign-up, admin invite).
        'password_set_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'privacy_consented_at' => 'datetime',
            'password_set_at' => 'datetime',
            'password' => 'hashed',
            'is_superadmin' => 'boolean',
            'two_factor_method' => TwoFactorMethod::class,
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'tin' => 'encrypted', // HB-G198
        ];
    }

    /**
     * The keep-one superadmin count as a LOCKING read (HB-G234): call it inside
     * the transaction that removes or demotes a superadmin, so a second removal
     * running at the same moment waits and then sees the new count.
     * ponytail: is_superadmin has no index, so this locks the users rows it
     * scans for the (short) transaction; index the column if that ever hurts.
     */
    public static function lockedSuperadminCount(): int
    {
        return static::query()->where('is_superadmin', true)->lockForUpdate()->count();
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class);
    }

    public function defaultAddress(): HasOne
    {
        return $this->hasOne(Address::class)->where('is_default', true);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function store(): HasOne
    {
        return $this->hasOne(Store::class);
    }

    public function cart(): HasOne
    {
        return $this->hasOne(Cart::class);
    }

    public function coinWallet(): HasOne
    {
        return $this->hasOne(CoinWallet::class);
    }

    public function affiliate(): HasOne
    {
        return $this->hasOne(Affiliate::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function wishlists(): HasMany
    {
        return $this->hasMany(Wishlist::class);
    }

    public function otpCodes(): HasMany
    {
        return $this->hasMany(OtpCode::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(SupportTicket::class);
    }

    public function knownDevices(): HasMany
    {
        return $this->hasMany(KnownDevice::class);
    }

    /** FCM registration tokens of the mobile app installs signed in as this user. */
    public function deviceTokens(): HasMany
    {
        return $this->hasMany(DeviceToken::class);
    }

    /** Sign out every app install: API tokens and their push registrations go together. */
    public function revokeAppAccess(): void
    {
        $this->tokens()->delete();
        $this->deviceTokens()->delete();
    }

    /**
     * True when this request runs on a restricted bearer token (abilities set
     * and no '*'): today only the Muslim Hub partner token (`buyer`). Such a
     * token may buy, never reach the seller centre, staff preview or a seller
     * web session. Web sessions and ordinary app tokens ('*') are not restricted.
     */
    public function usesBuyerOnlyToken(): bool
    {
        $token = $this->currentAccessToken();

        return $token instanceof PersonalAccessToken
            && is_array($token->abilities)
            && ! in_array('*', $token->abilities, true);
    }

    public function isSuspended(): bool
    {
        return $this->status === 'suspended';
    }

    public function hasTwoFactor(): bool
    {
        return $this->two_factor_method !== null;
    }

    public function hasVerifiedPhone(): bool
    {
        return $this->phone !== null && $this->phone_verified_at !== null;
    }

    /**
     * Burn a recovery code: constant-time match, removed on use (single-use).
     */
    public function consumeRecoveryCode(string $code): bool
    {
        $codes = $this->two_factor_recovery_codes ?? [];
        $input = strtoupper(trim($code));

        foreach ($codes as $index => $stored) {
            if (hash_equals($stored, $input)) {
                unset($codes[$index]);

                $this->forceFill(['two_factor_recovery_codes' => array_values($codes)])->save();

                return true;
            }
        }

        return false;
    }
}
