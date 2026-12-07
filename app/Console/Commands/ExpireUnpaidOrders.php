<?php

namespace App\Console\Commands;

use App\Enums\ActorType;
use App\Enums\GatewayPaymentStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SubOrderStatus;
use App\Jobs\ConfirmIpay88PaymentJob;
use App\Models\Order;
use App\Notifications\OrderExpiredNotification;
use App\Services\Ipay88Service;
use App\Services\OrderService;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * docs/06 §D5 — runs every minute. A final requery can rescue a late
 * payment; otherwise the order expires and stock is released.
 */
class ExpireUnpaidOrders extends Command
{
    protected $signature = 'orders:expire-unpaid';

    protected $description = 'Expire unpaid iPay88 orders past their window (with a requery rescue)';

    public function handle(Ipay88Service $ipay88, OrderService $orderService): int
    {
        // HB-PAY3 (HBT-03): a cancelled-before-payment order whose gateway
        // attempt is still open gets the same final requery: a buyer who paid
        // in a tab left open, with the callback lost, is flagged for a portal
        // refund (ConfirmIpay88PaymentJob). Otherwise only the attempt closes.
        $expired = Order::where('payment_method', PaymentMethod::Ipay88)
            ->where(fn ($q) => $q->where('payment_status', PaymentStatus::Pending)
                ->orWhere(fn ($q) => $q->where('payment_status', PaymentStatus::Cancelled)
                    ->whereHas('payments', fn ($p) => $p->where('status', GatewayPaymentStatus::Pending))))
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->with(['payments', 'subOrders'])
            ->get();

        // HB-G006: the simulator has no gateway to ask — a simulated payment
        // settles through mockConfirm, never late — so skip the requery and
        // just expire. Same switch ConfirmIpay88PaymentJob uses. Only asked
        // when something expired: isMock() logs a warning on production, and
        // this runs every minute.
        $mock = $expired->isNotEmpty() && $ipay88->isMock();

        foreach ($expired as $order) {
            $payment = $order->payments->where('status', GatewayPaymentStatus::Pending)->sortByDesc('id')->first();

            // HB-PAY2 (HBA-U13-01, HBA-U01-03): a requery that times out or
            // answers non-2xx does not say "not paid". Hold this order (no
            // cancel, no restock) and move on; the next run asks again.
            try {
                $paidAtGateway = $payment !== null && ! $mock
                    && $ipay88->requery($payment->ref_no, $payment->amount_sen) === '00';
            } catch (ConnectionException|RequestException $e) {
                Log::warning('iPay88 requery unreachable at expiry — order held, not expired.', [
                    'order_no' => $order->order_no,
                    'ref_no' => $payment->ref_no,
                    'error' => $e->getMessage(),
                ]);
                $this->warn("Held {$order->order_no} — iPay88 could not be reached to confirm payment.");

                continue;
            }

            // Rescue: one final requery before cancelling.
            if ($paidAtGateway) {
                ConfirmIpay88PaymentJob::dispatchSync($payment);
                $this->info("Rescued late payment for {$order->order_no}.");

                continue;
            }

            // M-10: the terminal write used to happen here against the row as
            // it was loaded BEFORE the requery — a blocking call of up to 10s.
            // A gateway callback landing in that window was simply overwritten,
            // so a paid order could be expired and restocked. Re-read under a
            // lock and re-assert, inside a transaction.
            $settled = DB::transaction(function () use ($order, $payment, $orderService) {
                $fresh = Order::whereKey($order->id)->lockForUpdate()->first();
                $payment?->refresh();

                if ($fresh->payment_status === PaymentStatus::Cancelled) {
                    // Already cancelled and released: close the open attempt only.
                    if ($payment?->status === GatewayPaymentStatus::Pending) {
                        $payment->update(['status' => GatewayPaymentStatus::Expired]);
                    }

                    return null;
                }

                if ($fresh->payment_status !== PaymentStatus::Pending) {
                    return false; // paid, or already expired by an overlapping run
                }

                if ($payment !== null && $payment->status !== GatewayPaymentStatus::Pending) {
                    return false;
                }

                $payment?->update(['status' => GatewayPaymentStatus::Expired]);
                $fresh->update(['payment_status' => PaymentStatus::Expired]);

                foreach ($fresh->subOrders as $subOrder) {
                    if ($subOrder->status === SubOrderStatus::PendingPayment) {
                        $orderService->cancel($subOrder, ActorType::System, null, __('Payment window closed'));
                    }
                }

                return true;
            });

            if ($settled === null) {
                $this->info("Closed the open payment attempt of cancelled {$order->order_no}.");

                continue;
            }

            if (! $settled) {
                $this->info("Skipped {$order->order_no} — it settled during the requery.");

                continue;
            }

            $order->user?->notify(new OrderExpiredNotification($order));
            $this->info("Expired {$order->order_no} and restocked items.");
        }

        return self::SUCCESS;
    }
}
