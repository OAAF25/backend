<?php
namespace App\Middleware;

use App\Database;
use App\Response;

/**
 * Simple DB-backed fixed-window rate limiter — protects login/signup from
 * brute-force and mass-account-creation abuse. Keyed by caller-supplied
 * bucket (typically IP + action, sometimes + email) so one abusive client
 * can't starve others sharing the same endpoint.
 */
class RateLimiter
{
    /** Blocks (429) if this bucket is already over the limit; otherwise lets the request through. */
    public static function check(string $key, int $maxAttempts, int $windowSeconds): void
    {
        $pdo = Database::conn();
        $stmt = $pdo->prepare("SELECT attempts, window_start FROM rate_limits WHERE bucket_key = ?");
        $stmt->execute([$key]);
        $row = $stmt->fetch();

        if (!$row) {
            $pdo->prepare("INSERT INTO rate_limits (bucket_key, attempts, window_start) VALUES (?, 0, NOW())")->execute([$key]);
            return;
        }

        $elapsed = time() - strtotime($row['window_start']);
        if ($elapsed > $windowSeconds) {
            $pdo->prepare("UPDATE rate_limits SET attempts = 0, window_start = NOW() WHERE bucket_key = ?")->execute([$key]);
            return;
        }

        if ($row['attempts'] >= $maxAttempts) {
            SecurityLog::record('rate_limited', null, null, $key);
            Response::error('Too many attempts. Please wait a few minutes and try again.', 429);
        }
    }

    /** Call after a failed attempt — successful attempts should call reset() instead. */
    public static function hit(string $key): void
    {
        Database::conn()->prepare("UPDATE rate_limits SET attempts = attempts + 1 WHERE bucket_key = ?")->execute([$key]);
    }

    /** Call after a successful attempt, so a legitimate user isn't left near the limit from earlier typos. */
    public static function reset(string $key): void
    {
        Database::conn()->prepare("DELETE FROM rate_limits WHERE bucket_key = ?")->execute([$key]);
    }

    public static function clientKey(string $action): string
    {
        return $action . ':' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    }
}
