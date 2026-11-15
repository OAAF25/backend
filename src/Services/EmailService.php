<?php
namespace App\Services;

use RuntimeException;

/**
 * Transactional email via Brevo's HTTP API (NOT their Email Campaigns API,
 * which is for bulk marketing sends to a list — this is the one-off
 * "send this exact email to this exact person right now" endpoint, which
 * is what every notification in this app actually needs).
 * https://api.brevo.com/v3/smtp/email
 */
class EmailService
{
    private function env(string $key): string
    {
        return $_ENV[$key] ?? '';
    }

    /**
     * Sends one email. Throws on failure — callers triggering something
     * the user is actively waiting on (e.g. a signup OTP) should let this
     * propagate; callers sending a side-effect notification (e.g. "your
     * order shipped") should catch and log instead, so a flaky email
     * provider never breaks the actual feature.
     */
    public function send(string $toEmail, string $toName, string $subject, string $htmlContent): void
    {
        $apiKey = $this->env('BREVO_API_KEY');
        if (!$apiKey) {
            throw new RuntimeException('BREVO_API_KEY is not configured.');
        }

        $payload = [
            'sender' => [
                'name' => $this->env('MAIL_FROM_NAME') ?: 'ONE ABOVE ALL',
                'email' => $this->env('MAIL_FROM') ?: 'no-reply@example.com',
            ],
            'to' => [['email' => $toEmail, 'name' => $toName ?: $toEmail]],
            'subject' => $subject,
            'htmlContent' => $htmlContent,
        ];

        $ch = curl_init('https://api.brevo.com/v3/smtp/email');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'api-key: ' . $apiKey,
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_TIMEOUT => 15,
        ]);
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($status < 200 || $status >= 300) {
            throw new RuntimeException("Brevo send failed (HTTP {$status}): {$body}");
        }
    }

    /** Fire-and-forget version for non-critical notifications — logs instead of throwing. */
    public function sendQuiet(string $toEmail, string $toName, string $subject, string $htmlContent): void
    {
        try {
            $this->send($toEmail, $toName, $subject, $htmlContent);
        } catch (\Throwable $e) {
            error_log('[EmailService] ' . $e->getMessage());
        }
    }

    private function wrap(string $title, string $bodyHtml): string
    {
        return <<<HTML
        <div style="font-family:Georgia,serif;max-width:520px;margin:0 auto;padding:28px;background:#FBF4EC;color:#2b2320;">
          <h2 style="color:#6E2A3A;margin:0 0 18px;">{$title}</h2>
          <div style="font-size:15px;line-height:1.6;">{$bodyHtml}</div>
          <p style="margin-top:28px;font-size:12px;color:#8a7f73;">ONE ABOVE ALL</p>
        </div>
        HTML;
    }

    public function sendSignupOtp(string $email, string $name, string $otp): void
    {
        $this->send($email, $name, 'Verify your email — ONE ABOVE ALL', $this->wrap(
            'Verify your email',
            "<p>Hi {$name},</p><p>Your verification code is:</p>
             <p style=\"font-size:28px;font-weight:bold;letter-spacing:4px;color:#6E2A3A;\">{$otp}</p>
             <p>This code expires in 15 minutes. If you didn't sign up for an account, you can ignore this email.</p>"
        ));
    }

    public function sendOrderPlaced(string $email, string $name, string $orderCode, float $total): void
    {
        $this->sendQuiet($email, $name, "Order Confirmed — {$orderCode}", $this->wrap(
            'Order Confirmed',
            "<p>Hi {$name},</p><p>Thanks for your order! We've received <strong>{$orderCode}</strong> for ₹" . number_format($total, 2) . ".</p>
             <p>We'll email you again once it ships.</p>"
        ));
    }

    public function sendOrderCancelled(string $email, string $name, string $orderCode): void
    {
        $this->sendQuiet($email, $name, "Order Cancelled — {$orderCode}", $this->wrap(
            'Order Cancelled',
            "<p>Hi {$name},</p><p>Your order <strong>{$orderCode}</strong> has been cancelled. If a refund applies, it will reflect in 5-7 business days.</p>"
        ));
    }

    public function sendOrderOutForDelivery(string $email, string $name, string $orderCode, string $otp): void
    {
        $this->sendQuiet($email, $name, "Out for Delivery — {$orderCode}", $this->wrap(
            'Out for Delivery',
            "<p>Hi {$name},</p><p>Your order <strong>{$orderCode}</strong> is out for delivery today.</p>
             <p>Share this OTP with the delivery person to confirm receipt:</p>
             <p style=\"font-size:28px;font-weight:bold;letter-spacing:4px;color:#6E2A3A;\">{$otp}</p>"
        ));
    }

    public function sendOrderDelivered(string $email, string $name, string $orderCode): void
    {
        $this->sendQuiet($email, $name, "Delivered — {$orderCode}", $this->wrap(
            'Order Delivered',
            "<p>Hi {$name},</p><p>Your order <strong>{$orderCode}</strong> has been delivered. We hope you love it!</p>
             <p>Something wrong with it? You can request a return/exchange from your orders page within 7 days.</p>"
        ));
    }

    public function sendReturnRequested(string $email, string $name, string $orderCode, string $type, string $productName): void
    {
        $this->sendQuiet($email, $name, "{$type} Request Received — {$orderCode}", $this->wrap(
            "{$type} Request Received",
            "<p>Hi {$name},</p><p>We've received your {$type} request for <strong>{$productName}</strong> from order {$orderCode}. We'll review it and get back to you shortly.</p>"
        ));
    }

    public function sendReturnStatusUpdate(string $email, string $name, string $orderCode, string $type, string $productName, string $status): void
    {
        $this->sendQuiet($email, $name, "{$type} Update — {$orderCode}", $this->wrap(
            "{$type} {$status}",
            "<p>Hi {$name},</p><p>Your {$type} request for <strong>{$productName}</strong> (order {$orderCode}) is now: <strong>{$status}</strong>.</p>"
        ));
    }

    public function sendAdminReturnAlert(string $adminEmail, string $orderCode, string $type, string $productName, string $customerName): void
    {
        $this->sendQuiet($adminEmail, 'Admin', "New {$type} Request — {$orderCode}", $this->wrap(
            "New {$type} Request",
            "<p>{$customerName} submitted a {$type} request for <strong>{$productName}</strong> on order {$orderCode}. Review it in the admin panel's Returns &amp; Exchanges tab.</p>"
        ));
    }

    public function sendContactForm(string $adminEmail, string $fromName, string $fromEmail, string $subject, string $message): void
    {
        $this->sendQuiet($adminEmail, 'Admin', "Contact Form: {$subject}", $this->wrap(
            'New Contact Form Message',
            "<p><strong>From:</strong> {$fromName} ({$fromEmail})</p><p><strong>Subject:</strong> {$subject}</p><p>" . nl2br(htmlspecialchars($message)) . "</p>"
        ));
    }

    public function sendContactConfirmation(string $email, string $name): void
    {
        $this->sendQuiet($email, $name, 'We got your message — ONE ABOVE ALL', $this->wrap(
            'Thanks for reaching out',
            "<p>Hi {$name},</p><p>Thanks for contacting us — we've received your message and will reply as soon as we can.</p>"
        ));
    }
}
