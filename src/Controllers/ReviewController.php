<?php
namespace App\Controllers;

use App\Database;
use App\Response;
use App\Middleware\Auth;
use App\Middleware\RateLimiter;

class ReviewController
{
    // Same reasoning as ContentController::WRITABLE_COLUMNS — update() used
    // to build the SET clause from whatever keys the request body had, with
    // no whitelist at all.
    private const WRITABLE_COLUMNS = ['product_name', 'name', 'rating', 'review_text', 'is_enabled'];

    private function body(): array
    {
        return json_decode(file_get_contents('php://input'), true) ?? [];
    }

    private function filterWritable(array $b): array
    {
        return array_intersect_key($b, array_flip(self::WRITABLE_COLUMNS));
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
        $b = $this->filterWritable($this->body());
        if (!$b) {
            Response::error('No valid fields to save.');
        }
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
        $rlKey = RateLimiter::clientKey('review-submit');
        RateLimiter::check($rlKey, 10, 3600); // 10 reviews/hour/IP
        RateLimiter::hit($rlKey);

        $b = $this->body();
        $rating = (int) ($b['rating'] ?? 0);
        if (empty($b['product_name']) || $rating < 1 || $rating > 5 || empty($b['review_text'])) {
            Response::error('Please fill in product, a rating from 1 to 5, and review text.');
        }
        if (strlen($b['review_text']) > 2000) {
            Response::error('Review text is too long (max 2000 characters).');
        }

        $pdo = Database::conn();
        $stmt = $pdo->prepare(
            "INSERT INTO reviews (user_id, product_id, product_name, name, rating, review_text, is_verified)
             VALUES (?, ?, ?, ?, ?, ?, 0)"
        );
        $stmt->execute([
            $userId, $b['product_id'] ?? null, $b['product_name'], $b['name'] ?? 'Customer',
            $rating, $b['review_text'],
        ]);
        Response::ok(['id' => (int) $pdo->lastInsertId()]);
    }

    /** POST /api/admin/reviews — admin adds a verified review */
    public function adminStore(): void
    {
        Auth::requireAdmin();
        $b = $this->body();
        $rating = max(1, min(5, (int) ($b['rating'] ?? 5)));
        $pdo = Database::conn();
        $stmt = $pdo->prepare(
            "INSERT INTO reviews (product_name, name, rating, review_text, is_verified) VALUES (?, ?, ?, ?, 1)"
        );
        $stmt->execute([$b['product_name'] ?? '', $b['name'] ?? '', $rating, $b['review_text'] ?? '']);
        Response::ok(['id' => (int) $pdo->lastInsertId()]);
    }
}
