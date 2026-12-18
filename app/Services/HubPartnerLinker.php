<?php

namespace App\Services;

use App\Exceptions\HubPartnerRefusal;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Muslim Hub partner link (docs/API.md "Partner: Muslim Hub"). The Hub's
 * server links a Hub user to a HalalBizs account by the email the Hub has
 * verified, without the account's password, and receives a buyer-only Sanctum
 * token named `muslim-hub`. One live `muslim-hub` token per account: every
 * issue revokes the previous ones. Never deletes an account.
 *
 * Trust note (owner decision 2026-12-18): HalalBizs trusts the Hub's email
 * verification. Mitigations: strong shared key, buyer-only abilities, one
 * audit line per call, revocation on unlink, the `hub-partner` rate limiter.
 */
class HubPartnerLinker
{
    public const TOKEN_NAME = 'muslim-hub';

    /** No '*': the seller centre, staff preview and seller web sign-in refuse it (User::usesBuyerOnlyToken). */
    public const ABILITIES = ['buyer'];

    public const SOURCE = 'muslim_hub';

    /**
     * @param  array{email: string, name: string, hub_user_id: string, email_verified_at: string, phone?: string|null}  $data
     * @return array{user: User, token: string, created: bool}
     */
    public function link(array $data): array
    {
        try {
            return $this->linkOnce($data);
        } catch (UniqueConstraintViolationException) {
            // A parallel call created the account (or took the hub id) first: the second pass finds it.
            return $this->linkOnce($data);
        }
    }

    /** @return array{user: User, token: string} */
    public function reissue(string $hubUserId): array
    {
        $user = User::withTrashed()->where('hub_user_id', $hubUserId)->first();

        if ($user === null) {
            throw new HubPartnerRefusal('not_linked', __('No HalalBizs account is linked to this Hub user.'), 404);
        }

        $this->assertUsable($user);

        return ['user' => $user, 'token' => $this->issueToken($user)];
    }

    /** Revokes the `muslim-hub` tokens and forgets the hub id. -> tokens revoked (0 when nothing is linked). */
    public function unlink(string $hubUserId): int
    {
        $user = User::withTrashed()->where('hub_user_id', $hubUserId)->first();

        if ($user === null) {
            return 0;
        }

        return DB::transaction(function () use ($user) {
            $revoked = $user->tokens()->where('name', self::TOKEN_NAME)->delete();
            $user->forceFill(['hub_user_id' => null])->save();

            return $revoked;
        });
    }

    /** One structured log line per partner call: who, what, outcome. Never a key, token or email. */
    public static function audit(string $hubUserId, string $action, string $result, ?int $halalbizsUserId = null): void
    {
        Log::info('hub-partner', array_filter([
            'hub_user_id' => Str::limit($hubUserId, 64, ''),
            'action' => $action,
            'result' => $result,
            'halalbizs_user_id' => $halalbizsUserId,
        ], fn ($v) => $v !== null && $v !== ''));
    }

    /** @return array{user: User, token: string, created: bool} */
    private function linkOnce(array $data): array
    {
        $email = Str::lower(trim($data['email']));
        $hubUserId = $data['hub_user_id'];

        return DB::transaction(function () use ($data, $email, $hubUserId) {
            $user = User::withTrashed()->whereRaw('LOWER(email) = ?', [$email])->lockForUpdate()->first();
            $holder = User::withTrashed()->where('hub_user_id', $hubUserId)->first();

            if ($holder !== null && ($user === null || $holder->id !== $user->id)) {
                throw new HubPartnerRefusal('hub_link_conflict', __('This Hub user is already linked to another HalalBizs account.'));
            }

            $created = false;

            if ($user === null) {
                $user = $this->createAccount($data, $email, $hubUserId);
                $created = true;
            } else {
                $this->assertUsable($user);

                if ($user->hub_user_id !== null && $user->hub_user_id !== $hubUserId) {
                    throw new HubPartnerRefusal('hub_link_conflict', __('This HalalBizs account is linked to another Hub user.'));
                }

                // Admins and sellers may link; the token below is buyer-only whatever the roles.
                $user->forceFill(['hub_user_id' => $hubUserId])->save();
            }

            return ['user' => $user, 'token' => $this->issueToken($user), 'created' => $created];
        });
    }

    private function createAccount(array $data, string $email, string $hubUserId): User
    {
        $user = User::create([
            'name' => $data['name'],
            'email' => $email,
            // Random and never shown: the account is reached through the Hub. password_set_at NULL
            // makes the bank form point to Forgot password, as for Google sign-ups.
            'password' => Str::random(64),
            'password_set_at' => null,
            'phone' => $data['phone'] ?? null,
            'privacy_consented_at' => now(),
            'privacy_notice_version' => config('app.privacy_notice_version'),
        ]);

        // The Hub verified this address (code mail) before it may call: no second verification mail.
        $user->forceFill([
            'email_verified_at' => Carbon::parse($data['email_verified_at']),
            'hub_user_id' => $hubUserId,
            'source' => self::SOURCE,
        ])->save();

        $user->assignRole('buyer');

        return $user;
    }

    private function assertUsable(User $user): void
    {
        if ($user->trashed()) {
            throw new HubPartnerRefusal('account_deleted', __('This HalalBizs account has been deleted.'));
        }

        if ($user->isSuspended()) {
            throw new HubPartnerRefusal('account_suspended', __('Your account has been suspended.'));
        }
    }

    private function issueToken(User $user): string
    {
        $user->tokens()->where('name', self::TOKEN_NAME)->delete();

        return $user->createToken(self::TOKEN_NAME, self::ABILITIES)->plainTextToken;
    }
}
