<?php

namespace App\Services\Payment;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Geidea hosted checkout: https://docs.geidea.net/docs/geidea-checkout-v2 */
class Geidea
{
    public static function configured(): bool
    {
        return config('services.geidea.public_key') && config('services.geidea.api_password');
    }

    /** Opens a payment and returns the address of its page. */
    public function checkoutUrl(string $reference, float $amount, string $currency, string $language, string $callbackUrl, string $returnUrl): string
    {
        $timestamp = now()->utc()->format('n/j/Y g:i:s A');
        $total = number_format($amount, 2, '.', '');
        $signed = config('services.geidea.public_key').$total.$currency.$reference.$timestamp;

        $response = $this->client()->post('/payment-intent/api/v2/direct/session', [
            'amount' => (float) $total,
            'currency' => $currency,
            'timestamp' => $timestamp,
            'merchantReferenceId' => $reference,
            'signature' => base64_encode(hash_hmac('sha256', $signed, config('services.geidea.api_password'), true)),
            'paymentOperation' => 'Pay',
            'language' => $language === 'ar' ? 'ar' : 'en',
            'callbackUrl' => $callbackUrl,
            'returnUrl' => $returnUrl,
        ]);
        $session = $response->json('session.id');
        if (! $response->successful() || ! $session) {
            throw new RuntimeException("Geidea refused the session with status {$response->status()}: ".
                ($response->json('detailedResponseMessage') ?? $response->json('responseMessage') ?? $response->json('title') ?? 'no reason'));
        }

        return config('services.geidea.checkout_url').'?'.$session;
    }

    /** The paid order of this reference, as Geidea itself reports it. */
    public function paidOrder(string $reference, float $amount, string $currency): ?array
    {
        $response = $this->client()->get('/pgw/api/v1/direct/order', ['MerchantReferenceId' => $reference]);
        if ($response->status() === 404) {
            return null;
        }
        $body = $response->throw()->json();
        $orders = $body['orders'] ?? (isset($body['order']) ? [$body['order']] : []);

        return collect($orders)->first(fn ($order) => ($order['status'] ?? null) === 'Success'
            && ($order['detailedStatus'] ?? null) === 'Paid'
            && ($order['merchantReferenceId'] ?? null) === $reference
            && ($order['currency'] ?? null) === $currency
            && abs((float) ($order['amount'] ?? 0) - $amount) < 0.005);
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl(rtrim(config('services.geidea.base_url'), '/'))
            ->withBasicAuth(config('services.geidea.public_key'), config('services.geidea.api_password'))
            ->acceptJson()->timeout(20);
    }
}
