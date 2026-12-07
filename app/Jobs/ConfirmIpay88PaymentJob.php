<?php

namespace App\Jobs;

use App\Enums\ActorType;
use App\Enums\GatewayPaymentStatus;
use App\Enums\PaymentStatus;
use App\Enums\SubOrderStatus;
use App\Events\OrderPaid;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Ipay88Service;
use App\Services\RefundService;
use App\Services\SubOrderStatusService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Fulfils an iPay88 payment ONLY after a successful requery (hard rule 4).
 */
class ConfirmIpay88PaymentJob implements ShouldQueue
{
    use Queueable;

    /**
     * M3: iPay88 retries the BackendURL callback, and a transient requery
     * network error must recover on its own rather than strand the payment
     * in Pending awaiting manual review. failed() logs loudly once every
     * attempt is exhausted.
     */
    public int $tries = 5;

    public function backoff(): array
    {
        return [10, 30, 120, 600];
    }

    public function __construct(
        public Payment $payment,
        public array $callbackPayload = [],
    ) {
        $this->onQueue('payments');
    }

    public function handle(Ipay88Service $ipay88, SubOrderStatusService $statusService): void
    {
        // The requery HTTP round-trip happens OUTSIDE the row lock below —
        // holding a row lock across a network call would stall any concurrent
        // callback for the whole request timeout instead of just no-op'ing.
        $refNo = $this->payment->ref_no;
        $amountSen = $this->payment->amount_sen;

        // Mock/simulator mode (no merchant code configured): skip the real
        // requery and treat as settled, so preview checkouts can complete.
        // HB-PAY2: an unreachable gateway (timeout, non-2xx) is "unknown",
        // never "not paid". Release for a later try on the backoff schedule
        // instead of throwing: callers that run this inline (BackendURL on a
        // sync queue, expiry, admin Requery) must not fail, and the payment
        // stays Pending so expiry holds the order until iPay88 answers.
        try {
            $requeryResult = $ipay88->isMock()
                ? '00'
                : $ipay88->requery($refNo, $amountSen);
        } catch (ConnectionException|RequestException $e) {
            Log::warning('iPay88 requery unreachable — payment status unknown, will retry.', [
                'payment_id' => $this->payment->id,
                'ref_no' => $refNo,
                'attempt' => $this->attempts(),
                'error' => $e->getMessage(),
            ]);
            $this->release($this->backoff()[$this->attempts() - 1] ?? 600);

            return;
        }

        // M2: re-check status AND apply the outcome inside one locked
        // transaction. iPay88 retries the BackendURL callback, so two
        // near-simultaneous callbacks can each have passed the pre-requery
        // check before either commits — the lock + re-read here makes the
        // second one a clean no-op instead of a duplicate fulfilment.
        $order = DB::transaction(function () use ($requeryResult, $statusService) {
            // Match expiry's order-before-payment lock order.
            $order = Order::whereKey($this->payment->order_id)->lockForUpdate()->firstOrFail();
            $payment = Payment::whereKey($this->payment->id)->lockForUpdate()->first();

            if ($payment->status === GatewayPaymentStatus::Success) {
                return null; // idempotent — already confirmed by a concurrent callback
            }

            if ($requeryResult !== '00') {
                $payment->update(['requery_result' => $requeryResult]);
                Log::error('iPay88 requery mismatch — payment left pending for admin review.', [
                    'payment_id' => $payment->id,
                    'ref_no' => $payment->ref_no,
                    'requery_result' => $requeryResult,
                ]);

                return null;
            }

            $settled = [
                'status' => GatewayPaymentStatus::Success,
                'requery_result' => '00',
                // PaymentId is the chosen channel (FPX bank / wallet / card code).
                'channel' => $this->callbackPayload['PaymentId'] ?? $payment->channel,
                'ipay88_payment_id' => $this->callbackPayload['PaymentId'] ?? $payment->ipay88_payment_id,
                'ipay88_trans_id' => $this->callbackPayload['TransId'] ?? $payment->ipay88_trans_id,
                'ipay88_auth_code' => $this->callbackPayload['AuthCode'] ?? $payment->ipay88_auth_code,
                'response_payload' => $this->callbackPayload ?: $payment->response_payload,
                'paid_at' => now(),
            ];

            // HB-PAY2 (HBA-Z21-01/-02/-03): another attempt already settled
            // this order (Paid, or Paid and since refunded). This money is a
            // second charge. Record it, leave the order exactly as it is (no
            // status, paid_at or OrderPaid), and flag the row "Needs portal
            // refund" for a human. Nothing is refunded automatically.
            // HB-PAY3 (HBT-03): an order the buyer cancelled before paying
            // (Cancelled, a gateway tab left open) lands here too. Expired
            // orders keep the late-funds path below (refund recorded per
            // cancelled sub-order).
            if (! in_array($order->payment_status, [PaymentStatus::Pending, PaymentStatus::Expired], true)) {
                $payment->update([...$settled, 'gateway_refund_ok' => false]);
                Log::error('iPay88 payment settled on an order that is no longer awaiting payment — order left unchanged, refund owed in the iPay88 portal.', [
                    'payment_id' => $payment->id,
                    'ref_no' => $payment->ref_no,
                    'order_id' => $order->id,
                    'order_payment_status' => $order->payment_status->value,
                    'amount_sen' => $payment->amount_sen,
                ]);

                return null;
            }

            $payment->update($settled);

            $order->update([
                'payment_status' => PaymentStatus::Paid,
                'paid_at' => now(),
                'expires_at' => null,
            ]);

            foreach ($order->subOrders as $subOrder) {
                if ($subOrder->status === SubOrderStatus::PendingPayment) {
                    $statusService->transition($subOrder, SubOrderStatus::Confirmed, ActorType::System);
                } elseif ($subOrder->status === SubOrderStatus::Cancelled) {
                    // Late funds owe a manual refund; cancellation/restocking stand.
                    app(RefundService::class)->refund(
                        $subOrder,
                        (int) $subOrder->total_sen,
                        ActorType::System,
                        null,
                        markRefunded: false,
                        attemptGatewayRefund: false,
                    );
                }
            }

            return $order->subOrders()->where('status', '!=', SubOrderStatus::Cancelled)->exists()
                ? $order : null;
        });

        // After commit: trigger e-invoicing (and any other post-payment
        // work) only for the callback that actually performed the fulfilment.
        if ($order !== null) {
            OrderPaid::dispatch($order->fresh());
        }
    }

    /** M3: every retry is exhausted — the buyer paid, but this needs a human now. */
    public function failed(?\Throwable $exception): void
    {
        Log::error('ConfirmIpay88PaymentJob permanently failed after all retries — payment needs manual admin review.', [
            'payment_id' => $this->payment->id,
            'ref_no' => $this->payment->ref_no,
            'error' => $exception?->getMessage(),
        ]);
    }
}
