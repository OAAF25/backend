<?php
namespace App\Controllers;

use App\Database;
use App\Response;
use App\Middleware\Auth;
use App\Middleware\Csrf;
use App\Middleware\RateLimiter;
use App\Middleware\SecurityLog;
use App\Services\EmailService;

class AuthController
{
    private function body(): array
    {
        return json_decode(file_get_contents('php://input'), true) ?? [];
    }

    /** GET /api/auth/csrf-token — issues (or returns) this session's CSRF token */
    public function csrfToken(): void
    {
        Response::ok(['csrf_token' => Csrf::token()]);
    }

    /** POST /api/auth/signup */
    public function signup(): void
    {
        RateLimiter::check(RateLimiter::clientKey('signup'), 5, 3600); // 5 signups/hour/IP

        $b = $this->body();
        $name = trim($b['name'] ?? '');
        $email = trim($b['email'] ?? '');
        $phone = trim($b['phone'] ?? '');
        $password = $b['password'] ?? '';
        $acceptedTerms = $b['accepted_terms'] ?? false;

        if (!$name) {
            Response::error('Please enter your full name.');
        }
        if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/\.[a-zA-Z]{2,}$/', $email)) {
            Response::error('Please enter a valid email address.');
        }
        if (!preg_match('/^[6-9][0-9]{9}$/', $phone)) {
            Response::error('Please enter a valid 10-digit phone number.');
        }
        if (strlen($password) < 8) {
            Response::error('Password must be at least 8 characters.');
        }
        if ($acceptedTerms !== true) {
            Response::error('You must agree to the Terms & Conditions and Privacy Policy to create an account.');
        }

        $pdo = Database::conn();
        $exists = $pdo->prepare("SELECT id FROM users WHERE email = ?");
        $exists->execute([$email]);
        if ($exists->fetch()) {
            Response::error('An account with that email already exists.');
        }

        RateLimiter::hit(RateLimiter::clientKey('signup'));

