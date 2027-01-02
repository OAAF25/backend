<?php
namespace App\Controllers;

use App\Database;
use App\Response;
use App\Middleware\Auth;
use App\Middleware\RateLimiter;
use App\Services\DelhiveryService;
use App\Services\RazorpayService;
use App\Services\EmailService;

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

    /** Required-field + length checks matching the orders table's address_* VARCHAR widths. */
    private function validateAddress(array $address): void
    {
        $fields = [
            'name' => 120, 'phone' => 20, 'line' => 255, 'city' => 100, 'state' => 100, 'pin' => 10,
        ];
        foreach ($fields as $key => $maxLen) {
            $value = trim((string) ($address[$key] ?? ''));
            if ($value === '') {
                throw new \RuntimeException('Please fill in all delivery address fields.');
            }
            if (mb_strlen($value) > $maxLen) {
                throw new \RuntimeException("Delivery address field \"{$key}\" is too long.");
            }
        }
    }

    /**
     * Re-prices a client-submitted cart against the database instead of
     * trusting whatever price/name/image the request body carries — those
     * are only ever display data from the browser, not something the
     * server should take as the price to charge. Without this, a tampered
     * request could pay ₹1 for an expensive product. Returns
     * [items, total] with each item's price/name/image/qty replaced by the
     * authoritative product row; throws on an empty cart, a missing
     * product, a hidden product, or an invalid quantity.
     */
    private function pricedItems(array $rawItems): array
    {
        if (!$rawItems) {
            throw new \RuntimeException('Your cart is empty.');
        }
        $pdo = Database::conn();
        $stmt = $pdo->prepare("SELECT id, name, image_url, price, gst_rate, hsn_code, weight_grams FROM products WHERE id = ? AND is_hidden = 0");

        $items = [];
        $total = 0.0;
        foreach ($rawItems as $raw) {
            $productId = (int) ($raw['product_id'] ?? 0);
            $qty = (int) ($raw['qty'] ?? 0);
            if ($productId <= 0 || $qty < 1 || $qty > 500) {
                throw new \RuntimeException('Invalid item in cart.');
            }
            $stmt->execute([$productId]);
            $product = $stmt->fetch();
            if (!$product) {
                throw new \RuntimeException('One of the items in your cart is no longer available.');
            }
            $price = (float) $product['price'];
            $items[] = [
                'product_id' => (int) $product['id'],
                'name' => $product['name'],
                'image' => $product['image_url'],
                'qty' => $qty,
                'price' => $price,
                'gst_rate' => (float) $product['gst_rate'],
                'hsn_code' => $product['hsn_code'],
                'weight_grams' => (int) $product['weight_grams'],
            ];
            $total += $price * $qty;
        }
        return [$items, $total];
    }

    /** Total parcel weight for a priced cart, matching DelhiveryService's own floor of 50g for an empty/near-zero cart. */
    private function cartWeightGrams(array $items): int
    {
        $grams = 0;
        foreach ($items as $it) {
            $grams += (int) ($it['weight_grams'] ?? 150) * (int) $it['qty'];
        }
        return max($grams, 50);
    }

    /** Case/whitespace-insensitive state match — buyer's typed state vs. the business's registered state. */
    private function sameState(string $a, string $b): bool
    {
        return strtolower(trim($a)) === strtolower(trim($b));
    }

    /**
     * Frees a first-100 promo slot back up when an order that claimed one is
     * cancelled, so the spot becomes available to the next customer again.
     * Must be called inside an already-open transaction on $pdo.
     */
    private function releasePromoSlot(\PDO $pdo): void
    {
        $pdo->prepare("SELECT claimed_count FROM promo_counters WHERE promo_key = 'first100' FOR UPDATE")->execute();
        $pdo->prepare("UPDATE promo_counters SET claimed_count = GREATEST(claimed_count - 1, 0) WHERE promo_key = 'first100'")->execute();
    }

    /** Flat delivery fee for subtotals under the free-delivery threshold — applies to everyone, permanently. */
    private const FREE_DELIVERY_THRESHOLD = 1499.0;
    private const DELIVERY_FEE = 49.0;
    private const FIRST100_DISCOUNT_RATE = 0.10;

    /**
     * The real delivery charge for this cart. Below the free-delivery
     * threshold it's always free regardless of courier cost (the seller
     * absorbs it, same as before this existed). Above that, once Delhivery
     * is actually switched on (DELHIVERY_ENABLED=true) and we have a
     * destination pincode, it's a live Surface/Express quote for the cart's
     * real weight; otherwise it falls back to the flat fee — either because
     * Delhivery isn't live yet, or because the live lookup itself failed
     * (unserviceable pincode, courier API down), in which case we still let
     * the order through rather than blocking checkout over a transient
     * courier-API failure.
     */
    private function resolveDeliveryFee(array $items, float $itemsSubtotal, string $destPin, string $paymentMethod, string $shippingMode): float
    {
        if ($itemsSubtotal >= self::FREE_DELIVERY_THRESHOLD) {
            return 0.0;
        }
        if (($_ENV['DELHIVERY_ENABLED'] ?? 'false') !== 'true' || $destPin === '') {
            return self::DELIVERY_FEE;
        }
        try {
            $weight = $this->cartWeightGrams($items);
            $rate = (new DelhiveryService())->getRate($destPin, $weight, $shippingMode, $paymentMethod);
            return $rate['fee'];
        } catch (\Throwable $e) {
            return self::DELIVERY_FEE;
        }
    }

    /**
     * Computes the delivery fee, the first-100-orders discount (claimed
     * atomically via a row lock on promo_counters, held for the rest of the
     * caller's transaction so concurrent checkouts can never claim more
     * than 100 slots between them), and real per-line GST — each item's own
     * gst_rate applied to its taxable value *after* its share of the promo
     * discount, split into CGST+SGST (buyer and business in the same
     * state) or IGST (different states), the same way a real invoice would
     * itemise it. If BUSINESS_GSTIN isn't configured yet, GST is left at
     * zero everywhere rather than guessing a rate/registration.
     *
     * Must be called inside an already-open transaction on $pdo.
     */
    private function priceOrder(
        \PDO $pdo, array $items, float $itemsSubtotal, string $buyerState,
        string $destPin = '', string $paymentMethod = 'COD', string $shippingMode = 'Surface'
    ): array {
        $deliveryFee = $this->resolveDeliveryFee($items, $itemsSubtotal, $destPin, $paymentMethod, $shippingMode);

        $stmt = $pdo->prepare("SELECT claimed_count, limit_count FROM promo_counters WHERE promo_key = 'first100' FOR UPDATE");
        $stmt->execute();
        $counter = $stmt->fetch();

        $claimed = false;
        if ($counter && (int) $counter['claimed_count'] < (int) $counter['limit_count']) {
            $pdo->prepare("UPDATE promo_counters SET claimed_count = claimed_count + 1 WHERE promo_key = 'first100'")->execute();
            $claimed = true;
        }

        $discount = $claimed ? round($itemsSubtotal * self::FIRST100_DISCOUNT_RATE, 2) : 0.0;
        $discountRatio = $itemsSubtotal > 0 ? $discount / $itemsSubtotal : 0.0;

        $gstin = trim((string) ($_ENV['BUSINESS_GSTIN'] ?? ''));
        $sellerState = trim((string) ($_ENV['BUSINESS_STATE'] ?? ''));
        $gstConfigured = $gstin !== '' && $sellerState !== '';
        $intraState = $gstConfigured && $this->sameState($sellerState, $buyerState);

        $taxableValue = 0.0;
        $cgstTotal = 0.0;
        $sgstTotal = 0.0;
        $igstTotal = 0.0;
        $pricedItemsOut = [];

        foreach ($items as $item) {
            $lineGross = $item['price'] * $item['qty'];
            $lineDiscount = round($lineGross * $discountRatio, 2);
            $lineTaxable = round($lineGross - $lineDiscount, 2);
            $lineGst = 0.0;
            $lineCgst = 0.0;
            $lineSgst = 0.0;
            $lineIgst = 0.0;

            if ($gstConfigured) {
                $lineGst = round($lineTaxable * ($item['gst_rate'] / 100), 2);
                if ($intraState) {
                    $lineCgst = round($lineGst / 2, 2);
                    $lineSgst = round($lineGst - $lineCgst, 2);
                } else {
                    $lineIgst = $lineGst;
                }
            }

            $taxableValue += $lineTaxable;
            $cgstTotal += $lineCgst;
            $sgstTotal += $lineSgst;
            $igstTotal += $lineIgst;

            $pricedItemsOut[] = $item + [
                'taxable_value' => $lineTaxable,
                'cgst_amount' => $lineCgst,
                'sgst_amount' => $lineSgst,
                'igst_amount' => $lineIgst,
            ];
        }

        $gstAmount = round($cgstTotal + $sgstTotal + $igstTotal, 2);
        $total = round($taxableValue + $gstAmount + $deliveryFee, 2);

        return [
            'items' => $pricedItemsOut,
            'delivery_fee' => $deliveryFee,
            'shipping_mode' => $shippingMode,
            'discount_amount' => $discount,
            'promo_claimed' => $claimed,
            'taxable_value' => round($taxableValue, 2),
            'cgst_total' => round($cgstTotal, 2),
            'sgst_total' => round($sgstTotal, 2),
            'igst_total' => round($igstTotal, 2),
            'gst_amount' => $gstAmount,
            'seller_gstin' => $gstConfigured ? $gstin : null,
            'total' => $total,
        ];
    }

    /** GET /api/promo/first100 — public counter for the homepage/cart banner. */
    public function promoStatus(): void
    {
        $pdo = Database::conn();
        $stmt = $pdo->prepare("SELECT claimed_count, limit_count FROM promo_counters WHERE promo_key = 'first100'");
        $stmt->execute();
        $row = $stmt->fetch();
        $claimed = $row ? (int) $row['claimed_count'] : 0;
        $limit = $row ? (int) $row['limit_count'] : 100;
        Response::ok([
            'claimed' => $claimed,
            'limit' => $limit,
            'remaining' => max(0, $limit - $claimed),
            'active' => $claimed < $limit,
            'free_delivery_threshold' => self::FREE_DELIVERY_THRESHOLD,
            'delivery_fee' => self::DELIVERY_FEE,
            'gst_configured' => trim((string) ($_ENV['BUSINESS_GSTIN'] ?? '')) !== '',
            'business_state' => trim((string) ($_ENV['BUSINESS_STATE'] ?? '')),
        ]);
    }

    private function sanitizeShippingMode($mode): string
    {
        return $mode === 'Express' ? 'Express' : 'Surface';
    }

    /**
     * POST /api/shipping/quote — live Surface + Express delivery quotes for
     * the cart's real weight and a destination pincode, used by the Cart
     * page to show a price per mode before checkout. If Delhivery isn't
     * switched on yet, just reports the existing flat fee instead (no mode
     * choice) so the cart UI still works unchanged in the meantime.
     */
    public function quoteShipping(): void
    {
        $b = $this->body();
        $pin = preg_replace('/\D/', '', (string) ($b['pin'] ?? ''));
        $paymentMethod = ($b['payment_method'] ?? 'COD') === 'Razorpay' ? 'Razorpay' : 'COD';

        try {
            [$items, $total] = $this->pricedItems($b['items'] ?? []);
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage());
        }

        if ($total >= self::FREE_DELIVERY_THRESHOLD) {
            Response::ok(['live' => false, 'modes' => [], 'flat_fee' => 0.0]);
            return;
        }
        if (($_ENV['DELHIVERY_ENABLED'] ?? 'false') !== 'true') {
            Response::ok(['live' => false, 'modes' => [], 'flat_fee' => self::DELIVERY_FEE]);
            return;
        }
        if (strlen($pin) !== 6) {
            Response::error('Enter a valid 6-digit delivery pincode.');
        }

        $weight = $this->cartWeightGrams($items);
        try {
            $rates = (new DelhiveryService())->getRates($pin, $weight, $paymentMethod);
        } catch (\Throwable $e) {
            Response::ok(['live' => false, 'modes' => [], 'flat_fee' => self::DELIVERY_FEE]);
            return;
        }
        if (!$rates) {
            Response::ok(['live' => false, 'modes' => [], 'flat_fee' => self::DELIVERY_FEE, 'unserviceable' => true]);
            return;
        }

        Response::ok(['live' => true, 'modes' => $rates, 'weight_grams' => $weight]);
    }

    /**
     * POST /api/payments/razorpay/order — creates the Razorpay order for the
     * cart total and persists the full pending order (items + address) in
     * `pending_razorpay_orders`, keyed by the Razorpay order id. This is the
     * one source of truth both the client's post-payment callback AND the
     * webhook use to actually create the order — neither has to be trusted
     * to resend the cart/address correctly, and the webhook has no session
     * to read from anyway (it's a server-to-server call from Razorpay, not
     * a browser request).
     */
    public function createRazorpayOrder(): void
    {
        $userId = Auth::requireUser();
        $rlKey = RateLimiter::clientKey('razorpay-order');
        RateLimiter::check($rlKey, 20, 600); // 20 payment attempts/10min/IP — blocks card-testing abuse
        RateLimiter::hit($rlKey);

        $b = $this->body();
        $address = $b['address'] ?? [];
        $shippingMode = $this->sanitizeShippingMode($b['shipping_mode'] ?? null);

        try {
            [$items, $total] = $this->pricedItems($b['items'] ?? []);
            $this->validateAddress($address);
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage());
        }

        $pdo = Database::conn();
        $pdo->beginTransaction();
        $pricing = $this->priceOrder($pdo, $items, $total, (string) ($address['state'] ?? ''), (string) ($address['pin'] ?? ''), 'Razorpay', $shippingMode);
        $pdo->commit();

        try {
            $order = (new RazorpayService())->createOrder($pricing['total'], 'OAA-' . time() . '-' . $userId);
        } catch (\Throwable $e) {
            Response::error('Could not start payment. Please try again.', 502);
        }

        $pdo->prepare(
            "INSERT INTO pending_razorpay_orders (razorpay_order_id, user_id, amount, items_subtotal, delivery_fee, shipping_mode, discount_amount, promo_first100, taxable_value, cgst_total, sgst_total, igst_total, gst_amount, items_json, address_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        )->execute([
            $order['id'], $userId, $pricing['total'], $total, $pricing['delivery_fee'], $pricing['shipping_mode'],
            $pricing['discount_amount'], $pricing['promo_claimed'] ? 1 : 0,
            $pricing['taxable_value'], $pricing['cgst_total'], $pricing['sgst_total'], $pricing['igst_total'], $pricing['gst_amount'],
            json_encode($pricing['items']), json_encode($address),
        ]);

        Response::ok([
            'order_id' => $order['id'],
            'amount' => $order['amount'],
            'key_id' => $_ENV['RAZORPAY_KEY_ID'] ?? '',
            'items_subtotal' => $total,
            'delivery_fee' => $pricing['delivery_fee'],
            'shipping_mode' => $pricing['shipping_mode'],
            'discount_amount' => $pricing['discount_amount'],
            'promo_first100' => $pricing['promo_claimed'],
            'taxable_value' => $pricing['taxable_value'],
            'cgst_total' => $pricing['cgst_total'],
            'sgst_total' => $pricing['sgst_total'],
            'igst_total' => $pricing['igst_total'],
            'gst_amount' => $pricing['gst_amount'],
        ]);
    }

    /** POST /api/orders — place a COD order directly, or finalize a Razorpay order after payment succeeds */
    public function store(): void
    {
        $userId = Auth::requireUser();
        $rlKey = RateLimiter::clientKey('order-place');
        RateLimiter::check($rlKey, 20, 600); // 20 order placements/10min/IP
        RateLimiter::hit($rlKey);

        $b = $this->body();
        $paymentMethod = $b['payment_method'] ?? 'COD';

        if ($paymentMethod === 'Razorpay') {
            $rOrderId = $b['razorpay_order_id'] ?? '';
            $rPaymentId = $b['razorpay_payment_id'] ?? '';
            $rSignature = $b['razorpay_signature'] ?? '';
            if (!$rOrderId || !$rPaymentId || !$rSignature) {
                Response::error('Payment was not completed.');
            }
            if (!(new RazorpayService())->verifyPayment($rOrderId, $rPaymentId, $rSignature)) {
                Response::error('Payment verification failed.');
            }

            $result = $this->finalizeRazorpayOrder($rOrderId, $rPaymentId, $userId);
            if (!$result) {
                Response::error('This payment does not match your cart, or was already processed.');
            }
            Response::ok($result);
            return;
        }

        $address = $b['address'] ?? [];
        $shippingMode = $this->sanitizeShippingMode($b['shipping_mode'] ?? null);

        try {
            [$items, $total] = $this->pricedItems($b['items'] ?? []);
            $this->validateAddress($address);
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage());
        }

        try {
            $result = $this->createOrderRow($userId, $items, $address, $total, 'COD', null, null, null, $shippingMode);
            Response::ok($result);
        } catch (\Throwable $e) {
            Response::error('Could not place the order. Please try again.', 500);
        }
    }

    /**
     * Creates the real order from whatever was stashed in
     * pending_razorpay_orders for this Razorpay order id — the one place
     * both store() (client callback) and webhook() (Razorpay's server
     * calling us directly) funnel through, so an order is created exactly
     * once no matter which arrives first, or if only one ever arrives.
     *
     * Returns null if there's nothing to do: either this payment doesn't
     * belong to the given user (store() path only — $userId is null from
     * the webhook, which skips that check), or it was already finalized by
     * the other path, in which case the already-existing order is returned
     * instead of creating a duplicate.
     */
    private function finalizeRazorpayOrder(string $razorpayOrderId, string $razorpayPaymentId, ?int $userId): ?array
    {
        $pdo = Database::conn();

        $stmt = $pdo->prepare("SELECT * FROM pending_razorpay_orders WHERE razorpay_order_id = ?");
        $stmt->execute([$razorpayOrderId]);
        $pending = $stmt->fetch();

        if (!$pending) {
            // Either never existed, or already claimed by the other path —
            // if an order already exists for this payment, this is just a
            // second, redundant confirmation (webhook arriving after the
            // client already finished, or vice versa). Return it as success
            // rather than erroring, so Razorpay's webhook retry logic and
            // the client don't see a false failure.
            $existing = $pdo->prepare("SELECT id, order_code FROM orders WHERE razorpay_order_id = ?");
            $existing->execute([$razorpayOrderId]);
            $order = $existing->fetch();
            return $order ? ['order_id' => $order['id'], 'order_code' => $order['order_code']] : null;
        }

        if ($userId !== null && (int) $pending['user_id'] !== $userId) {
            return null; // doesn't belong to the caller
        }

        // Claim it: delete first. If this fails to find a row (deleted by a
        // concurrent request in the moment between our SELECT and here),
        // we've lost the race — fall back to the "already exists?" check.
        $claim = $pdo->prepare("DELETE FROM pending_razorpay_orders WHERE razorpay_order_id = ?");
        $claim->execute([$razorpayOrderId]);
        if ($claim->rowCount() === 0) {
            $existing = $pdo->prepare("SELECT id, order_code FROM orders WHERE razorpay_order_id = ?");
            $existing->execute([$razorpayOrderId]);
            $order = $existing->fetch();
            return $order ? ['order_id' => $order['id'], 'order_code' => $order['order_code']] : null;
        }

        $items = json_decode($pending['items_json'], true) ?? [];
        $address = json_decode($pending['address_json'], true) ?? [];
        $pricing = [
            'items' => $items,
            'delivery_fee' => (float) $pending['delivery_fee'],
            'shipping_mode' => $this->sanitizeShippingMode($pending['shipping_mode'] ?? null),
            'discount_amount' => (float) $pending['discount_amount'],
            'promo_claimed' => (bool) $pending['promo_first100'],
            'taxable_value' => (float) $pending['taxable_value'],
            'cgst_total' => (float) $pending['cgst_total'],
            'sgst_total' => (float) $pending['sgst_total'],
            'igst_total' => (float) $pending['igst_total'],
            'gst_amount' => (float) $pending['gst_amount'],
            'seller_gstin' => trim((string) ($_ENV['BUSINESS_GSTIN'] ?? '')) ?: null,
            'total' => (float) $pending['amount'],
        ];

        try {
            return $this->createOrderRow(
                (int) $pending['user_id'], $items, $address, (float) $pending['items_subtotal'],
                'Razorpay', $razorpayOrderId, $razorpayPaymentId, $pricing
            );
        } catch (\Throwable $e) {
            // orders.razorpay_order_id is UNIQUE — if a concurrent request
            // won this exact race, this insert fails here instead; treat it
            // the same way, as an already-finalized success.
            $existing = $pdo->prepare("SELECT id, order_code FROM orders WHERE razorpay_order_id = ?");
            $existing->execute([$razorpayOrderId]);
            $order = $existing->fetch();
            return $order ? ['order_id' => $order['id'], 'order_code' => $order['order_code']] : null;
        }
    }

    /**
     * Shared by the COD path and both Razorpay finalization paths — inserts
     * the order + its items + 'Placed' history in one transaction.
     *
     * $itemsSubtotal is the raw cart total before delivery fee/discount. If
     * $pricing is null (COD — nothing was claimed yet), the first-100 slot
     * is claimed and priced here, inside this transaction. If $pricing is
     * given (Razorpay — already claimed and charged at order-creation
     * time), it's used as-is so the order matches what was actually charged.
     */
    private function createOrderRow(
        int $userId, array $items, array $address, float $itemsSubtotal,
        string $paymentMethod, ?string $razorpayOrderId, ?string $razorpayPaymentId,
        ?array $pricing = null, string $shippingMode = 'Surface'
    ): array {
        $pdo = Database::conn();
        $pdo->beginTransaction();
        try {
            if ($pricing === null) {
                $pricing = $this->priceOrder($pdo, $items, $itemsSubtotal, (string) ($address['state'] ?? ''), (string) ($address['pin'] ?? ''), $paymentMethod, $shippingMode);
            }
            $total = $pricing['total'];
            $pricedItems = $pricing['items'] ?? $items;

            $stmt = $pdo->prepare(
                "INSERT INTO orders (order_code, user_id, total_amount, items_subtotal, delivery_fee, shipping_mode, discount_amount, promo_first100, taxable_value, cgst_total, sgst_total, igst_total, gst_amount, seller_gstin, payment_method, razorpay_order_id, razorpay_payment_id, address_name, address_phone, address_line, address_city, address_state, address_pin)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $code = $this->orderCode();
            $stmt->execute([
                $code, $userId, $total, $itemsSubtotal, $pricing['delivery_fee'], $pricing['shipping_mode'] ?? $shippingMode, $pricing['discount_amount'],
                $pricing['promo_claimed'] ? 1 : 0, $pricing['taxable_value'], $pricing['cgst_total'],
                $pricing['sgst_total'], $pricing['igst_total'], $pricing['gst_amount'], $pricing['seller_gstin'] ?? null,
                $paymentMethod, $razorpayOrderId, $razorpayPaymentId,
                $address['name'] ?? '', $address['phone'] ?? '', $address['line'] ?? '',
                $address['city'] ?? '', $address['state'] ?? '', $address['pin'] ?? '',
            ]);
            $orderId = (int) $pdo->lastInsertId();

            $itemStmt = $pdo->prepare(
                "INSERT INTO order_items (order_id, product_id, product_name, product_image, qty, unit_price, gst_rate, hsn_code, line_total, taxable_value, cgst_amount, sgst_amount, igst_amount)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            foreach ($pricedItems as $it) {
                $itemStmt->execute([
                    $orderId, $it['product_id'] ?? null, $it['name'] ?? '', $it['image'] ?? null,
                    $it['qty'], $it['price'], $it['gst_rate'] ?? 0, $it['hsn_code'] ?? null, $it['price'] * $it['qty'],
                    $it['taxable_value'] ?? 0, $it['cgst_amount'] ?? 0, $it['sgst_amount'] ?? 0, $it['igst_amount'] ?? 0,
                ]);
            }

            $this->logStatus($pdo, $orderId, 'Placed');
            $pdo->commit();

            $user = $pdo->prepare("SELECT name, email FROM users WHERE id = ?");
            $user->execute([$userId]);
            if ($u = $user->fetch()) {
                (new EmailService())->sendOrderPlaced($u['email'], $u['name'], $code, $total);
            }

            return ['order_id' => $orderId, 'order_code' => $code];
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * POST /api/webhooks/razorpay — Razorpay calls this directly (not the
     * browser), so there's no session/CSRF here; trust is established
     * purely by verifying the request's HMAC signature against the webhook
     * secret instead (see RazorpayService::verifyWebhookSignature). This
     * closes the gap where a customer's browser crashes/closes right after
     * paying but before our own client-side callback can run — Razorpay
     * still tells us the payment succeeded, independently of the browser.
     */
    public function webhook(): void
    {
        // Generous IP-based cap — Razorpay's own retries won't come close
        // to this, it just stops the endpoint being flooded by someone else.
        $rlKey = RateLimiter::clientKey('razorpay-webhook');
        RateLimiter::check($rlKey, 120, 60);
        RateLimiter::hit($rlKey);

        $rawBody = file_get_contents('php://input');
        $signature = $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '';

        if (!$signature || !RazorpayService::verifyWebhookSignature($rawBody, $signature)) {
            Response::error('Invalid signature.', 400);
        }

        $payload = json_decode($rawBody, true) ?? [];
        $event = $payload['event'] ?? '';

        // payment.captured is the reliable "money has actually arrived"
        // signal; order.paid fires around the same time but payment.captured
        // is what Razorpay's own docs recommend keying off for this.
        if ($event === 'payment.captured') {
            $payment = $payload['payload']['payment']['entity'] ?? [];
            $razorpayOrderId = $payment['order_id'] ?? '';
            $razorpayPaymentId = $payment['id'] ?? '';
            if ($razorpayOrderId && $razorpayPaymentId) {
                $this->finalizeRazorpayOrder($razorpayOrderId, $razorpayPaymentId, null);
            }
        }

        // Always 200 on a verified request — Razorpay retries non-2xx
        // responses, which would just repeat the same (already-idempotent)
        // work for no benefit.
        Response::ok();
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

        // So the frontend can hide the Return/Exchange button once the
        // 7-day window has actually closed, instead of only finding out
        // when the request itself gets rejected.
        $order['return_window_open'] = false;
        $order['delivered_at'] = null;
        if ($order['status'] === 'Delivered') {
            $deliveredAt = $pdo->prepare(
                "SELECT changed_at FROM order_status_history WHERE order_id = ? AND status = 'Delivered' ORDER BY changed_at DESC LIMIT 1"
            );
            $deliveredAt->execute([$order['id']]);
            $deliveredAt = $deliveredAt->fetch()['changed_at'] ?? null;
            $order['delivered_at'] = $deliveredAt;
            $order['return_window_open'] = $deliveredAt && (time() - strtotime($deliveredAt)) <= 7 * 86400;
        }

        Response::ok(['order' => $order]);
    }

    /** PUT /api/orders/{code}/cancel — a customer cancelling their own order, only while it's still safe to (before it ships) */
    public function myCancel(string $code): void
    {
        $userId = Auth::requireUser();
        $rlKey = RateLimiter::clientKey('order-cancel');
        RateLimiter::check($rlKey, 10, 3600); // 10 cancellations/hour/IP
        RateLimiter::hit($rlKey);

        $pdo = Database::conn();
        $stmt = $pdo->prepare("SELECT id, status, payment_method, razorpay_payment_id, refund_id, promo_first100 FROM orders WHERE order_code = ? AND user_id = ?");
        $stmt->execute([$code, $userId]);
        $order = $stmt->fetch();
        if (!$order) {
            Response::error('Order not found.', 404);
        }
        if ($order['status'] !== 'Placed') {
            Response::error('This order can no longer be cancelled — it has already been confirmed.');
        }

        $pdo->beginTransaction();
        $pdo->prepare("UPDATE orders SET status = 'Cancelled' WHERE id = ?")->execute([$order['id']]);
        $this->logStatus($pdo, (int) $order['id'], 'Cancelled');
        if ($order['promo_first100']) {
            $this->releasePromoSlot($pdo);
        }
        $pdo->commit();

        $refund = $this->refundIfPaid($pdo, $order);
        // The customer only ever sees a generic outcome — refundIfPaid()'s
        // message carries the raw Razorpay error text, which is merchant/
        // admin-facing debugging detail (account balance, dashboard links,
        // etc.) and must never reach the customer.
        $customerMessage = $refund['refunded']
            ? 'Refund initiated — it will reflect in 5-7 business days.'
            : 'Your order has been cancelled.';
        if ($user = $this->customerFor($pdo, (int) $order['id'])) {
            (new EmailService())->sendOrderCancelled($user['email'], $user['name'], $code);
        }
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

    /** {name, email} of the customer who placed order $orderId — null if somehow missing. */
    private function customerFor(\PDO $pdo, int $orderId): ?array
    {
        $stmt = $pdo->prepare("SELECT u.name, u.email FROM orders o JOIN users u ON u.id = o.user_id WHERE o.id = ?");
        $stmt->execute([$orderId]);
        return $stmt->fetch() ?: null;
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

        if ($otp && ($user = $this->customerFor($pdo, (int) $id))) {
            $codeRow = $pdo->prepare("SELECT order_code FROM orders WHERE id = ?");
            $codeRow->execute([$id]);
            $orderCode = $codeRow->fetch()['order_code'] ?? '';
            (new EmailService())->sendOrderOutForDelivery($user['email'], $user['name'], $orderCode, $otp);
        }
        Response::ok();
    }

    /** PUT /api/admin/orders/{id}/confirm-delivery — requires the matching OTP */
    public function confirmDelivery(string $id): void
    {
        Auth::requireAdmin();
        $b = $this->body();
        $pdo = Database::conn();

        $stmt = $pdo->prepare("SELECT delivery_otp, order_code FROM orders WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        if (!$row || ($b['otp'] ?? '') !== $row['delivery_otp']) {
            Response::error('Incorrect OTP.');
        }

        $pdo->prepare("UPDATE orders SET status = 'Delivered' WHERE id = ?")->execute([$id]);
        $this->logStatus($pdo, (int) $id, 'Delivered');

        if ($user = $this->customerFor($pdo, (int) $id)) {
            (new EmailService())->sendOrderDelivered($user['email'], $user['name'], $row['order_code']);
        }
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

    /** GET /api/orders/{code}/delhivery-tracking — same live transit history, scoped to the logged-in customer's own order */
    public function myTrackDelhivery(string $code): void
    {
        $userId = Auth::requireUser();
        if (($_ENV['DELHIVERY_ENABLED'] ?? 'false') !== 'true') {
            Response::error('Delhivery shipping is currently turned off.', 503);
        }
        $pdo = Database::conn();

        $stmt = $pdo->prepare("SELECT id, delhivery_awb FROM orders WHERE order_code = ? AND user_id = ?");
        $stmt->execute([$code, $userId]);
        $order = $stmt->fetch();
        if (!$order || !$order['delhivery_awb']) {
            Response::error('This order has not been shipped with Delhivery yet.');
        }

        try {
            $tracking = (new DelhiveryService())->trackByAwb($order['delhivery_awb']);
        } catch (\Throwable $e) {
            Response::error('Could not fetch tracking: ' . $e->getMessage(), 502);
        }

        $pdo->prepare("UPDATE orders SET delhivery_status = ?, delhivery_synced_at = NOW() WHERE id = ?")
            ->execute([$tracking['delivery_status'] ?? null, $order['id']]);

        Response::ok(['awb' => $order['delhivery_awb'], 'tracking' => $tracking]);
    }

    /** PUT /api/admin/orders/{id}/cancel */
    public function cancel(string $id): void
    {
        Auth::requireAdmin();
        $pdo = Database::conn();

        $stmt = $pdo->prepare("SELECT id, order_code, status, payment_method, razorpay_payment_id, refund_id, promo_first100 FROM orders WHERE id = ?");
        $stmt->execute([$id]);
        $order = $stmt->fetch();
        if (!$order) {
            Response::error('Order not found.', 404);
        }
        if ($order['status'] === 'Cancelled') {
            Response::error('This order is already cancelled.');
        }

        $pdo->beginTransaction();
        $pdo->prepare("UPDATE orders SET status = 'Cancelled' WHERE id = ?")->execute([$id]);
        $this->logStatus($pdo, (int) $id, 'Cancelled');
        if ($order['promo_first100']) {
            $this->releasePromoSlot($pdo);
        }
        $pdo->commit();

        $refund = $this->refundIfPaid($pdo, $order);
        if ($user = $this->customerFor($pdo, (int) $id)) {
            (new EmailService())->sendOrderCancelled($user['email'], $user['name'], $order['order_code']);
        }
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

        $stmt = $pdo->prepare("SELECT id, status, refund_id, promo_first100 FROM orders WHERE id = ?");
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

        $pdo->beginTransaction();
        $pdo->prepare("UPDATE orders SET status = ?, refund_status = NULL, refund_error = NULL WHERE id = ?")
            ->execute([$restoredStatus, $id]);
        $this->logStatus($pdo, (int) $id, $restoredStatus);
        if ($order['promo_first100']) {
            // Best-effort — the order already carries its original discount either way, so
            // this is just keeping the counter in sync, not re-deciding eligibility.
            $pdo->prepare("UPDATE promo_counters SET claimed_count = claimed_count + 1 WHERE promo_key = 'first100'")->execute();
        }
        $pdo->commit();

        Response::ok(['status' => $restoredStatus]);
    }

    /** GET /api/admin/sales?from=&to= — stat totals for the Sales panel */
    public function salesStats(): void
    {
        Auth::requireAdmin();
        $pdo = Database::conn();
        $where = ["status != 'Cancelled'"];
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
