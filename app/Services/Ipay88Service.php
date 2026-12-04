<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Payment;
use App\Services\Payments\PaymentGateway;
use App\Settings\Ipay88Settings;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * iPay88 MY (hosted page) integration per technical doc family v1.6.x.
 * NOTE (docs/06 §D): verify field names, SignatureType, and PaymentId
 * channel codes against the latest PDF during merchant onboarding —
 * record the doc version here when confirmed.
 *
 * Signatures use the amount with separators stripped — which is exactly
 * our integer sen as a string (RM12.50 → "1250").
 */
class Ipay88Service implements PaymentGateway
{
    public function __construct(private Ipay88Settings $settings) {}

    public function name(): string
    {
        return 'ipay88';
    }

    /**
     * The buyer rail is available only with a complete credential pair, or
     * when the explicitly opted-in simulator is active. A merchant code on
     * its own must never expose a checkout path that cannot sign requests.
     */
    public function isEnabled(): bool
    {
        return $this->hasCredentials() || $this->isMock();
    }

    public function hasCredentials(): bool
    {
        return filled($this->settings->merchant_code)
            && filled($this->settings->merchant_key);
    }

    /**
     * No merchant code configured → run the built-in payment SIMULATOR instead
     * of hitting the real gateway, so a preview can complete online-payment
     * checkouts end-to-end.
     *
     * The simulator is a FREE-settlement path, so it is fail-closed: only local
     * dev enables it implicitly; every other environment must opt in explicitly
     * via IPAY88_ALLOW_MOCK. This prevents a real production boot with an
     * unconfigured merchant code from marking orders paid with no gateway.
     * Production MUST set a merchant code (isMock() is false then regardless).
     *
     * M-4, and the audit's own fix is NOT applied here on purpose. It proposed
     * `&& ! app()->isProduction()`. Grepping the readers first shows what that
     * costs: isMock() gates the entire simulator (Ipay88Controller:46,68 and
     * ConfirmIpay88PaymentJob:55), and the PREVIEW declares APP_ENV=production
     * while deliberately running on the simulator — so that one clause 404s
     * checkout on the only deployed environment we have.
     *
     * The residual risk it was aimed at needs TWO mistakes at once: setting
     * IPAY88_ALLOW_MOCK in real production AND blanking the merchant code. So
     * this makes that state loud instead of silent, which costs nothing.
     */
    public function isMock(): bool
    {
        $mock = blank($this->settings->merchant_code)
            && blank($this->settings->merchant_key)
            && (app()->environment('local') || (bool) config('services.ipay88.allow_mock'));

        if ($mock && app()->isProduction()) {
            Log::warning('iPay88 SIMULATOR is active in a production-flagged environment — orders settle with no gateway. Set a merchant code, or clear IPAY88_ALLOW_MOCK.');
        }

        return $mock;
    }

    public function entryUrl(): string
    {
        return $this->settings->sandbox
            ? 'https://sandbox.ipay88.com.my/epayment/entry.asp'
            : 'https://payment.ipay88.com.my/ePayment/entry.asp';
    }

    public function requeryUrl(): string
    {
        return $this->settings->sandbox
            ? 'https://sandbox.ipay88.com.my/epayment/enquiry.asp'
            : 'https://payment.ipay88.com.my/ePayment/enquiry.asp';
    }

    /** sha256(MerchantKey . MerchantCode . RefNo . AmountNoSeparators . Currency) */
    public function requestSignature(string $refNo, int $amountSen, string $currency = 'MYR'): string
    {
        return hash('sha256', $this->settings->merchant_key.$this->settings->merchant_code.$refNo.$amountSen.$currency);
    }

    /** sha256(MerchantKey . MerchantCode . PaymentId . RefNo . AmountNoSeparators . Currency . Status) */
    public function responseSignature(string $paymentId, string $refNo, int $amountSen, string $currency, string $status): string
    {
        return hash('sha256', $this->settings->merchant_key.$this->settings->merchant_code.$paymentId.$refNo.$amountSen.$currency.$status);
    }

    public function verifyResponseSignature(array $payload): bool
    {
        $amountSen = self::amountToSen($payload['Amount'] ?? '0');

        $expected = $this->responseSignature(
            (string) ($payload['PaymentId'] ?? ''),
            (string) ($payload['RefNo'] ?? ''),
            $amountSen,
            (string) ($payload['Currency'] ?? 'MYR'),
            (string) ($payload['Status'] ?? ''),
        );

        return hash_equals($expected, (string) ($payload['Signature'] ?? ''));
    }

