<?php
namespace App\Controllers;

use App\Database;
use App\Response;
use App\Middleware\Auth;
use App\Middleware\RateLimiter;
use App\Services\RazorpayService;
use App\Services\EmailService;
use App\Services\DelhiveryService;

/**
 * Post-delivery return/exchange requests — separate from order
 * cancellation (OrderController::myCancel), which only applies before
 * delivery. A return/exchange can only be requested within 7 days of the
 * order actually reaching "Delivered", matching the policy the client
 * gave: damaged/defective/incorrect items, verified with photos, refunded
 * to the original payment method where applicable.
 */
class ReturnController
{
    private const REASONS = ['Damaged', 'Defective', 'Incorrect Item', 'Other'];
    private const RETURN_WINDOW_DAYS = 7;

    private function body(): array
    {
        return json_decode(file_get_contents('php://input'), true) ?? [];
    }

    private function deliveredAt(\PDO $pdo, int $orderId): ?string
    {
        $stmt = $pdo->prepare(
            "SELECT changed_at FROM order_status_history WHERE order_id = ? AND status = 'Delivered' ORDER BY changed_at DESC LIMIT 1"
        );
        $stmt->execute([$orderId]);
        $row = $stmt->fetch();
        return $row['changed_at'] ?? null;
    }

    /** POST /api/orders/{code}/returns — customer requests a return or exchange on one item from a delivered order */
    public function store(string $code): void
    {
        $userId = Auth::requireUser();
        $rlKey = RateLimiter::clientKey('return-request');
        RateLimiter::check($rlKey, 10, 3600);
        RateLimiter::hit($rlKey);

        $pdo = Database::conn();
        $stmt = $pdo->prepare("SELECT id, status FROM orders WHERE order_code = ? AND user_id = ?");
        $stmt->execute([$code, $userId]);
        $order = $stmt->fetch();
        if (!$order) {
            Response::error('Order not found.', 404);
        }
        if ($order['status'] !== 'Delivered') {
            Response::error('Returns and exchanges can only be requested after an order is delivered.');
        }

        $deliveredAt = $this->deliveredAt($pdo, (int) $order['id']);
        if (!$deliveredAt || (time() - strtotime($deliveredAt)) > self::RETURN_WINDOW_DAYS * 86400) {
            Response::error('This order is outside the 7-day return/exchange window.');
        }

        $b = $this->body();
        $type = $b['type'] ?? '';
        $itemId = (int) ($b['order_item_id'] ?? 0);
        $reason = $b['reason'] ?? '';
        $description = trim((string) ($b['description'] ?? ''));
        $photos = is_array($b['photos'] ?? null) ? array_values(array_filter($b['photos'])) : [];
        $requestedSize = trim((string) ($b['requested_size'] ?? '')) ?: null;
        $requestedNote = trim((string) ($b['requested_note'] ?? '')) ?: null;

        if (!in_array($type, ['Return', 'Exchange'], true)) {
            Response::error('Please choose Return or Exchange.');
        }
        if (!in_array($reason, self::REASONS, true)) {
            Response::error('Please choose a valid reason.');
        }
        if ($description === '' || mb_strlen($description) > 1000) {
            Response::error('Please describe the issue (up to 1000 characters).');
        }
        if (!$photos) {
            Response::error('Please attach at least one photo of the item.');
        }
        if (count($photos) > 5) {
            Response::error('Please attach no more than 5 photos.');
        }

        $itemStmt = $pdo->prepare("SELECT id, product_name FROM order_items WHERE id = ? AND order_id = ?");
        $itemStmt->execute([$itemId, $order['id']]);
        $item = $itemStmt->fetch();
        if (!$item) {
            Response::error('That item was not found on this order.');
        }

        // Only "Rejected" allows a retry — "Completed" means a Return was
        // already refunded (or an Exchange already fulfilled), so a second
        // request on the same item would double-claim it.
        $dupStmt = $pdo->prepare(
            "SELECT id FROM return_requests WHERE order_item_id = ? AND status IN ('Requested','Approved','Processing','Completed')"
        );
        $dupStmt->execute([$itemId]);
        if ($dupStmt->fetch()) {
            Response::error('A return/exchange request already exists for this item.');
        }

        $pdo->prepare(
            "INSERT INTO return_requests (order_id, order_item_id, user_id, type, reason, description, photos, requested_size, requested_note)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
        )->execute([
            $order['id'], $itemId, $userId, $type, $reason, $description,
            json_encode($photos), $requestedSize, $requestedNote,
        ]);

        $userStmt = $pdo->prepare("SELECT name, email FROM users WHERE id = ?");
        $userStmt->execute([$userId]);
        if ($customer = $userStmt->fetch()) {
            $email = new EmailService();
            $email->sendReturnRequested($customer['email'], $customer['name'], $code, $type, $item['product_name']);
            $adminEmail = $_ENV['ADMIN_EMAIL'] ?? '';
            if ($adminEmail) {
                $email->sendAdminReturnAlert($adminEmail, $code, $type, $item['product_name'], $customer['name']);
            }
        }

        Response::ok(['id' => (int) $pdo->lastInsertId()]);
    }

