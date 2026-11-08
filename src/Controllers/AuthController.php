<?php
namespace App\Controllers;

use App\Database;
use App\Response;
use App\Middleware\Auth;
use App\Middleware\Csrf;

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
        $b = $this->body();
        $name = trim($b['name'] ?? '');
        $email = trim($b['email'] ?? '');
        $phone = trim($b['phone'] ?? '');
        $password = $b['password'] ?? '';

        if (!$name || !$email || strlen($password) < 4) {
            Response::error('Please fill in name, email and a password of at least 4 characters.');
        }

        $pdo = Database::conn();
        $exists = $pdo->prepare("SELECT id FROM users WHERE email = ?");
        $exists->execute([$email]);
        if ($exists->fetch()) {
            Response::error('An account with that email already exists.');
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("INSERT INTO users (name, email, phone, password_hash) VALUES (?, ?, ?, ?)");
        $stmt->execute([$name, $email, $phone, $hash]);

        Response::ok(['created' => true]);
    }

    /** POST /api/auth/login */
    public function login(): void
    {
        $b = $this->body();
        $email = trim($b['email'] ?? '');
        $password = $b['password'] ?? '';

        $pdo = Database::conn();
        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($password, $user['password_hash'])) {
            Response::error('Incorrect email or password.', 401);
        }

        Auth::start();
        $_SESSION['user_id'] = (int) $user['id'];

        Response::ok(['user' => [
            'id' => $user['id'], 'name' => $user['name'], 'email' => $user['email'], 'role' => $user['role'],
        ]]);
    }

    /** POST /api/auth/logout */
    public function logout(): void
    {
        Auth::start();
        unset($_SESSION['user_id']);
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