    /**
     * PAY-03: does a gateway post carry exactly our payment's amount and
     * currency? A valid signature only proves iPay88 signed WHAT it posted —
     * never settle a payment for a different amount or currency than we asked.
     * Compared in sen: "1,234.50" → 123450.
     */
    public function payloadMatchesPayment(array $payload, Payment $payment): bool
    {
        return self::amountToSen((string) ($payload['Amount'] ?? '')) === (int) $payment->amount_sen
            && strtoupper(trim((string) ($payload['Currency'] ?? ''))) === strtoupper((string) $payment->currency);
    }

    /**
     * POST fields for the auto-submitting bridge form (docs/06 §D1).
     */
    public function entryFields(Order $order, Payment $payment, ?string $responseUrl = null): array
    {
        $user = $order->user;

        return [
            'MerchantCode' => $this->settings->merchant_code,
            'PaymentId' => '', // buyer picks the channel on the hosted page
            'RefNo' => $payment->ref_no,
            'Amount' => self::formatAmount($payment->amount_sen),
            'Currency' => 'MYR',
            'ProdDesc' => __('HalalBizs order :no', ['no' => $order->order_no]),
            'UserName' => $user->name,
            'UserEmail' => $user->email,
            'UserContact' => $user->phone ?? ($order->shipping_address['phone'] ?? ''),
            'Remark' => $order->order_no,
            'Lang' => 'UTF-8',
            'SignatureType' => 'SHA256',
            'Signature' => $this->requestSignature($payment->ref_no, $payment->amount_sen),
            'ResponseURL' => $responseUrl ?? route('payments.ipay88.response'),
            'BackendURL' => route('payments.ipay88.backend'),
        ];
    }

    /**
     * Requery — the final source of truth before marking paid (§D4).
     * Body "00" = success.
     *
     * HB-PAY2: a non-2xx answer or a timeout THROWS (RequestException /
     * ConnectionException). It says nothing about whether the buyer paid, so
     * it must never come back as a "not paid" body that a caller would act on.
     */
    public function requery(string $refNo, int $amountSen): string
    {
        // M3: fail fast rather than hang a queue worker on a stalled gateway.
        $response = Http::asForm()->timeout(10)->post($this->requeryUrl(), [
            'MerchantCode' => $this->settings->merchant_code,
            'RefNo' => $refNo,
            'Amount' => self::formatAmount($amountSen),
        ])->throw();

        return trim($response->body());
    }

    /**
     * Best-effort automated refund. iPay88 hosted-page refunds are normally
     * issued in the merchant portal; an API refund endpoint exists only on some
     * merchant contracts. When one is configured we call it; otherwise we
     * return false and the recorded portal reference is the source of truth
     * (RefundService keeps the manual record either way). Never throws.
     */
    public function refund(Payment $payment, int $amountSen, ?string $reference = null): bool
    {
        $refundUrl = config('services.ipay88.refund_url');

        if (empty($refundUrl)) {
            Log::info('iPay88 refund requested with no API endpoint — recorded for manual portal refund.', [
                'ref_no' => $payment->ref_no,
                'amount_sen' => $amountSen,
                'reference' => $reference,
            ]);

            return false;
        }

        try {
            // HB-G197: same limit as requery(); a timeout lands in the catch
            // below as a failed refund (manual portal record stays the truth).
            $response = Http::asForm()->timeout(10)->post($refundUrl, [
                'MerchantCode' => $this->settings->merchant_code,
                'RefNo' => $payment->ref_no,
                'Amount' => self::formatAmount($amountSen),
                'Signature' => $this->requestSignature($payment->ref_no, $amountSen),
            ]);

            return $response->successful();
        } catch (\Throwable $e) {
            Log::error('iPay88 refund API call failed.', ['ref_no' => $payment->ref_no, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /** 125000 sen → "1250.00" (2dp, no thousand separators). */
    public static function formatAmount(int $sen): string
    {
        return sprintf('%d.%02d', intdiv($sen, 100), $sen % 100);
    }

    /** "1250.00" / "1,250.00" → 125000 sen. Integer math only. */
    public static function amountToSen(string $amount): int
    {
        $clean = str_replace(',', '', trim($amount));
        [$units, $minor] = array_pad(explode('.', $clean, 2), 2, '0');

        $units = (int) $units;
        $minor = (int) str_pad(substr($minor, 0, 2), 2, '0');

        return $units * 100 + $minor;
    }
}
