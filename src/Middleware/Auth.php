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
            // SameSite=None is only valid (browsers silently drop the
            // cookie otherwise) when paired with Secure — i.e. real HTTPS
            // production, where frontend and backend are genuinely
            // different domains. Locally both sides are "localhost" (just
            // different ports), which browsers treat as the same site, so
            // Lax works fine there without needing HTTPS.
            $isProd = ($_ENV['APP_ENV'] ?? 'local') !== 'local';
            session_set_cookie_params([
                'lifetime' => 0,
                'path' => '/',
                'samesite' => $isProd ? 'None' : 'Lax',
                'secure' => $isProd,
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