        // No row in `users` yet — the account genuinely does not exist
        // until the OTP below is verified. This just stages the details;
        // re-submitting the same email before verifying simply replaces
        // the pending row with a fresh OTP, rather than erroring.
        $hash = password_hash($password, PASSWORD_ARGON2ID);
        $otp = (string) random_int(100000, 999999);
        $pdo->prepare(
            "INSERT INTO pending_signups (email, name, phone, password_hash, otp, otp_expires_at, terms_accepted_at)
             VALUES (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 15 MINUTE), NOW())
             ON DUPLICATE KEY UPDATE name = VALUES(name), phone = VALUES(phone),
               password_hash = VALUES(password_hash), otp = VALUES(otp), otp_expires_at = VALUES(otp_expires_at),
               terms_accepted_at = VALUES(terms_accepted_at)"
        )->execute([$email, $name, $phone, $hash, $otp]);

        try {
            (new EmailService())->sendSignupOtp($email, $name, $otp);
        } catch (\Throwable $e) {
            Response::ok(['needs_verification' => true, 'email_warning' => true]);
        }

        Response::ok(['needs_verification' => true]);
    }

    /** POST /api/auth/verify-email — the account is actually created here, on success */
    public function verifyEmail(): void
    {
        $b = $this->body();
        $email = trim($b['email'] ?? '');
        $otp = trim((string) ($b['otp'] ?? ''));
        $rlKey = RateLimiter::clientKey('verify-email') . ':' . $email;
        RateLimiter::check($rlKey, 10, 600); // 10 attempts/10min/IP+email — the code is only 6 digits

        $pdo = Database::conn();
        $stmt = $pdo->prepare("SELECT * FROM pending_signups WHERE email = ?");
        $stmt->execute([$email]);
        $pending = $stmt->fetch();

        if (!$pending) {
            RateLimiter::hit($rlKey);
            Response::error('No pending signup found for this email — please sign up again.');
        }
        if (!$otp || $otp !== $pending['otp'] || strtotime($pending['otp_expires_at']) < time()) {
            RateLimiter::hit($rlKey);
            Response::error('That code is incorrect or has expired. Request a new one.');
        }

        RateLimiter::reset($rlKey);

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "INSERT INTO users (name, email, phone, password_hash, email_verified, terms_accepted_at) VALUES (?, ?, ?, ?, 1, ?)"
            );
            $stmt->execute([$pending['name'], $pending['email'], $pending['phone'], $pending['password_hash'], $pending['terms_accepted_at']]);
            $userId = (int) $pdo->lastInsertId();
            $pdo->prepare("DELETE FROM pending_signups WHERE email = ?")->execute([$email]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            // Someone else's request for the same email won this exact
            // race in between — treat it the same as "already exists".
            Response::error('An account with that email already exists.');
        }

        SecurityLog::record('login_success', $userId, $email);
        Auth::start();
        session_regenerate_id(true);
        $_SESSION['user_id'] = $userId;

        Response::ok(['user' => [
            'id' => $userId, 'name' => $pending['name'], 'email' => $email, 'role' => 'user',
        ]]);
    }

    /** POST /api/auth/resend-otp */
    public function resendOtp(): void
    {
        $rlKey = RateLimiter::clientKey('resend-otp');
        RateLimiter::check($rlKey, 5, 600); // 5 resends/10min/IP

        $b = $this->body();
        $email = trim($b['email'] ?? '');

        $pdo = Database::conn();
        $stmt = $pdo->prepare("SELECT name FROM pending_signups WHERE email = ?");
        $stmt->execute([$email]);
        $pending = $stmt->fetch();

        // Same response either way — don't reveal whether a pending
        // signup exists for this email to an unauthenticated caller.
        if ($pending) {
            RateLimiter::hit($rlKey);
            $otp = (string) random_int(100000, 999999);
            $pdo->prepare("UPDATE pending_signups SET otp = ?, otp_expires_at = DATE_ADD(NOW(), INTERVAL 15 MINUTE) WHERE email = ?")
                ->execute([$otp, $email]);
            (new EmailService())->sendSignupOtp($email, $pending['name'], $otp);
        }

        Response::ok();
    }

    /** POST /api/auth/login */
    public function login(): void
    {
        $ipKey = RateLimiter::clientKey('login');
        RateLimiter::check($ipKey, 10, 300); // 10 attempts/5min/IP

        $b = $this->body();
        $email = trim($b['email'] ?? '');
        $password = $b['password'] ?? '';

        $pdo = Database::conn();
        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        // Always run password_verify — even against a dummy hash when no
        // such user exists — so a failed login takes the same amount of
        // time either way. Without this, response timing alone could be
        // used to find out which emails have accounts.
        $hashToCheck = $user['password_hash'] ?? '$argon2id$v=19$m=65536,t=4,p=1$ZHVtbXlzYWx0ZHVtbXk$ZHVtbXloYXNoZm9ydGltaW5nb25seQ';
        $valid = password_verify($password, $hashToCheck);

        if (!$user || !$valid) {
            RateLimiter::hit($ipKey);
            SecurityLog::record('login_failed', null, $email);
            Response::error('Incorrect email or password.', 401);
        }

        if (!$user['email_verified']) {
            RateLimiter::reset($ipKey); // the password was right — this isn't a guessing attempt
            Response::error('Please verify your email before logging in. Check your inbox for the code, or request a new one.', 403);
        }

        RateLimiter::reset($ipKey);
        SecurityLog::record('login_success', (int) $user['id'], $email);

        // Transparently upgrade old bcrypt hashes to Argon2id on next
        // successful login — no forced password reset needed.
        if (password_needs_rehash($user['password_hash'], PASSWORD_ARGON2ID)) {
            $newHash = password_hash($password, PASSWORD_ARGON2ID);
            $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?")->execute([$newHash, $user['id']]);
        }

        Auth::start();
        // Regenerate the session ID on login — prevents session fixation
        // (an attacker who planted a session ID before login can't ride
        // along as the now-authenticated session).
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $user['id'];

        Response::ok(['user' => [
            'id' => $user['id'], 'name' => $user['name'], 'email' => $user['email'], 'role' => $user['role'],
        ]]);
    }

    /** POST /api/auth/logout */
    public function logout(): void
    {
        Auth::start();
        $_SESSION = [];
        session_destroy();
        Response::ok();
    }

    /** GET /api/auth/me */
    public function me(): void
    {
        $userId = Auth::currentUserId();
        if (!$userId) {
            Response::ok(['user' => null]);
        }
        $pdo = Database::conn();
        $stmt = $pdo->prepare("SELECT id, name, email, phone, role FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        Response::ok(['user' => $stmt->fetch() ?: null]);
    }
}
