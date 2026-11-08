<?php
namespace App\Controllers;

use App\Database;
use App\Response;
use App\Middleware\Auth;
use App\Services\DelhiveryService;

class OrderController
{
    /** Matches DemoData.STATUS_FLOW from the static demo's js/demo-data.js. */
    private const STATUS_FLOW = ['Placed', 'Confirmed', 'Shipped', 'Out for Delivery', 'Delivered'];

    private function body(): array
    {
        return json_decode(file_get_contents('php://input'), true) ?? [];
    }

    private function orderCode(): string
    {
        return 'OAA-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
    }

    private function logStatus(\PDO $pdo, int $orderId, string $status): void
    {
        $pdo->prepare("INSERT INTO order_status_history (order_id, status) VALUES (?, ?)")
            ->execute([$orderId, $status]);
    }

    /** POST /api/orders — place an order from the cart payload the client sends */
    public function store(): void
    {
        $userId = Auth::requireUser();
        $b = $this->body();
        $items = $b['items'] ?? [];
        $address = $b['address'] ?? [];

        if (!$items) {
            Response::error('Your cart is empty.');
        }

        $pdo = Database::conn();
        $pdo->beginTransaction();

        try {
            $total = 0;
            foreach ($items as $it) {
                $total += ($it['price'] * $it['qty']);
            }

            $stmt = $pdo->prepare(
                "INSERT INTO orders (order_code, user_id, total_amount, payment_method, address_name, address_phone, address_line, address_city, address_pin)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $code = $this->orderCode();
            $stmt->execute([
                $code, $userId, $total, $b['payment_method'] ?? 'Razorpay',
                $address['name'] ?? '', $address['phone'] ?? '', $address['line'] ?? '',
                $address['city'] ?? '', $address['pin'] ?? '',
            ]);
            $orderId = (int) $pdo->lastInsertId();

            $itemStmt = $pdo->prepare(
                "INSERT INTO order_items (order_id, product_id, product_name, product_image, qty, unit_price, line_total)
                 VALUES (?, ?, ?, ?, ?, ?, ?)"
            );
            foreach ($items as $it) {
                $itemStmt->execute([
                    $orderId, $it['product_id'] ?? null, $it['name'] ?? '', $it['image'] ?? null,
                    $it['qty'], $it['price'], $it['price'] * $it['qty'],
                ]);
            }

            $this->logStatus($pdo, $orderId, 'Placed');
            $pdo->commit();

            Response::ok(['order_id' => $orderId, 'order_code' => $code]);
        } catch (\Throwable $e) {
            $pdo->rollBack();
            Response::error('Could not place the order. Please try again.', 500);
        }
    }

    /** GET /api/orders — the logged-in customer's own orders */
    public function myOrders(): void
    {
        $userId = Auth::requireUser();
        $pdo = Database::conn();
        $stmt = $pdo->prepare("SELECT * FROM orders WHERE user_id = ? ORDER BY placed_at DESC");
        $stmt->execute([$userId]);
        $orders = $stmt->fetchAll();
        foreach ($orders as &$o) {
            $o['items'] = $this->itemsFor($pdo, $o['id']);
        }
        Response::ok(['orders' => $orders]);
    }

    /** GET /api/orders/{code} — a single order (by order_code), scoped to the logged-in customer who placed it */
    public function myOrder(string $code): void
    {
        $userId = Auth::requireUser();
        $pdo = Database::conn();
        $stmt = $pdo->prepare("SELECT * FROM orders WHERE order_code = ? AND user_id = ?");
        $stmt->execute([$code, $userId]);
        $order = $stmt->fetch();
        if (!$order) {
            Response::error('Order not found.', 404);
        }
        $order['items'] = $this->itemsFor($pdo, (int) $order['id']);
        Response::ok(['order' => $order]);
    }

    private function itemsFor(\PDO $pdo, int $orderId): array
    {
        $stmt = $pdo->prepare("SELECT * FROM order_items WHERE order_id = ?");
        $stmt->execute([$orderId]);
        return $stmt->fetchAll();
    }

    /** GET /api/admin/orders?status=&from=&to=&search= */
    public function adminIndex(): void
    {
        Auth::requireAdmin();
        $pdo = Database::conn();

        $where = [];
        $params = [];
        if (!empty($_GET['status'])) {
            $where[] = 'status = ?';
            $params[] = $_GET['status'];
        }
        if (!empty($_GET['from'])) {
            $where[] = 'DATE(placed_at) >= ?';
            $params[] = $_GET['from'];
        }
        if (!empty($_GET['to'])) {
            $where[] = 'DATE(placed_at) <= ?';
            $params[] = $_GET['to'];
        }
        if (!empty($_GET['search'])) {
            $where[] = 'order_code LIKE ?';
            $params[] = '%' . $_GET['search'] . '%';
        }
        $sql = "SELECT o.*, u.name AS user_name, u.email AS user_email FROM orders o JOIN users u ON u.id = o.user_id";
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY placed_at DESC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $orders = $stmt->fetchAll();
        foreach ($orders as &$o) {
            $o['items'] = $this->itemsFor($pdo, $o['id']);
        }
        Response::ok(['orders' => $orders]);
    }

    /** GET /api/admin/orders/{code} — single order detail (by order_code), for the detail page / invoice */
    public function show(string $code): void
    {
        Auth::requireAdmin();
        $pdo = Database::conn();
        $stmt = $pdo->prepare("SELECT o.*, u.name AS user_name, u.email AS user_email FROM orders o JOIN users u ON u.id = o.user_id WHERE o.order_code = ?");
        $stmt->execute([$code]);
        $order = $stmt->fetch();
        if (!$order) {
            Response::error('Order not found.', 404);
        }
        $order['items'] = $this->itemsFor($pdo, (int) $order['id']);
        Response::ok(['order' => $order]);
    }

    /** PUT /api/admin/orders/{id}/advance — move to the next status in the flow */
    public function advance(string $id): void
    {
        Auth::requireAdmin();
        $b = $this->body();
        $next = $b['status'] ?? '';
        if (!in_array($next, self::STATUS_FLOW, true)) {
            Response::error('Invalid status.');
        }

        $pdo = Database::conn();
        $otp = $next === 'Out for Delivery' ? (string) random_int(1000, 9999) : null;

        $stmt = $pdo->prepare("UPDATE orders SET status = ?" . ($otp ? ', delivery_otp = ?' : '') . " WHERE id = ?");
        $otp ? $stmt->execute([$next, $otp, $id]) : $stmt->execute([$next, $id]);

        $this->logStatus($pdo, (int) $id, $next);
        Response::ok();
    }

    /** PUT /api/admin/orders/{id}/confirm-delivery — requires the matching OTP */
    public function confirmDelivery(string $id): void
    {
        Auth::requireAdmin();
        $b = $this->body();
        $pdo = Database::conn();

        $stmt = $pdo->prepare("SELECT delivery_otp FROM orders WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        if (!$row || ($b['otp'] ?? '') !== $row['delivery_otp']) {
            Response::error('Incorrect OTP.');
        }

        $pdo->prepare("UPDATE orders SET status = 'Delivered' WHERE id = ?")->execute([$id]);
        $this->logStatus($pdo, (int) $id, 'Delivered');
        Response::ok();
    }

    /** PUT /api/admin/orders/{id}/ship-delhivery — real AWB creation + manifest via DelhiveryService */
    public function shipDelhivery(string $id): void
    {
        Auth::requireAdmin();
        if (($_ENV['DELHIVERY_ENABLED'] ?? 'false') !== 'true') {
            Response::error('Delhivery shipping is currently turned off.', 503);
        }
        $pdo = Database::conn();

        $stmt = $pdo->prepare("SELECT * FROM orders WHERE id = ?");
        $stmt->execute([$id]);
        $order = $stmt->fetch();
        if (!$order) {
            Response::error('Order not found.', 404);
        }
        if (!empty($order['delhivery_awb'])) {
            Response::error('This order already has a Delhivery AWB.');
        }

        $itemStmt = $pdo->prepare(
            "SELECT oi.product_id, oi.product_name, oi.qty, oi.unit_price, COALESCE(p.weight_grams, 150) AS weight_grams
             FROM order_items oi LEFT JOIN products p ON p.id = oi.product_id WHERE oi.order_id = ?"
        );
        $itemStmt->execute([$id]);
        $items = $itemStmt->fetchAll();

        try {
            $result = (new DelhiveryService())->createAndManifest($order, $items);
        } catch (\Throwable $e) {
            Response::error('Delhivery shipment failed: ' . $e->getMessage(), 502);
        }

        $pdo->prepare(
            "UPDATE orders SET delhivery_sale_order_id = ?, delhivery_awb = ?, delhivery_status = ?, delhivery_synced_at = NOW(), status = IF(status = 'Placed', 'Confirmed', status) WHERE id = ?"
        )->execute([$result['sale_order_id'], $result['awb'], $result['status'], $id]);

        Response::ok(['awb' => $result['awb'], 'sale_order_id' => $result['sale_order_id'], 'status' => $result['status']]);
    }

    /** GET /api/admin/orders/{id}/delhivery-tracking — live transit history for the order's AWB */
    public function trackDelhivery(string $id): void
    {
        Auth::requireAdmin();
        if (($_ENV['DELHIVERY_ENABLED'] ?? 'false') !== 'true') {
            Response::error('Delhivery shipping is currently turned off.', 503);
        }
        $pdo = Database::conn();

        $stmt = $pdo->prepare("SELECT delhivery_awb FROM orders WHERE id = ?");
        $stmt->execute([$id]);
        $awb = $stmt->fetchColumn();
        if (!$awb) {
            Response::error('This order has not been shipped with Delhivery yet.');
        }

        try {
            $tracking = (new DelhiveryService())->trackByAwb($awb);
        } catch (\Throwable $e) {
            Response::error('Could not fetch tracking: ' . $e->getMessage(), 502);
        }

        $pdo->prepare("UPDATE orders SET delhivery_status = ?, delhivery_synced_at = NOW() WHERE id = ?")
            ->execute([$tracking['delivery_status'] ?? null, $id]);

        Response::ok(['awb' => $awb, 'tracking' => $tracking]);
    }

    /** PUT /api/admin/orders/{id}/cancel */
    public function cancel(string $id): void
    {
        Auth::requireAdmin();
        $pdo = Database::conn();
        $pdo->prepare("UPDATE orders SET status = 'Cancelled' WHERE id = ?")->execute([$id]);
        $this->logStatus($pdo, (int) $id, 'Cancelled');
        Response::ok();
    }

    /** GET /api/admin/sales?from=&to= — stat totals for the Sales panel */
    public function salesStats(): void
    {
        Auth::requireAdmin();
        $pdo = Database::conn();
        $where = [];
        $params = [];
        if (!empty($_GET['from'])) {
            $where[] = 'DATE(placed_at) >= ?';
            $params[] = $_GET['from'];
        }
        if (!empty($_GET['to'])) {
            $where[] = 'DATE(placed_at) <= ?';
            $params[] = $_GET['to'];
        }
        $sql = "SELECT COUNT(*) AS orders_count, COALESCE(SUM(total_amount),0) AS revenue FROM orders";
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        $avg = $row['orders_count'] > 0 ? round($row['revenue'] / $row['orders_count']) : 0;

        Response::ok([
            'orders' => (int) $row['orders_count'],
            'revenue' => (float) $row['revenue'],
            'average' => (float) $avg,
        ]);
    }
}
