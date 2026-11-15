<?php
namespace App\Controllers;

use App\Response;
use App\Middleware\RateLimiter;
use App\Services\EmailService;

/** Public contact form — no login required. Emails the admin, and confirms receipt to the sender. */
class ContactController
{
    private function body(): array
    {
        return json_decode(file_get_contents('php://input'), true) ?? [];
    }

    /** POST /api/contact */
    public function store(): void
    {
        $rlKey = RateLimiter::clientKey('contact-form');
        RateLimiter::check($rlKey, 5, 3600); // 5 submissions/hour/IP — this endpoint has no login to key off instead
        RateLimiter::hit($rlKey);

        $b = $this->body();
        $name = trim((string) ($b['name'] ?? ''));
        $email = trim((string) ($b['email'] ?? ''));
        $subject = trim((string) ($b['subject'] ?? 'General Enquiry'));
        $message = trim((string) ($b['message'] ?? ''));

        if (!$name || !$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Response::error('Please fill in your name and a valid email.');
        }
        if (!$message || mb_strlen($message) > 2000) {
            Response::error('Please write a message (up to 2000 characters).');
        }
        if (mb_strlen($subject) > 150) {
            Response::error('Subject is too long.');
        }

        $adminEmail = $_ENV['ADMIN_EMAIL'] ?? '';
        $emailSvc = new EmailService();
        if ($adminEmail) {
            $emailSvc->sendContactForm($adminEmail, $name, $email, $subject, $message);
        }
        $emailSvc->sendContactConfirmation($email, $name);

        Response::ok();
    }
}
