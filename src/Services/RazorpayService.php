<?php
namespace App\Services;

use Razorpay\Api\Api;
use Razorpay\Api\Errors\SignatureVerificationError;

/**
 * Thin wrapper around the Razorpay PHP SDK — creates the order Razorpay's
 * Checkout widget needs, and verifies the payment signature it hands back
 * afterwards (the only way to trust that a payment actually happened and
 * wasn't just a client forging a success callback).
 */
class RazorpayService
{
    private Api $api;

    public function __construct()
    {
        $keyId = $_ENV['RAZORPAY_KEY_ID'] ?? '';
        $keySecret = $_ENV['RAZORPAY_KEY_SECRET'] ?? '';
        if (!$keyId || !$keySecret) {
            throw new \RuntimeException('Razorpay keys are not configured.');
        }
        $this->api = new Api($keyId, $keySecret);
    }

    /** Creates a Razorpay order for the given amount (in rupees) and returns its id. */
    public function createOrder(float $amountRupees, string $receipt): array
    {
        $order = $this->api->order->create([
            'amount' => (int) round($amountRupees * 100), // Razorpay wants paise
            'currency' => 'INR',
            'receipt' => $receipt,
        ]);
        return ['id' => $order['id'], 'amount' => $order['amount']];
    }

    /** Throws if the signature doesn't match — meaning the payment wasn't genuine (or was tampered with). */
    public function verifyPayment(string $orderId, string $paymentId, string $signature): bool
    {
        try {
            $this->api->utility->verifyPaymentSignature([
                'razorpay_order_id' => $orderId,
                'razorpay_payment_id' => $paymentId,
                'razorpay_signature' => $signature,
            ]);
            return true;
        } catch (SignatureVerificationError $e) {
            return false;
        }
    }

    /**
     * Refunds a captured payment and returns the refund's id + status.
     * Pass $amount (in rupees) for a partial refund — e.g. refunding just
     * one returned item out of a multi-item order; omit it to refund the
     * full payment, as order cancellation already relied on.
     */
    public function refundPayment(string $paymentId, ?float $amount = null): array
    {
        $params = $amount !== null ? ['amount' => (int) round($amount * 100)] : [];
        $refund = $this->api->payment->fetch($paymentId)->refund($params);
        return ['id' => $refund['id'], 'status' => $refund['status'] ?? 'processed'];
    }

    /**
     * Verifies a webhook request actually came from Razorpay — HMAC-SHA256
     * of the *raw* request body against the webhook secret (a separate
     * secret from the API key, generated when the webhook is set up in the
     * Razorpay dashboard), compared to the X-Razorpay-Signature header.
     */
    public static function verifyWebhookSignature(string $rawBody, string $signature): bool
    {
        $secret = $_ENV['RAZORPAY_WEBHOOK_SECRET'] ?? '';
        if (!$secret) {
            return false;
        }
        $expected = hash_hmac('sha256', $rawBody, $secret);
        return hash_equals($expected, $signature);
    }
}
