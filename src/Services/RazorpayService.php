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

    /** Refunds a captured payment in full and returns the refund's id + status. */
    public function refundPayment(string $paymentId): array
    {
        $refund = $this->api->payment->fetch($paymentId)->refund([]);
        return ['id' => $refund['id'], 'status' => $refund['status'] ?? 'processed'];
    }
}
