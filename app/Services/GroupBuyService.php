<?php

namespace App\Services;

use App\Enums\GroupBuyMemberStatus;
use App\Enums\GroupBuyStatus;
use App\Enums\GroupBuyTeamStatus;
use App\Exceptions\CheckoutException;
use App\Models\GroupBuy;
use App\Models\GroupBuyMember;
use App\Models\GroupBuyTeam;
use App\Models\SubOrder;
use App\Models\User;
use App\Notifications\GroupBuyUnlockedNotification;
use App\Settings\GeneralSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Group-buy / share-to-unlock (M2.6). Refund-free: joining a team is free, the
 * team unlocks when target_size members join, and the group price applies at
 * checkout only for members of an UNLOCKED, unexpired team. All headcount and
 * redemption mutations happen under a team/member lockForUpdate (Hard Rule 3).
 *
 * Group-buy locks, in order (HBA-U08-02 gate):
 * - checkout: variants → flash → group-buy (one join query: the buyer's member
 *   rows, then their teams, then their deals) → vouchers → wallet;
 * - joinTeam: team → deal; startTeam: deal → the new team (no one else can
 *   hold a row that does not exist yet);
 * - cancel (releaseSeat): order → sub-order → variant + flash (restock) →
 *   member rows; full refund: order → sub-order → member rows.
 * Team-before-deal matches checkout's plan. A different plan could still
 * meet join or start in a deadlock, so both retry like checkout does.
 */
class GroupBuyService
{
    /**
     * HB-G003: units one member may buy at the team price. No per-deal field
     * exists, so the team price covers one unit; checkout refuses more.
     */
    public const MAX_QTY_PER_MEMBER = 1;

    public function __construct(private GeneralSettings $generalSettings) {}

    public function enabled(): bool
    {
        return $this->generalSettings->purchasing_enabled
            && (bool) config('groupbuy.enabled', true);
    }

    /** The live deal for a variant, if any (PDP). */
    public function liveDealForVariant(int $variantId): ?GroupBuy
    {
        if (! $this->enabled()) {
            return null;
        }

        return GroupBuy::query()->live()->where('product_variant_id', $variantId)->latest('id')->first();
    }

    /** Start a new team for a deal and join the initiator. */
    public function startTeam(User $user, GroupBuy $deal): GroupBuyTeam
    {
        $this->ensurePurchasingEnabled();

        if (! $deal->isLive()) {
            throw new CheckoutException(__('This group-buy deal is not available right now.'));
        }

        return DB::transaction(function () use ($user, $deal) {
            $this->ensureSeatFreeLocked($user, $deal->id);

            $team = GroupBuyTeam::create([
                'group_buy_id' => $deal->id,
                'initiator_id' => $user->id,
                'code' => $this->uniqueCode(),
                'status' => GroupBuyTeamStatus::Forming,
                'expires_at' => now()->addHours(max(1, $deal->team_window_hours)),
            ]);

            $locked = GroupBuyTeam::whereKey($team->id)->lockForUpdate()->first();
            $this->addMemberLocked($locked, $user);

            return $locked->fresh();
        }, attempts: 3);
    }

    /** Join an existing forming team (idempotent for an existing member). */
    public function joinTeam(User $user, GroupBuyTeam $team): GroupBuyMember
    {
        $this->ensurePurchasingEnabled();

        return DB::transaction(function () use ($user, $team) {
            $locked = GroupBuyTeam::whereKey($team->id)->lockForUpdate()->first();

            if ($locked === null || ! $locked->isForming()) {
                throw new CheckoutException(__('This group can no longer be joined — start a new one.'));
            }

            $this->ensureSeatFreeLocked($user, $locked->group_buy_id, $locked->id);

            return $this->addMemberLocked($locked, $user);
        }, attempts: 3);
    }

