<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Domain;

use VanDamik\Inventory\Auth\Actor as InventoryActor;
use VanDamik\Inventory\Core\ApiException as InventoryException;
use VanDamik\Inventory\Core\Audit as InventoryAudit;
use VanDamik\Inventory\Core\Db as InventoryDb;
use VanDamik\Inventory\Core\Outlet as InventoryOutlet;
use VanDamik\Inventory\Domain\PurchaseService;
use VanDamik\StockInput\Auth\Actor;
use VanDamik\StockInput\Core\ApiException;
use VanDamik\StockInput\Core\Env;

/**
 * Receives goods through Inventory & Purchase's OWN code (PurchaseService::receive), so a delivery
 * approved here follows exactly the same rules, documents, stock ledger and activity log as a
 * receiving done inside Inventory. Nothing about stock is duplicated in this app.
 */
final class InventoryBridge
{
    public static function path(): ?string
    {
        $configured = Env::get('INVENTORY_APP_PATH');
        $root = dirname(SI_ROOT);
        foreach ($configured !== null ? [$configured] : ["$root/van-damik-inventory", "$root/Inventory-Purchase"] as $dir) {
            $dir = rtrim($dir, '/\\');
            if (is_file($dir . '/src/Domain/PurchaseService.php')) {
                return $dir;
            }
        }

        return null;
    }

    /**
     * Books the receiving and returns its document. It runs on its own connection, so the document is
     * read there too (the caller's open transaction must not look at rows written meanwhile).
     *
     * @param list<array<string, mixed>> $lines purchase_item_id, qty or receive_all, qty_rejected, condition_note
     * @return array{id: int, receiving_no: string}|null
     */
    public static function receive(Actor $by, int $outletId, array $dbConfig, int $purchaseId, string $key, array $lines, ?string $notes, bool $confirmDuplicate, string $ip, string $userAgent): ?array
    {
        $path = self::path();
        if ($path === null) {
            throw ApiException::unavailable('Aplikasi Inventory & Purchase tidak ditemukan di server. Periksa INVENTORY_APP_PATH.', 'inventory_not_linked');
        }
        if (!defined('INV_ROOT')) {
            require_once $path . '/src/bootstrap.php';
        }
        $db = new InventoryDb($dbConfig);
        // Inventory checks the outlet itself; it works in the outlet of this delivery.
        InventoryOutlet::resolve($db, $by->userId, $by->roleKey, (string) $outletId);
        // Only what a receiving needs; the person was already checked as reviewer in this app.
        $actor = new InventoryActor($by->userId, $by->name, $by->email, $by->roleKey, $by->roleName, ['purchase.create', 'purchase.view_all', 'purchase.receive']);
        $service = new PurchaseService($db, $actor, new InventoryAudit($db, 'inventory_audit_logs', $actor, $ip, $userAgent), $path . '/storage/uploads/receipts');
        try {
            $service->receive($purchaseId, [
                'idempotency_key' => $key,
                'notes' => $notes,
                'confirm_duplicate' => $confirmDuplicate,
                'lines' => $lines,
            ]);
        } catch (InventoryException $e) {
            $fields = $e->details['fields'] ?? null;
            $message = is_array($fields) && $fields !== [] ? (string) reset($fields) : $e->getMessage();
            throw new ApiException($e->status === 422 ? 409 : $e->status, $e->errorCode === 'validation_failed' ? 'inventory_refused' : $e->errorCode, $message, $e->errorCode === 'duplicate_invoice' ? $e->details : []);
        }

        return $db->one('SELECT id, receiving_no FROM inventory_receivings WHERE idempotency_key = ?', [$key]);
    }
}
