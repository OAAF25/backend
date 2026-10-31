<?php
namespace App\Controllers;

use App\Database;
use App\Response;
use App\Middleware\Auth;

class ReviewController
{
    private function body(): array
    {
        return json_decode(file_get_contents('php://input'), true) ?? [];
    }

    /** GET /api/reviews — public, enabled reviews only, newest first (shown on reviews.html) */
    public function index(): void
    {
        $pdo = Database::conn();
        $rows = $pdo->query("SELECT * FROM reviews WHERE is_enabled = 1 ORDER BY created_at DESC")->fetchAll();
        Response::ok(['reviews' => $rows]);
    }

    /** GET /api/admin/reviews — admin sees everything, including disabled */
    public function adminIndex(): void
    {
        Auth::requireAdmin();
        $pdo = Database::conn();
        $rows = $pdo->query("SELECT * FROM reviews ORDER BY created_at DESC")->fetchAll();
        Response::ok(['reviews' => $rows]);
    }

    /** PUT /api/admin/reviews/{id} — edit fields and/or toggle visibility */
    public function update(string $id): void
    {
        Auth::requireAdmin();
        $b = $this->body();
        $pdo = Database::conn();
        $set = implode(',', array_map(fn($c) => "{$c} = ?", array_keys($b)));
        $stmt = $pdo->prepare("UPDATE reviews SET {$set} WHERE id = ?");
        $stmt->execute([...array_values($b), $id]);
        Response::ok();
    }

    /** DELETE /api/admin/reviews/{id} */
    public function destroy(string $id): void
    {
        Auth::requireAdmin();
        $pdo = Database::conn();
        $pdo->prepare("DELETE FROM reviews WHERE id = ?")->execute([$id]);
        Response::ok();
    }

    /** POST /api/reviews — a customer leaving a review */
    public function store(): void
    {
        $userId = Auth::requireUser();
        $b = $this->body();
        if (empty($b['product_name']) || empty($b['rating']) || empty($b['review_text'])) {
            Response::error('Please fill in product, rating and review text.');
        }

        $pdo = Database::conn();
        $stmt = $pdo->prepare(
            "INSERT INTO reviews (user_id, product_id, product_name, name, rating, review_text, is_verified)
             VALUES (?, ?, ?, ?, ?, ?, 0)"
        );
        $stmt->execute([
            $userId, $b['product_id'] ?? null, $b['product_name'], $b['name'] ?? 'Customer',
            $b['rating'], $b['review_text'],
        ]);
        Response::ok(['id' => (int) $pdo->lastInsertId()]);
    }

    /** POST /api/admin/reviews — admin adds a verified review */
    public function adminStore(): void
    {
        Auth::requireAdmin();
        $b = $this->body();
        $pdo = Database::conn();
        $stmt = $pdo->prepare(
            "INSERT INTO reviews (product_name, name, rating, review_text, is_verified) VALUES (?, ?, ?, ?, 1)"
        );
        $stmt->execute([$b['product_name'] ?? '', $b['name'] ?? '', $b['rating'] ?? 5, $b['review_text'] ?? '']);
        Response::ok(['id' => (int) $pdo->lastInsertId()]);
    }
}
