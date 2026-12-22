<?php
namespace App\Controllers;

use App\Database;
use App\Response;
use App\Middleware\Auth;
use App\Middleware\RateLimiter;

/**
 * Saved delivery addresses — lets a customer keep more than one address
 * on file (same "Home" / "Work" pattern as any shopping app) instead of
 * retyping it on every order. `state` is captured now even though nothing
 * uses it yet, so GST calculation has it to work with once that's built.
 */
class AddressController
{
    private const FIELDS = ['name' => 120, 'phone' => 20, 'line' => 255, 'city' => 100, 'state' => 100, 'pin' => 10];

    private function body(): array
    {
        return json_decode(file_get_contents('php://input'), true) ?? [];
    }

    /** Shared bucket across add/edit/delete/set-default — these are all low-value writes to one's own account. */
    private function limitWrite(): void
    {
        $rlKey = RateLimiter::clientKey('address-write');
        RateLimiter::check($rlKey, 30, 3600); // 30 address writes/hour/IP
        RateLimiter::hit($rlKey);
    }

    private function validate(array $b): array
    {
        $out = ['label' => trim((string) ($b['label'] ?? 'Home'))];
        if ($out['label'] === '') $out['label'] = 'Home';
        if (mb_strlen($out['label']) > 30) {
            throw new \RuntimeException('Address label is too long.');
        }
        foreach (self::FIELDS as $key => $maxLen) {
            $value = trim((string) ($b[$key] ?? ''));
            if ($value === '') {
                throw new \RuntimeException('Please fill in all address fields.');
            }
            if (mb_strlen($value) > $maxLen) {
                throw new \RuntimeException("Address field \"{$key}\" is too long.");
            }
            $out[$key] = $value;
        }
        return $out;
    }

    /** GET /api/addresses — this user's saved addresses, default first. */
    public function index(): void
    {
        $userId = Auth::requireUser();
        $pdo = Database::conn();
        $stmt = $pdo->prepare("SELECT * FROM user_addresses WHERE user_id = ? ORDER BY is_default DESC, id DESC");
        $stmt->execute([$userId]);
        Response::ok(['addresses' => $stmt->fetchAll()]);
    }

    /** POST /api/addresses — add a new saved address; first one for a user becomes the default automatically. */
    public function store(): void
    {
        $userId = Auth::requireUser();
        $this->limitWrite();
        $pdo = Database::conn();

        try {
            $a = $this->validate($this->body());
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage());
        }

        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM user_addresses WHERE user_id = ?");
        $countStmt->execute([$userId]);
        $isFirst = (int) $countStmt->fetchColumn() === 0;

        $stmt = $pdo->prepare(
            "INSERT INTO user_addresses (user_id, label, name, phone, line, city, state, pin, is_default) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $userId, $a['label'], $a['name'], $a['phone'], $a['line'], $a['city'], $a['state'], $a['pin'], $isFirst ? 1 : 0,
        ]);
        Response::ok(['id' => (int) $pdo->lastInsertId()]);
    }

    private function ownedAddressId(\PDO $pdo, int $userId, int $id): bool
    {
        $stmt = $pdo->prepare("SELECT id FROM user_addresses WHERE id = ? AND user_id = ?");
        $stmt->execute([$id, $userId]);
        return (bool) $stmt->fetch();
    }

    /** PUT /api/addresses/{id} */
    public function update(string $id): void
    {
        $userId = Auth::requireUser();
        $this->limitWrite();
        $pdo = Database::conn();
        $addressId = (int) $id;

        if (!$this->ownedAddressId($pdo, $userId, $addressId)) {
            Response::error('Address not found.', 404);
        }

        try {
            $a = $this->validate($this->body());
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage());
        }

        $pdo->prepare(
            "UPDATE user_addresses SET label = ?, name = ?, phone = ?, line = ?, city = ?, state = ?, pin = ? WHERE id = ? AND user_id = ?"
        )->execute([$a['label'], $a['name'], $a['phone'], $a['line'], $a['city'], $a['state'], $a['pin'], $addressId, $userId]);

        Response::ok();
    }

    /** DELETE /api/addresses/{id} — if the deleted address was the default, promotes the next one (if any). */
    public function destroy(string $id): void
    {
        $userId = Auth::requireUser();
        $this->limitWrite();
        $pdo = Database::conn();
        $addressId = (int) $id;

        if (!$this->ownedAddressId($pdo, $userId, $addressId)) {
            Response::error('Address not found.', 404);
        }

        $wasDefault = $pdo->prepare("SELECT is_default FROM user_addresses WHERE id = ?");
        $wasDefault->execute([$addressId]);
        $wasDefaultValue = (bool) $wasDefault->fetchColumn();

        $pdo->prepare("DELETE FROM user_addresses WHERE id = ? AND user_id = ?")->execute([$addressId, $userId]);

        if ($wasDefaultValue) {
            $next = $pdo->prepare("SELECT id FROM user_addresses WHERE user_id = ? ORDER BY id DESC LIMIT 1");
            $next->execute([$userId]);
            if ($row = $next->fetch()) {
                $pdo->prepare("UPDATE user_addresses SET is_default = 1 WHERE id = ?")->execute([$row['id']]);
            }
        }

        Response::ok();
    }

    /** PUT /api/addresses/{id}/default */
    public function makeDefault(string $id): void
    {
        $userId = Auth::requireUser();
        $this->limitWrite();
        $pdo = Database::conn();
        $addressId = (int) $id;

        if (!$this->ownedAddressId($pdo, $userId, $addressId)) {
            Response::error('Address not found.', 404);
        }

        $pdo->prepare("UPDATE user_addresses SET is_default = (id = ?) WHERE user_id = ?")->execute([$addressId, $userId]);
        Response::ok();
    }
}
