<?php
namespace App\Services;

use RuntimeException;

/**
 * Talks to Delhivery through two separate, unrelated integrations:
 *
 * 1. The "DelhiveryOne" MCP server (mcp-client.delhivery.com) — OAuth2
 *    client-credentials auth, JSON-RPC `tools/call`. Used for forward
 *    order creation/manifest/tracking. Confirmed (via Delhivery's own
 *    MCP docs) to NOT support reverse pickup creation at all, at any
 *    point — that's handled by integration #2 instead.
 *
 * 2. Delhivery's older "classic" REST API (track.delhivery.com) — static
 *    `Authorization: Token <...>` auth, confirmed against their official
 *    "RVP QC 3.0" API docs. Used ONLY for reverse pickup creation, which
 *    goes through the same /api/cmu/create.json endpoint as a forward
 *    order, just with payment_mode="Pickup" and the address roles
 *    reversed (the main address is the customer's, picked up FROM;
 *    return_* is this account's own warehouse, picked up TO).
 */
class DelhiveryService
{
    private const TOKEN_CACHE_FILE = __DIR__ . '/../../storage/cache/delhivery_token.json';

    private function env(string $key): string
    {
        $v = $_ENV[$key] ?? '';
        if ($v === '') {
            throw new RuntimeException("Missing required env var: {$key}");
        }
        return $v;
    }

    /** OAuth2 client-credentials token, cached to a file and refreshed ~30s before it actually expires. */
    private function getAccessToken(): string
    {
        if (is_file(self::TOKEN_CACHE_FILE)) {
            $cached = json_decode(file_get_contents(self::TOKEN_CACHE_FILE), true);
            if (is_array($cached) && ($cached['expires_at'] ?? 0) > time() + 30) {
                return $cached['access_token'];
            }
        }

        $authUrl = rtrim($this->env('DELHIVERY_AUTH_URL'), '/')
            . '/realms/' . $this->env('DELHIVERY_REALM') . '/protocol/openid-connect/token';

        $ch = curl_init($authUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_POSTFIELDS => http_build_query([
                'grant_type' => 'client_credentials',
                'client_id' => $this->env('DELHIVERY_CLIENT_ID'),
                'client_secret' => $this->env('DELHIVERY_CLIENT_SECRET'),
            ]),
            CURLOPT_TIMEOUT => 15,
        ]);
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $data = json_decode((string) $body, true);
        if ($status !== 200 || empty($data['access_token'])) {
            throw new RuntimeException('Delhivery auth failed: ' . ($data['error_description'] ?? $body));
        }

        @mkdir(dirname(self::TOKEN_CACHE_FILE), 0775, true);
        file_put_contents(self::TOKEN_CACHE_FILE, json_encode([
            'access_token' => $data['access_token'],
            'expires_at' => time() + (int) ($data['expires_in'] ?? 600),
        ]));