    /** GET /api/orders/{code}/returns — the logged-in customer's own request(s) for this order */
    public function myList(string $code): void
    {
        $userId = Auth::requireUser();
        $pdo = Database::conn();
        $stmt = $pdo->prepare("SELECT id FROM orders WHERE order_code = ? AND user_id = ?");
        $stmt->execute([$code, $userId]);
        $order = $stmt->fetch();
        if (!$order) {
            Response::error('Order not found.', 404);
        }

        $stmt = $pdo->prepare(
            "SELECT r.*, i.product_name, i.product_image FROM return_requests r
             JOIN order_items i ON i.id = r.order_item_id
             WHERE r.order_id = ? ORDER BY r.created_at DESC"
        );
        $stmt->execute([$order['id']]);
        $requests = $stmt->fetchAll();
        foreach ($requests as &$r) {
            $r['photos'] = json_decode($r['photos'] ?? '[]', true) ?? [];
            unset($r['admin_notes']); // internal-only
        }
        Response::ok(['requests' => $requests]);
    }

    /** GET /api/admin/returns?status=&order_id= */
    public function adminIndex(): void
    {
        Auth::requireAdmin();
        $pdo = Database::conn();
        $status = $_GET['status'] ?? '';
        $orderId = $_GET['order_id'] ?? '';

        $sql = "SELECT r.*, o.order_code, u.name AS customer_name, u.email AS customer_email,
                       o.address_name, o.address_phone, o.address_line, o.address_city, o.address_pin,
                       i.product_name, i.product_image, i.unit_price, i.qty, o.payment_method, o.razorpay_payment_id,
                       (SELECT MAX(h.changed_at) FROM order_status_history h WHERE h.order_id = o.id AND h.status = 'Delivered') AS delivered_at
                FROM return_requests r
                JOIN orders o ON o.id = r.order_id
                JOIN users u ON u.id = r.user_id
                JOIN order_items i ON i.id = r.order_item_id";
        $conditions = [];
        $params = [];
        if ($status !== '') {
            $conditions[] = "r.status = ?";
            $params[] = $status;
        }
        if ($orderId !== '') {
            $conditions[] = "r.order_id = ?";
            $params[] = (int) $orderId;
        }
        if ($conditions) {
            $sql .= " WHERE " . implode(' AND ', $conditions);
        }
        $sql .= " ORDER BY r.created_at DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $requests = $stmt->fetchAll();
        foreach ($requests as &$r) {
            $r['photos'] = json_decode($r['photos'] ?? '[]', true) ?? [];
        }
        Response::ok(['requests' => $requests]);
    }

