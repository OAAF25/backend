<?php
namespace App\Controllers;

use App\Database;
use App\Response;
use App\Middleware\Auth;
use App\Middleware\Csrf;
use App\Middleware\RateLimiter;
use App\Middleware\SecurityLog;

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

        if (!$name || !$email || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8) {
            Response::error('Please fill in your name, a valid email, and a password of at least 8 characters.');
        }

        $pdo = Database::conn();
        $exists = $pdo->prepare("SELECT id FROM users WHERE email = ?");
        $exists->execute([$email]);
        if ($exists->fetch()) {
            Response::error('An account with that email already exists.');
        }

        RateLimiter::hit(RateLimiter::clientKey('signup'));

        $hash = password_hash($password, PASSWORD_ARGON2ID);
        $stmt = $pdo->prepare("INSERT INTO users (name, email, phone, password_hash) VALUES (?, ?, ?, ?)");
        $stmt->execute([$name, $email, $phone, $hash]);

        Response::ok(['created' => true]);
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
