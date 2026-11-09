<?php
namespace App\Controllers;

use App\Database;
use App\Response;
use App\Middleware\Auth;

/**
 * One controller for every admin-managed homepage section (categories,
 * gallery, testimonials) — mirrors the static demo's CONTENT_KEY /
 * renderGenericSection pattern in js/admin.js, where a single function
 * drove all three sections instead of separate code per tab.
 */
class ContentController
{
    private const TABLES = [
        'categories' => 'categories',
        'gallery' => 'gallery_items',
        'testimonials' => 'testimonials',
        'instagram_reels' => 'instagram_reels',
    ];

    // Every column `store`/`update` are allowed to write, per section —
    // `store`/`update` used to build column names straight from whatever
    // keys the request body happened to have, with no check at all. That's
    // both unsafe (unvalidated identifiers reaching raw SQL) and lets a
    // request write to columns it has no business touching (e.g. `id`).
    // `id` is deliberately excluded everywhere: it must never be settable
    // from the body.
    private const WRITABLE_COLUMNS = [
        'categories' => ['slug', 'title', 'subtitle', 'image_url', 'link', 'priority', 'is_enabled'],
        'gallery' => ['image_url', 'title', 'subtitle', 'priority', 'is_enabled'],
        'testimonials' => ['customer_name', 'initials', 'rating', 'product_name', 'review_text', 'priority', 'is_enabled'],
        'instagram_reels' => ['reel_id', 'caption', 'priority', 'is_enabled'],
    ];

    private function table(string $section): string
    {
        if (!isset(self::TABLES[$section])) {
            Response::error('Unknown content section.', 404);
        }
        return self::TABLES[$section];
    }

    private function body(): array
    {
        return json_decode(file_get_contents('php://input'), true) ?? [];
    }

    /** Drops any key not on that section's whitelist before it ever reaches SQL. */
    private function filterWritable(string $section, array $b): array
    {
        $allowed = self::WRITABLE_COLUMNS[$section] ?? [];
        return array_intersect_key($b, array_flip($allowed));
    }

    /** GET /api/content/{section} — public, enabled items only, in priority order */
    public function index(string $section): void
    {
        $table = $this->table($section);
        $pdo = Database::conn();
        $rows = $pdo->query("SELECT * FROM {$table} WHERE is_enabled = 1 ORDER BY priority ASC")->fetchAll();
        Response::ok([$section => $rows]);
    }

    /** GET /api/admin/content/{section} — admin sees everything, including disabled items */
    public function adminIndex(string $section): void
    {
        Auth::requireAdmin();
        $table = $this->table($section);
        $pdo = Database::conn();
        $rows = $pdo->query("SELECT * FROM {$table} ORDER BY priority ASC")->fetchAll();
        Response::ok([$section => $rows]);
    }

    /** POST /api/admin/content/{section} */
    public function store(string $section): void
    {
        Auth::requireAdmin();
        $table = $this->table($section);
        $b = $this->filterWritable($section, $this->body());
        if (!$b) {
            Response::error('No valid fields to save.');
        }
        $pdo = Database::conn();

        $columns = array_keys($b);
        $placeholders = implode(',', array_fill(0, count($columns), '?'));
        $columnList = implode(',', $columns);
        $stmt = $pdo->prepare("INSERT INTO {$table} ({$columnList}) VALUES ({$placeholders})");
        $stmt->execute(array_values($b));

        Response::ok(['id' => (int) $pdo->lastInsertId()]);
    }

    /** PUT /api/admin/content/{section}/{id} */
    public function update(string $section, string $id): void
    {
        Auth::requireAdmin();
        $table = $this->table($section);
        $b = $this->filterWritable($section, $this->body());
        if (!$b) {
            Response::error('No valid fields to save.');
        }
        $pdo = Database::conn();

        $set = implode(',', array_map(fn($c) => "{$c} = ?", array_keys($b)));
        $stmt = $pdo->prepare("UPDATE {$table} SET {$set} WHERE id = ?");
        $stmt->execute([...array_values($b), $id]);

        Response::ok();
    }

    /** DELETE /api/admin/content/{section}/{id} */
    public function destroy(string $section, string $id): void
    {
        Auth::requireAdmin();
        $table = $this->table($section);
        $pdo = Database::conn();
        $pdo->prepare("DELETE FROM {$table} WHERE id = ?")->execute([$id]);
        Response::ok();
    }

    /** GET /api/featured — public, enabled featured products joined with product data */
    public function featuredIndex(): void
    {
        $pdo = Database::conn();
        $rows = $pdo->query(
            "SELECT f.priority, p.* FROM featured_products f
             JOIN products p ON p.id = f.product_id
             WHERE f.is_enabled = 1 AND p.is_hidden = 0 ORDER BY f.priority ASC"
        )->fetchAll();
        Response::ok(['featured' => $rows]);
    }

    /** PUT /api/admin/featured — bulk save: [{product_id, priority, enabled}] */
    public function saveFeatured(): void
    {
        Auth::requireAdmin();
        $b = $this->body();
        $pdo = Database::conn();
        $pdo->exec("DELETE FROM featured_products");
        $stmt = $pdo->prepare("INSERT INTO featured_products (product_id, priority, is_enabled) VALUES (?, ?, ?)");
        foreach (($b['items'] ?? []) as $item) {
            if (empty($item['enabled'])) {
                continue;
            }
            $stmt->execute([$item['product_id'], $item['priority'] ?? 1, 1]);
        }
        Response::ok();
    }
}
