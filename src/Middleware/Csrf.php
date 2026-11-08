<?php
namespace App\Middleware;

use App\Response;

/**
 * Synchronizer-token CSRF protection. The session cookie is SameSite=None
 * (needed for the cross-origin dev setup — see Auth::start()), which alone
 * lets a third-party page fire a blind state-changing request with the
 * cookie attached. This closes that gap: every mutating request must also
 * carry the session's own CSRF token in a header, which a third-party page
 * cannot read (CORS only lets the real frontend origin read the token
 * response).
 */
class Csrf
{
    public static function token(): string
    {
        Auth::start();
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    public static function verify(): void
    {
        Auth::start();
        $expected = $_SESSION['csrf_token'] ?? '';
        $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if ($expected === '' || $sent === '' || !hash_equals($expected, $sent)) {
            Response::error('Invalid or missing CSRF token.', 403);
        }
    }
}
