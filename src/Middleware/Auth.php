<?php
namespace App\Middleware;

use App\Database;
use App\Response;

/**
 * Session-based auth. One session key (`user_id`) for everyone — admins
 * are just `users` rows with role='admin', so "logged in" is the same
 * state for both; `requireAdmin()` additionally checks the role column.
 */
class Auth
{
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            // The React app runs on a different port in dev, so the session
            // cookie needs SameSite=None (and Secure, in production over HTTPS)
            // or the browser won't send it back on cross-origin API calls.
            session_set_cookie_params([
                'lifetime' => 0,
                'path' => '/',
                'samesite' => 'None',
                'secure' => ($_ENV['APP_ENV'] ?? 'local') !== 'local',
                'httponly' => true,
            ]);
            session_start();
        }
    }

    public static function currentUserId(): ?int
    {
        self::start();
        return $_SESSION['user_id'] ?? null;
    }

    public static function currentRole(): ?string
    {
        $id = self::currentUserId();
        if (!$id) {
            return null;
        }
        $stmt = Database::conn()->prepare("SELECT role FROM users WHERE id = ?");
        $stmt->execute([$id]);
        $role = $stmt->fetchColumn();
        return $role ?: null;
    }

    public static function requireUser(): int
    {
        $id = self::currentUserId();
        if (!$id) {
            Response::error('Please log in first.', 401);
        }
        return $id;
    }

    public static function requireAdmin(): int
    {
        $id = self::requireUser();
        if (self::currentRole() !== 'admin') {
            Response::error('Admin login required.', 401);
        }
        return $id;
    }
}
