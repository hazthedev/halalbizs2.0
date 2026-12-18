<?php

namespace App\Livewire\Admin\Sellers;

use App\Enums\ProductStatus;
use App\Enums\StoreStatus;
use App\Enums\SubOrderStatus;
use App\Exceptions\CheckoutException;
use App\Livewire\Admin\Sellers\Concerns\ReviewsDocuments;
use App\Models\Store;
use App\Notifications\StoreReinstated;
use App\Notifications\StoreSuspended;
use App\Services\LedgerService;
use App\Support\RinggitInput;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Store detail (docs/08 §B) — stats, suspend/reinstate with reason,
 * per-store commission override, document re-verification, storefront link.
 * Status and commission changes are activity-logged via Store's LogsActivity.
 * The page is sellers.manage; commission and settlement also need
 * finance.manage (HB-DEC-1204a ruling 7).
 */
#[Layout('layouts.admin')]
class StoreDetail extends Component
{
    use ReviewsDocuments;

    public Store $store;

    public string $suspendReason = '';

    /** Percent, 0–100, nullable — null inherits the category/global rate. */
    public ?string $commissionRate = null;

    public string $settleAmount = '';

    public string $settleReference = '';

    public string $settleNote = '';

    public function mount(Store $store): void
    {
        $this->store = $store;
        $this->commissionRate = $store->commission_rate;
    }

    public function suspend(): void
    {
        $this->validate([
            'suspendReason' => ['required', 'string', 'min:5', 'max:1000'],
        ], [
            'suspendReason.required' => __('Give a reason — it is emailed to the owner and kept on record.'),
            'suspendReason.min' => __('Give a reason — it is emailed to the owner and kept on record.'),
        ]);

        $this->store->forceFill([
            'status' => StoreStatus::Suspended,
            'rejection_reason' => $this->suspendReason,
        ])->save();

        $this->store->user?->notify(new StoreSuspended($this->store, $this->suspendReason));

        $this->suspendReason = '';
        $this->dispatch('toast', message: __('Store suspended — the owner has been notified.'));
    }

    public function reinstate(): void
    {
        // HBT-15: re-read under a row lock, so a stale tab or a forged call cannot approve a store.
        $refusal = DB::transaction(function (): ?string {
            $store = Store::query()->lockForUpdate()->findOrFail($this->store->id);

            if ($store->status !== StoreStatus::Suspended) {
                return __('Only a suspended store can be reinstated.');
            }

            if ($store->user()->doesntExist()) { // HB-DEL3: the owner deleted the account (soft-deleted user)
                return __('The owner deleted their account — this store cannot be reinstated.');
            }

            // Once approved = approved_at is set (every approval path stamps it). A never-approved
            // store goes back to Rejected if the activity log says it was Rejected, else to Pending.
            $before = $store->activitiesAsSubject()->where('attribute_changes->attributes->status', StoreStatus::Suspended->value)
                ->latest('id')->first()?->attribute_changes;
            $status = $store->approved_at !== null ? StoreStatus::Approved
                : (data_get($before, 'old.status') === StoreStatus::Rejected->value ? StoreStatus::Rejected : StoreStatus::Pending);

            $store->forceFill(['status' => $status, 'rejection_reason' => null])->save();
            $this->store = $store;

            return null;
        });

        if ($refusal !== null) {
            $this->dispatch('toast', message: $refusal, type: 'error');

            return;
        }

        if (! $this->store->isApproved()) {
            $this->dispatch('toast', message: __('This store was never approved — it is back to :status, not live.', ['status' => $this->store->status->label()]));

            return;
        }

        $this->store->user->notify(new StoreReinstated($this->store));
        $this->dispatch('toast', message: __('Store reinstated — it is live again.'));
    }

    public function saveCommission(): void
    {
        $this->authorize('finance.manage');

        $this->validate([
            'commissionRate' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ], [
            'commissionRate.numeric' => __('Enter the rate as a percentage between 0 and 100.'),
            'commissionRate.min' => __('Enter the rate as a percentage between 0 and 100.'),
            'commissionRate.max' => __('Enter the rate as a percentage between 0 and 100.'),
        ]);

        $rate = $this->commissionRate !== null && trim($this->commissionRate) !== ''
            ? $this->commissionRate
            : null;

        $this->store->forceFill(['commission_rate' => $rate])->save();
        $this->commissionRate = $this->store->commission_rate;

        $this->dispatch('toast', message: $rate === null
            ? __('Override cleared — the store inherits the category/global rate.')
            : __('Commission override saved'));
    }

    /** "Seller paid us": admin records a bank transfer against COD commission owed. */
    public function recordSettlement(LedgerService $ledger): void
    {
        $this->authorize('finance.manage');

        $this->validate([
            'settleAmount' => ['required', 'string'],
            'settleReference' => ['required', 'string', 'max:100'],
            // ref + note share the 255-char ledger description (HBA-U04-05)
            'settleNote' => ['nullable', 'string', 'max:120'],
        ]);

        $amountSen = RinggitInput::toSen($this->settleAmount);

        if ($amountSen === null || $amountSen <= 0) {
            $this->addError('settleAmount', __('Enter an amount above zero.'));

            return;
        }

        try {
            $ledger->recordSettlement($this->store, $amountSen, $this->settleReference, $this->settleNote ?: null, auth()->user());
        } catch (CheckoutException $e) {
            $this->addError('settleAmount', $e->getMessage());

            return;
        }

        $this->reset('settleAmount', 'settleReference', 'settleNote');
        $this->dispatch('toast', message: __('Settlement recorded.'));
    }

    protected function reviewableDocuments(): HasMany
    {
        return $this->store->documents();
    }

    public function render()
    {
        $this->store->loadMissing(['user', 'documents.media', 'media']);

        return view('livewire.admin.sellers.store-detail', [
            'liveProductsCount' => $this->store->products()->where('status', ProductStatus::Live)->count(),
            'subOrdersCount' => $this->store->subOrders()->count(),
            'owedSen' => app(LedgerService::class)->owedSen($this->store),
            'gmvSen' => (int) $this->store->subOrders()->where('status', SubOrderStatus::Completed)->sum('total_sen'),
        ])->title($this->store->name);
    }
}