    /**
     * PUT /api/admin/returns/{id} — admin moves a request through:
     * Requested (submitted) -> Approved (claim accepted, arrange pickup,
     * no money moves yet) -> Processing (item in transit back) ->
     * Completed (item physically received and confirmed — this is the
     * ONLY point a Return's refund fires, back to the original payment
     * method for just that item's line total, not the whole order).
     * Exchange requests never trigger a refund at any step — they're
     * fulfilled manually (new item shipped out), matching what was
     * actually asked for rather than building an automated
     * replacement-order pipeline nobody requested.
     */
    public function adminUpdate(string $id): void
    {
        Auth::requireAdmin();
        $pdo = Database::conn();
        $b = $this->body();
        $status = $b['status'] ?? '';
        $notes = isset($b['admin_notes']) ? trim((string) $b['admin_notes']) : null;

        if (!in_array($status, ['Requested', 'Approved', 'Rejected', 'Processing', 'Completed'], true)) {
            Response::error('Invalid status.');
        }

        $stmt = $pdo->prepare(
            "SELECT r.*, i.unit_price, i.qty, i.product_name, o.payment_method, o.razorpay_payment_id, o.order_code,
                    o.address_name, o.address_phone, o.address_line, o.address_city, o.address_pin,
                    u.name AS customer_name, u.email AS customer_email
             FROM return_requests r
             JOIN order_items i ON i.id = r.order_item_id
             JOIN orders o ON o.id = r.order_id
             JOIN users u ON u.id = r.user_id
             WHERE r.id = ?"
        );
        $stmt->execute([$id]);
        $req = $stmt->fetch();
        if (!$req) {
            Response::error('Request not found.', 404);
        }

        // Refund only fires at "Completed" — i.e. once the admin has
        // physically received the returned item back and confirmed it,
        // not just at "Approved" (reviewing photos / agreeing to accept
        // the claim). Approving only green-lights pickup/return shipping;
        // no money should move until the item is actually back in hand.
        $refundMessage = null;
        if ($status === 'Completed' && $req['type'] === 'Return' && $req['refund_status'] === 'Not Applicable') {
            if ($req['payment_method'] === 'Razorpay' && $req['razorpay_payment_id']) {
                $lineTotal = (float) $req['unit_price'] * (int) $req['qty'];
                try {
                    $refund = (new RazorpayService())->refundPayment($req['razorpay_payment_id'], $lineTotal);
                    $pdo->prepare("UPDATE return_requests SET refund_status = 'Processed' WHERE id = ?")->execute([$id]);
                    $refundMessage = "Refund of ₹{$lineTotal} initiated (ref: {$refund['id']}).";
                } catch (\Throwable $e) {
                    $pdo->prepare("UPDATE return_requests SET refund_status = 'Failed' WHERE id = ?")->execute([$id]);
                    $refundMessage = 'Approved, but the automatic refund failed: ' . $e->getMessage();
                }
            } else {
                $pdo->prepare("UPDATE return_requests SET refund_status = 'Pending' WHERE id = ?")->execute([$id]);
                $refundMessage = 'Approved — this was a Cash on Delivery order, so refund it manually.';
            }
        }

        // Approving a claim is also the moment we book the actual reverse
        // pickup — only once, and only if Delhivery's classic API is
        // configured. A failure here doesn't block the approval itself;
        // it's surfaced so the admin knows to arrange pickup manually.
        $pickupMessage = null;
        if ($status === 'Approved' && !$req['reverse_awb'] && ($_ENV['DELHIVERY_ENABLED'] ?? 'false') === 'true') {
            try {
                $pickup = (new DelhiveryService())->createReversePickup(
                    $req['order_code'],
                    ['product_name' => $req['product_name'], 'qty' => $req['qty'], 'unit_price' => $req['unit_price']],
                    [
                        'name' => $req['address_name'], 'phone' => $req['address_phone'],
                        'line' => $req['address_line'], 'city' => $req['address_city'], 'pin' => $req['address_pin'],
                    ]
                );
                $pdo->prepare("UPDATE return_requests SET reverse_awb = ? WHERE id = ?")->execute([$pickup['awb'], $id]);
                $pickupMessage = "Reverse pickup booked — AWB {$pickup['awb']}.";
            } catch (\Throwable $e) {
                $pdo->prepare("UPDATE return_requests SET reverse_pickup_error = ? WHERE id = ?")
                    ->execute([substr($e->getMessage(), 0, 1000), $id]);
                $pickupMessage = 'Approved, but automatic pickup booking failed — arrange it manually. (' . $e->getMessage() . ')';
            }
        }

        $stmt = $pdo->prepare("UPDATE return_requests SET status = ?, admin_notes = COALESCE(?, admin_notes) WHERE id = ?");
        $stmt->execute([$status, $notes, $id]);

        if ($status !== $req['status']) {
            (new EmailService())->sendReturnStatusUpdate(
                $req['customer_email'], $req['customer_name'], $req['order_code'], $req['type'], $req['product_name'], $status
            );
        }

        Response::ok(['refund_message' => $refundMessage, 'pickup_message' => $pickupMessage]);
    }
}
