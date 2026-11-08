<?php
namespace App\Services;

use RuntimeException;

/**
 * Talks to Delhivery's "DelhiveryOne" platform through its MCP server
 * (mcp-client.delhivery.com) — the only integration surface the client's
 * credentials actually grant access to (no classic REST API token was
 * issued). Auth is OAuth2 client-credentials against a Keycloak realm;
 * every business call is then a JSON-RPC `tools/call` over that same
 * MCP endpoint, discovered and verified against the live server rather
 * than guessed (see tools/list output captured during integration).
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
    public function createAndManifest(array $order, array $items): array
    {
        $weightGrams = 0;
        foreach ($items as $it) {
            $weightGrams += (int) ($it['weight_grams'] ?? 150) * (int) $it['qty'];
        }
        $weightGrams = max($weightGrams, 50);

        $payload = [
            'channel_id' => $this->env('DELHIVERY_CHANNEL_ID'),
            'source_order_number' => $order['order_code'],
            'facility_id' => $this->env('DELHIVERY_FACILITY_ID'),
            'client_warehouse_uuid' => $this->env('DELHIVERY_WAREHOUSE_UUID'),
            'payment_mode' => $order['payment_method'] === 'COD' ? 'COD' : 'PREPAID',
            'shipping_address' => [
                'first_name' => $order['address_name'],
                'phone' => preg_replace('/\D/', '', (string) $order['address_phone']),
                'address_line1' => $order['address_line'],
                'pin_code' => $order['address_pin'],
                'city' => $order['address_city'],
                'country' => 'IN',
            ],
            'billing_same_as_shipping' => true,
            'items' => array_map(fn($it) => [
                'sku_code' => 'OAA-' . $it['product_id'],
                'sku_name' => $it['product_name'],
                'quantity' => (int) $it['qty'],
                'unit_price' => (float) $it['unit_price'],
                'non_taxable' => true,
            ], $items),
            'box_list' => [[
                'weight' => $weightGrams,
                'length' => 15,
                'breadth' => 10,
                'height' => 5,
                'packaging_type' => 'BOX',
                'shipping_mode' => 'SURFACE',
            ]],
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
}
