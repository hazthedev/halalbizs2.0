<?php

namespace App\Console\Commands;

use App\Enums\ActorType;
use App\Enums\SubOrderStatus;
use App\Exceptions\InvalidTransitionException;
use App\Models\SubOrder;
use App\Services\SubOrderStatusService;
use Illuminate\Console\Command;

/**
 * docs/06 §E — hourly. Delivered + auto_complete window passed and no
 * open return → completed (starts the payout clock; ledger hook in M8).
 */
class AutoCompleteDeliveredOrders extends Command
{
    protected $signature = 'orders:auto-complete';

    protected $description = 'Complete delivered sub-orders whose confirmation window has passed';

    public function handle(SubOrderStatusService $statusService): int
    {
        SubOrder::where('status', SubOrderStatus::Delivered)
            ->whereNotNull('auto_complete_at')
            ->where('auto_complete_at', '<=', now())
            // eachById, not each: each() pages by OFFSET, and every row this
            // completes leaves the result set, so a run over 1000 rows skipped some.
            ->eachById(function (SubOrder $subOrder) use ($statusService) {
                try {
                    $statusService->transition($subOrder, SubOrderStatus::Completed, ActorType::System, null, __('Auto-completed after the confirmation window'), onlyFrom: [SubOrderStatus::Delivered]);
                } catch (InvalidTransitionException) {
                    // HBT-05: a return was filed after the batch read. The return decides.
                    return;
                }

                $this->info("Completed {$subOrder->sub_order_no}.");
            });

        return self::SUCCESS;
    }
}
