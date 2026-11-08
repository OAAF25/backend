<?php
namespace App\Controllers;

use App\Database;
use App\Response;
use App\Middleware\Auth;
use App\Services\DelhiveryService;
use App\Services\RazorpayService;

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

    /** POST /api/payments/razorpay/order — creates the Razorpay order for the cart total and remembers it server-side for verification at checkout */
    public function createRazorpayOrder(): void
    {
        $userId = Auth::requireUser();
        $b = $this->body();
        $items = $b['items'] ?? [];
        if (!$items) {
            Response::error('Your cart is empty.');
        }

        $total = 0;
        foreach ($items as $it) {
            $total += ($it['price'] * $it['qty']);
        }

        try {
            $order = (new RazorpayService())->createOrder($total, 'OAA-' . time() . '-' . $userId);
        } catch (\Throwable $e) {
            Response::error('Could not start payment. Please try again.', 502);
        }

        // Remembered here (not trusted from the client) so store() can cross-check
        // the signed amount actually matches this cart before creating the order.
        Auth::start();
        $_SESSION['pending_razorpay'] = [
            'order_id' => $order['id'],
            'amount' => $total,
            'user_id' => $userId,
        ];

        Response::ok([
            'order_id' => $order['id'],
            'amount' => $order['amount'],
            'key_id' => $_ENV['RAZORPAY_KEY_ID'] ?? '',
        ]);
    }

    /** POST /api/orders — place an order from the cart payload the client sends */
    public function store(): void
    {
        $userId = Auth::requireUser();
        $b = $this->body();
        $items = $b['items'] ?? [];
        $address = $b['address'] ?? [];
        $paymentMethod = $b['payment_method'] ?? 'COD';

        if (!$items) {
            Response::error('Your cart is empty.');
        }

        $total = 0;
        foreach ($items as $it) {
            $total += ($it['price'] * $it['qty']);
        }

        $razorpayOrderId = null;
        $razorpayPaymentId = null;

        if ($paymentMethod === 'Razorpay') {
            $rOrderId = $b['razorpay_order_id'] ?? '';
            $rPaymentId = $b['razorpay_payment_id'] ?? '';
            $rSignature = $b['razorpay_signature'] ?? '';
            if (!$rOrderId || !$rPaymentId || !$rSignature) {
                Response::error('Payment was not completed.');
            }

            Auth::start();
            $pending = $_SESSION['pending_razorpay'] ?? null;
            if (
                !$pending || $pending['order_id'] !== $rOrderId || $pending['user_id'] !== $userId
                || abs($pending['amount'] - $total) > 0.01
            ) {
                Response::error('This payment does not match your cart. Please try checking out again.');
            }

            if (!(new RazorpayService())->verifyPayment($rOrderId, $rPaymentId, $rSignature)) {
                Response::error('Payment verification failed.');
            }

            unset($_SESSION['pending_razorpay']);
            $razorpayOrderId = $rOrderId;
            $razorpayPaymentId = $rPaymentId;
        }

        $pdo = Database::conn();
        $pdo->beginTransaction();

        try {
            $stmt = $pdo->prepare(
                "INSERT INTO orders (order_code, user_id, total_amount, payment_method, razorpay_order_id, razorpay_payment_id, address_name, address_phone, address_line, address_city, address_pin)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $code = $this->orderCode();
            $stmt->execute([
                $code, $userId, $total, $paymentMethod, $razorpayOrderId, $razorpayPaymentId,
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
            unset($o['refund_error']); // raw Razorpay error text — admin/merchant debugging detail only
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
        unset($order['refund_error']); // raw Razorpay error text — admin/merchant debugging detail only
        Response::ok(['order' => $order]);
    }

    /** PUT /api/orders/{code}/cancel — a customer cancelling their own order, only while it's still safe to (before it ships) */
    public function myCancel(string $code): void
    {
        $userId = Auth::requireUser();
        $pdo = Database::conn();
        $stmt = $pdo->prepare("SELECT id, status, payment_method, razorpay_payment_id, refund_id FROM orders WHERE order_code = ? AND user_id = ?");
        $stmt->execute([$code, $userId]);
        $order = $stmt->fetch();
        if (!$order) {
            Response::error('Order not found.', 404);
        }
        if (!in_array($order['status'], ['Placed', 'Confirmed'], true)) {
            Response::error('This order can no longer be cancelled — it has already shipped.');
        }

        $pdo->prepare("UPDATE orders SET status = 'Cancelled' WHERE id = ?")->execute([$order['id']]);
        $this->logStatus($pdo, (int) $order['id'], 'Cancelled');

        $refund = $this->refundIfPaid($pdo, $order);
        // The customer only ever sees a generic outcome — refundIfPaid()'s
        // message carries the raw Razorpay error text, which is merchant/
        // admin-facing debugging detail (account balance, dashboard links,
        // etc.) and must never reach the customer.
        $customerMessage = $refund['refunded']
            ? 'Refund initiated — it will reflect in 5-7 business days.'
            : 'Your order has been cancelled.';
        Response::ok(['refunded' => $refund['refunded'], 'refund_message' => $customerMessage]);
    }

    /**
     * Refunds a Razorpay payment on cancellation, in full, if one exists and
     * hasn't already been refunded. Never blocks the cancellation itself —
     * if the refund call fails, the order still ends up Cancelled and the
     * caller is told so they can follow up manually.
     */
    private function refundIfPaid(\PDO $pdo, array $order): array
    {
        if ($order['payment_method'] !== 'Razorpay' || !$order['razorpay_payment_id'] || $order['refund_id']) {
            return ['refunded' => false, 'message' => null];
        }

        try {
            $refund = (new RazorpayService())->refundPayment($order['razorpay_payment_id']);
            $pdo->prepare("UPDATE orders SET refund_id = ?, refund_status = ?, refund_error = NULL WHERE id = ?")
                ->execute([$refund['id'], $refund['status'], $order['id']]);
            return ['refunded' => true, 'message' => 'Refund initiated — it will reflect in 5-7 business days.'];
        } catch (\Throwable $e) {
            $pdo->prepare("UPDATE orders SET refund_status = 'failed', refund_error = ? WHERE id = ?")
                ->execute([substr($e->getMessage(), 0, 255), $order['id']]);
            return ['refunded' => false, 'message' => 'The order was cancelled, but the automatic refund failed: ' . $e->getMessage()];
        }
    }

    /** PUT /api/admin/orders/{id}/retry-refund — manually retries a failed automatic refund */
    public function retryRefund(string $id): void
    {
        Auth::requireAdmin();
        $pdo = Database::conn();
        $stmt = $pdo->prepare("SELECT id, payment_method, razorpay_payment_id, refund_id FROM orders WHERE id = ?");
        $stmt->execute([$id]);
        $order = $stmt->fetch();
        if (!$order) {
            Response::error('Order not found.', 404);
        }
        if ($order['refund_id']) {
            Response::error('This order has already been refunded.');
        }

        $refund = $this->refundIfPaid($pdo, $order);
        Response::ok(['refunded' => $refund['refunded'], 'refund_message' => $refund['message']]);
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

        $stmt = $pdo->prepare("SELECT id, payment_method, razorpay_payment_id, refund_id FROM orders WHERE id = ?");
        $stmt->execute([$id]);
        $order = $stmt->fetch();
        if (!$order) {
            Response::error('Order not found.', 404);
        }

        $pdo->prepare("UPDATE orders SET status = 'Cancelled' WHERE id = ?")->execute([$id]);
        $this->logStatus($pdo, (int) $id, 'Cancelled');

        $refund = $this->refundIfPaid($pdo, $order);
        Response::ok(['refunded' => $refund['refunded'], 'refund_message' => $refund['message']]);
    }

    /**
     * PUT /api/admin/orders/{id}/restore — un-cancels an order, restoring it
     * to whatever status it was in right before it was cancelled. Blocked
     * once a refund has actually gone through, since there's no way to
     * un-refund the money — the order would be "active" with no payment
     * behind it.
     */
    public function restore(string $id): void
    {
        Auth::requireAdmin();
        $pdo = Database::conn();

        $stmt = $pdo->prepare("SELECT id, status, refund_id FROM orders WHERE id = ?");
        $stmt->execute([$id]);
        $order = $stmt->fetch();
        if (!$order) {
            Response::error('Order not found.', 404);
        }
        if ($order['status'] !== 'Cancelled') {
            Response::error('Only a cancelled order can be restored.');
        }
        if ($order['refund_id']) {
            Response::error('This order was already refunded — restoring it would leave it active with no payment behind it. Place a new order instead.');
        }

        $prevStmt = $pdo->prepare(
            "SELECT status FROM order_status_history WHERE order_id = ? AND status != 'Cancelled' ORDER BY id DESC LIMIT 1"
        );
        $prevStmt->execute([$id]);
        $restoredStatus = $prevStmt->fetchColumn() ?: 'Placed';

        $pdo->prepare("UPDATE orders SET status = ?, refund_status = NULL, refund_error = NULL WHERE id = ?")
            ->execute([$restoredStatus, $id]);
        $this->logStatus($pdo, (int) $id, $restoredStatus);

        Response::ok(['status' => $restoredStatus]);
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