        return $data['access_token'];
    }

    /**
     * Calls one MCP tool via JSON-RPC `tools/call` and returns the decoded
     * business payload. The MCP transport wraps responses as an SSE-style
     * "data: {...}" line even for a single-shot POST — and the actual
     * result is JSON *text* nested inside result.content[0].text.
     */
    private function callTool(string $name, array $arguments): array
    {
        $ch = curl_init($this->env('DELHIVERY_MCP_URL'));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json, text/event-stream',
                'Authorization: Bearer ' . $this->getAccessToken(),
                'x-hq-client-id: ' . $this->env('DELHIVERY_CLIENT_CMS'),
            ],
            CURLOPT_POSTFIELDS => json_encode([
                'jsonrpc' => '2.0',
                'id' => random_int(1, 1000000),
                'method' => 'tools/call',
                'params' => ['name' => $name, 'arguments' => $arguments],
            ]),
            CURLOPT_TIMEOUT => 30,
        ]);
        $raw = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false || $status >= 400) {
            throw new RuntimeException("Delhivery MCP call to {$name} failed (HTTP {$status}).");
        }

        $dataLine = null;
        foreach (explode("\n", $raw) as $line) {
            if (str_starts_with(trim($line), 'data:')) {
                $dataLine = trim(substr(trim($line), 5));
                break;
            }
        }
        $envelope = json_decode($dataLine ?? $raw, true);
        $result = $envelope['result'] ?? null;
        if (!$result) {
            throw new RuntimeException("Delhivery MCP call to {$name}: malformed response.");
        }

        $text = $result['content'][0]['text'] ?? '';
        $payload = json_decode($text, true);

        if (!empty($result['isError'])) {
            throw new RuntimeException("Delhivery MCP call to {$name}: " . $text);
        }

        return is_array($payload) ? $payload : [];
    }

    /**
     * Creates a B2C sale order then immediately manifests it, returning the
     * real sale_order_id + AWB. Maps our `orders` row + `order_items` rows
     * into Delhivery's schema (verified live against the create-sale-order-b2c
     * / manifest-order-b2c tool contracts).
     */
    /** "Dhiraj Gabhane" -> ['Dhiraj', 'Gabhane']; a single word becomes its own last name since the tool requires a non-empty string for both. */
    private function splitName(string $fullName): array
    {
        $parts = preg_split('/\s+/', trim($fullName), 2);
        return [$parts[0] ?? $fullName, $parts[1] ?? ($parts[0] ?? $fullName)];
    }

    public function createAndManifest(array $order, array $items): array
    {
        $weightGrams = 0;
        foreach ($items as $it) {
            $weightGrams += (int) ($it['weight_grams'] ?? 150) * (int) $it['qty'];
        }
        $weightGrams = max($weightGrams, 50);

        [$firstName, $lastName] = $this->splitName((string) $order['address_name']);
        $phone = preg_replace('/\D/', '', (string) $order['address_phone']);

        // The real create-sale-order-b2c schema (confirmed live via this MCP
        // server's own tools/list) is flat — one sku/box per call, no nested
        // shipping_address/items/box_list objects — and always requires the
        // billing_address_* fields even when they're identical to shipping.
        $skuCode = count($items) === 1 ? ('OAA-' . $items[0]['product_id']) : ('OAA-MULTI-' . $order['order_code']);
        $skuName = implode(', ', array_map(fn($it) => $it['product_name'] . ' x' . $it['qty'], $items));
        // Declared value must be the real invoice total (item total incl.
        // tax/discount, plus delivery) the customer actually paid — not the
        // raw per-item price*qty — so the courier label/shipment value
        // matches the tax invoice instead of quietly undercounting it.
        // quantity=1 makes unit_price carry that whole amount cleanly.

        $payload = [
            'channel_id' => $this->env('DELHIVERY_CHANNEL_ID'),
            'source_order_number' => $order['order_code'],
            'facility_id' => $this->env('DELHIVERY_FACILITY_ID'),
            'client_warehouse_uuid' => $this->env('DELHIVERY_WAREHOUSE_UUID'),
            'payment_mode' => $order['payment_method'] === 'COD' ? 'COD' : 'PREPAID',
            'first_name' => $firstName,
            'last_name' => $lastName,
            'phone' => $phone,
            'address_line1' => $order['address_line'],
            'pin_code' => $order['address_pin'],
            'city' => $order['address_city'],
            'state' => $order['address_state'],
            'country' => 'IN',
            'billing_same_as_shipping' => true,
            'billing_address_first_name' => $firstName,
            'billing_address_last_name' => $lastName,
            'billing_address_phone' => $phone,
            'billing_address_address_line1' => $order['address_line'],
            'billing_address_pin_code' => $order['address_pin'],
            'billing_address_state' => $order['address_state'],
            'sku_code' => $skuCode,
            'sku_name' => $skuName,
            'quantity' => 1,
            'unit_price' => (float) $order['total_amount'],
            // Indian B2C retail prices are always tax-inclusive, so this is
            // treated as already-including-tax: Delhivery backs the tax
            // portion out of it for the Subtotal/Tax split on their own
            // invoice, without changing the total — it should keep matching
            // the real amount the customer paid either way.
            'non_taxable' => false,
            'hsn_code' => '4202',
            // Custom tax class created in the Delhivery dashboard: 18% GST,
            // "order item prices are inclusive of taxes by default" per
            // their own UI — matches the comment above.
            'tax_class_code' => 'GST18',
            'weight' => $weightGrams,
            'length' => 15,
            'breadth' => 10,
            'height' => 5,
            'packaging_type' => 'BOX',
            'shipping_mode' => strtoupper($order['shipping_mode'] ?? 'Surface'),
            // Delhivery's tax engine needs to compare the pickup state against
            // the delivery state to decide CGST+SGST (intrastate) vs IGST
            // (interstate) — without the seller's own address/state it can't
            // make that comparison and silently computes zero tax.
            'seller_name' => $this->env('DELHIVERY_PICKUP_LOCATION_NAME'),
            'seller_gst_number' => $this->env('BUSINESS_GSTIN'),
            'seller_address_address_line1' => $this->env('DELHIVERY_RETURN_ADD'),
            'seller_address_pin_code' => $this->env('DELHIVERY_RETURN_PIN'),
            'seller_address_city' => $this->env('DELHIVERY_RETURN_CITY'),
            'seller_address_state' => $this->env('DELHIVERY_RETURN_STATE'),
            'seller_address_country' => 'IN',
        ];
        if ($payload['payment_mode'] === 'COD') {
            $payload['cod_amount'] = (float) $order['total_amount'];
        }

        $created = $this->callTool('create-sale-order-b2c', $payload);
        $saleOrderId = $created['data']['id'] ?? null;
        if (!$saleOrderId) {
            throw new RuntimeException('Delhivery order creation did not return a sale_order_id.');
        }

        $manifested = $this->callTool('manifest-order-b2c', [
            'sale_order_id' => $saleOrderId,
            'selected_fields' => ['id', 'order_number', 'awb_number', 'shipment_status', 'manifest_at'],
        ]);

        $awb = $manifested['data']['awb_number'] ?? $manifested['data']['waybill'] ?? null;
        if (!$awb) {
            throw new RuntimeException('Delhivery manifest did not return an AWB number.');
        }

        return [
            'sale_order_id' => $saleOrderId,
            'awb' => $awb,
            'status' => $manifested['data']['shipment_status'] ?? $manifested['data']['status'] ?? 'MANIFESTED',
        ];
    }

    /** Live transit timeline for an AWB. */
    public function trackByAwb(string $awb): array
    {
        return $this->callTool('get-awb-transit-history', ['awb_number' => $awb]);
    }

    /** Our 'Surface'/'Express' labels → the classic rate API's single-letter "md" param. */
    private const RATE_MODE_CODES = ['Surface' => 'S', 'Express' => 'E'];

    /**
     * Live freight quote via Delhivery's classic "kinko invoice charges" rate
     * calculator — same account/token as the pincode lookup and reverse
     * pickup above. Confirmed live by direct curl test: needs no client-name
     * param, and returns a single-element JSON array with `total_amount` as
     * the all-in charge (freight + fuel/peak surcharges + GST Delhivery
     * itself charges on the freight service — not a tax we charge the
     * customer) and `charged_weight` as the slab actually billed. An
     * unserviceable route comes back as HTTP 400 with an `error` key.
     */
    public function getRate(string $destPin, int $weightGrams, string $mode, string $paymentType): array
    {
        $md = self::RATE_MODE_CODES[$mode] ?? 'S';
        $query = http_build_query([
            'md' => $md,
            'ss' => 'Delivered',
            'd_pin' => $destPin,
            'o_pin' => $this->env('DELHIVERY_RETURN_PIN'),
            'cgm' => max($weightGrams, 1),
            'pt' => $paymentType === 'COD' ? 'COD' : 'Pre-paid',
        ]);

        $ch = curl_init('https://track.delhivery.com/api/kinko/v1/invoice/charges/.json?' . $query);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Token ' . $this->env('DELHIVERY_API_TOKEN'), 'Accept: application/json'],
            CURLOPT_TIMEOUT => 15,
        ]);
        $raw = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $data = json_decode((string) $raw, true);
        $quote = is_array($data) ? ($data[0] ?? null) : null;
        if ($status !== 200 || !is_array($quote) || !isset($quote['total_amount'])) {
            $reason = is_array($data) ? ($data['error'] ?? $raw) : $raw;
            throw new RuntimeException("Delhivery rate lookup failed for pin {$destPin} ({$mode}): {$reason}");
        }

        return [
            'mode' => $mode,
            'fee' => round((float) $quote['total_amount'], 2),
            'zone' => $quote['zone'] ?? null,
            'charged_weight' => (int) ($quote['charged_weight'] ?? $weightGrams),
        ];
    }

    /**
     * Both Surface and Express quotes for one destination + weight. A mode
     * that fails (e.g. air not serviceable on that route) is simply left out
     * rather than failing the whole lookup — the caller just gets fewer
     * options back.
     */
    public function getRates(string $destPin, int $weightGrams, string $paymentType): array
    {
        $rates = [];
        foreach (array_keys(self::RATE_MODE_CODES) as $mode) {
            try {
                $rates[] = $this->getRate($destPin, $weightGrams, $mode, $paymentType);
            } catch (RuntimeException $e) {
                // skip this mode
            }
        }
        return $rates;
    }

    /** Standard Indian state/UT codes — Delhivery's pincode API only returns the code (e.g. "DL"), not the full name the classic order API expects. */
    private const STATE_NAMES = [
        'AN' => 'Andaman and Nicobar Islands', 'AP' => 'Andhra Pradesh', 'AR' => 'Arunachal Pradesh',
        'AS' => 'Assam', 'BR' => 'Bihar', 'CH' => 'Chandigarh', 'CT' => 'Chhattisgarh',
        'DN' => 'Dadra and Nagar Haveli and Daman and Diu', 'DL' => 'Delhi', 'GA' => 'Goa',
        'GJ' => 'Gujarat', 'HR' => 'Haryana', 'HP' => 'Himachal Pradesh', 'JK' => 'Jammu and Kashmir',
        'JH' => 'Jharkhand', 'KA' => 'Karnataka', 'KL' => 'Kerala', 'LA' => 'Ladakh', 'LD' => 'Lakshadweep',
        'MP' => 'Madhya Pradesh', 'MH' => 'Maharashtra', 'MN' => 'Manipur', 'ML' => 'Meghalaya',
        'MZ' => 'Mizoram', 'NL' => 'Nagaland', 'OR' => 'Odisha', 'OD' => 'Odisha', 'PY' => 'Puducherry',
        'PB' => 'Punjab', 'RJ' => 'Rajasthan', 'SK' => 'Sikkim', 'TN' => 'Tamil Nadu',
        'TG' => 'Telangana', 'TS' => 'Telangana', 'TR' => 'Tripura', 'UP' => 'Uttar Pradesh',
        'UK' => 'Uttarakhand', 'UT' => 'Uttarakhand', 'WB' => 'West Bengal',
    ];

    /** Looks up the full state name for a pincode via Delhivery's classic pincode-serviceability endpoint (the only place we can get it — our own address form never collects state). */
    private function resolveState(string $pin): string
    {
        $ch = curl_init("https://track.delhivery.com/c/api/pin-codes/json/?filter_codes={$pin}");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Token ' . $this->env('DELHIVERY_API_TOKEN'), 'Accept: application/json'],
            CURLOPT_TIMEOUT => 15,
        ]);
        $body = curl_exec($ch);
        curl_close($ch);

        $code = json_decode($body, true)['delivery_codes'][0]['postal_code']['state_code'] ?? null;
        if (!$code) {
            throw new RuntimeException("Could not resolve a state for pincode {$pin} — it may not be serviceable.");
        }
        return self::STATE_NAMES[strtoupper($code)] ?? $code;
    }

    /**
     * Creates a reverse pickup (RVP/DTO) order via Delhivery's classic API
     * — collects one item back from the customer's address and returns it
     * to this account's own warehouse. Returns the real waybill (AWB) on
     * success. $item needs: product_name, qty, unit_price. $address needs:
     * name, phone, line, city, pin.
     */
    public function createReversePickup(string $orderCode, array $item, array $address): array
    {
        $customerState = $this->resolveState($address['pin']);

        $payload = [
            'shipments' => [[
                'order' => 'RVP-' . $orderCode . '-' . substr(md5(uniqid('', true)), 0, 6),
                'order_date' => date('d-m-Y'),
                'payment_mode' => 'Pickup',
                'name' => $address['name'],
                'phone' => preg_replace('/\D/', '', (string) $address['phone']),
                'add' => $address['line'],
                'city' => $address['city'],
                'state' => $customerState,
                'country' => 'India',
                'pin' => $address['pin'],
                'weight' => '150.0 gm',
                'quantity' => (int) $item['qty'],
                'products_desc' => $item['product_name'],
                'total_amount' => (float) $item['unit_price'] * (int) $item['qty'],
                'shipping_mode' => 'Surface',
                'return_name' => $this->env('DELHIVERY_RETURN_NAME'),
                'return_add' => $this->env('DELHIVERY_RETURN_ADD'),
                'return_city' => $this->env('DELHIVERY_RETURN_CITY'),
                'return_state' => $this->env('DELHIVERY_RETURN_STATE'),
                'return_country' => $this->env('DELHIVERY_RETURN_COUNTRY'),
                'return_pin' => $this->env('DELHIVERY_RETURN_PIN'),
                'return_phone' => preg_replace('/\D/', '', $this->env('DELHIVERY_RETURN_PHONE')),
            ]],
            'pickup_location' => ['name' => $this->env('DELHIVERY_PICKUP_LOCATION_NAME')],
        ];

        $ch = curl_init('https://track.delhivery.com/api/cmu/create.json');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Token ' . $this->env('DELHIVERY_API_TOKEN'),
                'Content-Type: application/json',
            ],
            // Delhivery's classic API genuinely expects this literal
            // "format=json&data=<json>" string as the body, despite the
            // Content-Type header saying JSON — confirmed directly from
            // their own official example code, not a guess.
            CURLOPT_POSTFIELDS => 'format=json&data=' . json_encode($payload),
            CURLOPT_TIMEOUT => 30,
        ]);
        $raw = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false) {
            throw new RuntimeException('Delhivery reverse pickup request failed to connect.');
        }
        $result = json_decode($raw, true);
        $package = $result['packages'][0] ?? null;

        if ($status >= 400 || !$result || ($result['success'] ?? true) === false || ($package && ($package['status'] ?? '') === 'Error')) {
            $reason = $package['remarks'][0] ?? $result['rmk'] ?? $raw;
            throw new RuntimeException("Delhivery reverse pickup failed: {$reason}");
        }

        $awb = $package['waybill'] ?? null;
        if (!$awb) {
            throw new RuntimeException('Delhivery accepted the reverse pickup but returned no waybill: ' . $raw);
        }

        return ['awb' => $awb, 'raw' => $result];
    }
}
