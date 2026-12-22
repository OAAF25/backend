<?php
namespace App\Controllers;

use App\Database;
use App\Response;
use App\Middleware\Auth;

class ProductController
{
    private function body(): array
    {
        return json_decode(file_get_contents('php://input'), true) ?? [];
    }

    /** Normalises an array-or-comma-string field (sizes, gallery) into a JSON string for storage. */
    private function jsonListField(array $b, string $key): ?string
    {
        if (!isset($b[$key])) {
            return null;
        }
        $list = is_array($b[$key]) ? $b[$key] : array_filter(array_map('trim', explode(',', $b[$key])));
        return json_encode(array_values($list));
    }

    /** GET /api/products — public catalog (hidden products excluded) */
    public function index(): void
    {
        $pdo = Database::conn();
        $rows = $pdo->query(
            "SELECT p.*, c.slug AS category_slug, c.title AS category_title
             FROM products p LEFT JOIN categories c ON c.id = p.category_id
             WHERE p.is_hidden = 0 ORDER BY p.created_at DESC"
        )->fetchAll();
        Response::ok(['products' => $rows]);
    }

    /** GET /api/products/{id} */
    public function show(string $id): void
    {
        $pdo = Database::conn();
        $stmt = $pdo->prepare(
            "SELECT p.*, c.slug AS category_slug, c.title AS category_title
             FROM products p LEFT JOIN categories c ON c.id = p.category_id
             WHERE p.id = ?"
        );
        $stmt->execute([$id]);
        $product = $stmt->fetch();
        if (!$product) {
            Response::error('Product not found.', 404);
        }
        Response::ok(['product' => $product]);
    }

    /** GET /api/admin/products — includes hidden items, for the dashboard */
    public function adminIndex(): void
    {
        Auth::requireAdmin();
        $pdo = Database::conn();
        $rows = $pdo->query(
            "SELECT p.*, c.title AS category_title FROM products p
             LEFT JOIN categories c ON c.id = p.category_id ORDER BY p.created_at DESC"
        )->fetchAll();
        Response::ok(['products' => $rows]);
    }

    /** POST /api/admin/products */
    public function store(): void
    {
        Auth::requireAdmin();
        $b = $this->body();
        $pdo = Database::conn();
        $stmt = $pdo->prepare(
            "INSERT INTO products (category_id, name, description, color, color_label, color_hex, size, sizes, price, gst_rate, hsn_code, bulk_price, image_url, gallery, badge_tag, rating, reviews_count, weight_grams)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $b['category_id'] ?? null,
            $b['name'] ?? '',
            $b['description'] ?? null,
            $b['color'] ?? null,
            $b['color_label'] ?? null,
            $b['color_hex'] ?? null,
            $b['size'] ?? null,
            $this->jsonListField($b, 'sizes'),
            $b['price'] ?? 0,
            $b['gst_rate'] ?? 18.00,
            $b['hsn_code'] ?? null,
            $b['bulk_price'] ?? null,
            $b['image_url'] ?? null,
            $this->jsonListField($b, 'gallery'),
            $b['badge_tag'] ?? 'None',
            $b['rating'] ?? 4.8,
            $b['reviews_count'] ?? 0,
            $b['weight_grams'] ?? 150,
        ]);
        Response::ok(['id' => (int) $pdo->lastInsertId()]);
    }

    /** PUT /api/admin/products/{id} */
    public function update(string $id): void
    {
        Auth::requireAdmin();
        $b = $this->body();
        $pdo = Database::conn();
        $stmt = $pdo->prepare(
            "UPDATE products SET category_id=?, name=?, description=?, color=?, color_label=?, color_hex=?, size=?, sizes=?, price=?, gst_rate=?, hsn_code=?, bulk_price=?, image_url=?, gallery=?, badge_tag=?, rating=?, reviews_count=?, weight_grams=? WHERE id=?"
        );
        $stmt->execute([
            $b['category_id'] ?? null,
            $b['name'] ?? '',
            $b['description'] ?? null,
            $b['color'] ?? null,
            $b['color_label'] ?? null,
            $b['color_hex'] ?? null,
            $b['size'] ?? null,
            $this->jsonListField($b, 'sizes'),
            $b['price'] ?? 0,
            $b['gst_rate'] ?? 18.00,
            $b['hsn_code'] ?? null,
            $b['bulk_price'] ?? null,
            $b['image_url'] ?? null,
            $this->jsonListField($b, 'gallery'),
            $b['badge_tag'] ?? 'None',
            $b['rating'] ?? 4.8,
            $b['reviews_count'] ?? 0,
            $b['weight_grams'] ?? 150,
            $id,
        ]);
        Response::ok();
    }

    /** PUT /api/admin/products/{id}/visibility */
    public function setVisibility(string $id): void
    {
        Auth::requireAdmin();
        $b = $this->body();
        $pdo = Database::conn();
        $stmt = $pdo->prepare("UPDATE products SET is_hidden = ? WHERE id = ?");
        $stmt->execute([!empty($b['hidden']) ? 1 : 0, $id]);
        Response::ok();
    }

    /** DELETE /api/admin/products/{id} */
    public function destroy(string $id): void
    {
        Auth::requireAdmin();
        $pdo = Database::conn();
        $pdo->prepare("DELETE FROM products WHERE id = ?")->execute([$id]);
        Response::ok();
    }
}
