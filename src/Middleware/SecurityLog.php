<?php
namespace App\Middleware;

use App\Database;

/**
 * Append-only log of security-relevant events — failed/successful logins
 * and rate-limit blocks for now. This is the practical, buildable core of
 * "monitoring": it won't page anyone at 3am on its own, but it means a
 * suspicious pattern (a burst of login_failed for one email, repeated
 * rate_limited hits from one IP) is actually visible somewhere instead of
 * invisible. Viewed via GET /api/admin/security-events.
 */
class SecurityLog
{
    public static function record(string $eventType, ?int $userId = null, ?string $email = null, string $detail = ''): void
    {
        try {
            Database::conn()->prepare(
                "INSERT INTO security_events (event_type, user_id, email, ip_address, detail) VALUES (?, ?, ?, ?, ?)"
            )->execute([$eventType, $userId, $email, $_SERVER['REMOTE_ADDR'] ?? null, $detail]);
        } catch (\Throwable $e) {
            // Logging must never break the actual request it's observing.
        }
    }
}
