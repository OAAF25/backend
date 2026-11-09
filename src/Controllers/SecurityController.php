<?php
namespace App\Controllers;

use App\Database;
use App\Response;
use App\Middleware\Auth;

class SecurityController
{
    /** GET /api/admin/security-events — recent login/rate-limit activity, newest first */
    public function index(): void
    {
        Auth::requireAdmin();
        $pdo = Database::conn();
        $rows = $pdo->query("SELECT * FROM security_events ORDER BY created_at DESC LIMIT 200")->fetchAll();
        Response::ok(['events' => $rows]);
    }
}