    /**
     * Lock + return the buyer's redeemable group-buy memberships keyed by
     * variant_id (unlocked team, deal active, not yet purchased). Call inside
     * the checkout transaction.
     *
     * @param  array<int, int>  $variantIds
     * @return Collection<int, GroupBuyMember>
     */
    public function lockRedeemableFor(User $user, array $variantIds): Collection
    {
        return $this->redeemableFor($user, $variantIds, lock: true);
    }

    /**
     * The same memberships as lockRedeemableFor(), read without a lock — for
     * the checkout quote, which previews prices outside the transaction.
     *
     * @param  array<int, int>  $variantIds
     * @return Collection<int, GroupBuyMember>
     */
    public function redeemableFor(User $user, array $variantIds, bool $lock = false): Collection
    {
        if (! $this->enabled() || $variantIds === []) {
            return collect();
        }

        $members = $this->redeemableQuery($user, $variantIds)
            ->orderByDesc('group_buys.id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get();

        $members->load('team.groupBuy');

        // One membership per variant (the most recent deal wins).
        return $members->unique(fn (GroupBuyMember $m) => $m->team->groupBuy->product_variant_id)
            ->keyBy(fn (GroupBuyMember $m) => $m->team->groupBuy->product_variant_id);
    }

    /** Whether any selected cart variant has a currently redeemable membership. */
    public function hasRedeemableFor(User $user, array $variantIds): bool
    {
        return $this->enabled()
            && $variantIds !== []
            && $this->redeemableQuery($user, $variantIds)->exists();
    }

    /** @param  array<int, int>  $variantIds
     * @return Builder<GroupBuyMember>
     */
    private function redeemableQuery(User $user, array $variantIds): Builder
    {
        return GroupBuyMember::query()
            ->select('group_buy_members.*')
            ->join('group_buy_teams', 'group_buy_teams.id', '=', 'group_buy_members.group_buy_team_id')
            ->join('group_buys', 'group_buys.id', '=', 'group_buy_teams.group_buy_id')
            ->where('group_buy_members.user_id', $user->id)
            ->where('group_buy_members.status', GroupBuyMemberStatus::Joined)
            ->where('group_buy_teams.status', GroupBuyTeamStatus::Unlocked)
            ->where('group_buys.status', GroupBuyStatus::Active)
            // AL-M3: mirror GroupBuy::scopeLive() — Active alone doesn't mean
            // the campaign window is still open, and nothing flips the status
            // column when a deal's ends_at passes (group-buy:expire only
            // expires TEAMS). Without this, an already-unlocked team member
            // could keep checking out at group_price_sen forever after the
            // deal closes.
            ->where('group_buys.starts_at', '<=', now())
            ->where('group_buys.ends_at', '>=', now())
            ->whereIn('group_buys.product_variant_id', $variantIds)
            // HBA-U08-02: one team-price purchase per buyer per deal, even if
            // older data left them a second unlocked seat on it.
            ->whereNotExists(fn ($query) => $query->selectRaw('1')
                ->from('group_buy_members as bought')
                ->join('group_buy_teams as bought_teams', 'bought_teams.id', '=', 'bought.group_buy_team_id')
                ->whereColumn('bought_teams.group_buy_id', 'group_buys.id')
                ->where('bought.user_id', $user->id)
                ->where('bought.status', GroupBuyMemberStatus::Purchased));
    }

    /** Mark a (locked) membership purchased, linking the sub-order. */
    public function markPurchased(GroupBuyMember $member, SubOrder $subOrder): void
    {
        $member->forceFill([
            'status' => GroupBuyMemberStatus::Purchased,
            'sub_order_id' => $subOrder->id,
        ])->save();
    }

    /**
     * HB-G003: give back the seat a cancelled or fully refunded sub-order used,
     * so the member can buy at the team price again. Only the membership is
     * restored: the team keeps its status (an unlocked team stays unlocked, it
     * is never reopened to forming) and a closed deal still refuses the price
     * at checkout. Idempotent: the row is matched by this sub-order, so a
     * replay finds nothing. Caller holds the order and sub-order locks.
     */
    public function releaseSeat(SubOrder $subOrder): void
    {
        GroupBuyMember::where('sub_order_id', $subOrder->id)
            ->where('status', GroupBuyMemberStatus::Purchased)
            ->lockForUpdate()
            ->get()
            ->each(fn (GroupBuyMember $member) => $member->forceFill([
                'status' => GroupBuyMemberStatus::Joined,
                'sub_order_id' => null,
            ])->save());
    }

    /** Expire forming teams whose window has closed (scheduled). */
    public function expireDueTeams(): int
    {
        return GroupBuyTeam::where('status', GroupBuyTeamStatus::Forming)
            ->where('expires_at', '<=', now())
            ->update(['status' => GroupBuyTeamStatus::Expired]);
    }

    /**
     * HBA-U08-02: only a verified account takes a seat, and one person holds
     * at most one seat per deal: refused while they are in a forming
     * (unexpired) or unlocked team on it, or bought on it. A team that expired
     * unfilled does not count, so they may try again. The deal row lock
     * serialises two tabs joining two teams of one deal (see the class
     * comment for the lock order).
     */
    private function ensureSeatFreeLocked(User $user, int $dealId, ?int $joiningTeamId = null): void
    {
        if (! $user->hasVerifiedEmail()) {
            throw new CheckoutException(__('Verify your email address to start or join a group buy.'));
        }

        GroupBuy::whereKey($dealId)->lockForUpdate()->first();

        $taken = GroupBuyMember::query()
            ->join('group_buy_teams', 'group_buy_teams.id', '=', 'group_buy_members.group_buy_team_id')
            ->where('group_buy_teams.group_buy_id', $dealId)
            ->where('group_buy_members.user_id', $user->id)
            ->when($joiningTeamId !== null, fn ($query) => $query->where('group_buy_teams.id', '!=', $joiningTeamId))
            ->where(fn ($query) => $query
                ->where('group_buy_members.status', GroupBuyMemberStatus::Purchased)
                ->orWhere('group_buy_teams.status', GroupBuyTeamStatus::Unlocked)
                ->orWhere(fn ($query) => $query
                    ->where('group_buy_teams.status', GroupBuyTeamStatus::Forming)
                    ->where('group_buy_teams.expires_at', '>', now())))
            ->exists();

        if ($taken) {
            throw new CheckoutException(__('You are already in a group for this deal, or have bought at its group price.'));
        }
    }

    /** @param  GroupBuyTeam  $team  MUST be locked by the caller */
    private function addMemberLocked(GroupBuyTeam $team, User $user): GroupBuyMember
    {
        $existing = $team->members()->where('user_id', $user->id)->first();

        if ($existing !== null) {
            return $existing; // idempotent
        }

        $member = $team->members()->create([
            'user_id' => $user->id,
            'status' => GroupBuyMemberStatus::Joined,
        ]);

        if ($team->members()->count() >= $team->groupBuy->target_size) {
            $team->forceFill([
                'status' => GroupBuyTeamStatus::Unlocked,
                'completed_at' => now(),
            ])->save();

            $this->notifyUnlocked($team);
        }

        return $member;
    }

    /** Tell every joined member their team is unlocked and ready to check out. */
    private function notifyUnlocked(GroupBuyTeam $team): void
    {
        $productName = $team->groupBuy->product?->getTranslation('name', 'en') ?? __('your item');

        foreach ($team->members()->with('user')->get() as $member) {
            $member->user?->notify(new GroupBuyUnlockedNotification($team->code, $productName));
        }
    }

    private function uniqueCode(): string
    {
        do {
            $code = strtoupper(Str::random(8));
        } while (GroupBuyTeam::where('code', $code)->exists());

        return $code;
    }

    private function ensurePurchasingEnabled(): void
    {
        if (! $this->generalSettings->purchasing_enabled) {
            throw new CheckoutException(__('This marketplace is currently in listing-only mode. Purchasing is unavailable.'));
        }
    }
}
