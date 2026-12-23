<?php

declare(strict_types=1);

namespace VanDamik\Pos\Domain;

use VanDamik\Pos\Core\Db;

/**
 * Place where a payment gateway (for QRIS) will be connected later. Nothing is connected now.
 *
 * Three separate things, never mixed up:
 *   1. the METHOD:      pos_payment_methods.is_active — may the cashier choose it?
 *   2. the CONNECTION:  pos_payment_gateways (provider, environment, status) — this class. Keys and secrets are never
 *      stored in the database or the code: they belong in the server's .env and are only read by the adapter.
 *   3. a PAYMENT:       pos_payments.status, with provider, provider_ref, provider_status and expires_at.
 *
 * To connect a provider: write a class that implements PaymentGateway, add it with PaymentGateways::register(), put its keys in .env and
 * fill in the row in pos_payment_gateways. Its callbacks arrive at POST /api/payments/webhook/{provider}; every event
 * is stored once in pos_payment_events (unique provider + event_id) before it may change a payment.
 */
final class PaymentGateways
{
    /** provider code => class implementing PaymentGateway. Empty: no provider has been chosen yet. @var array<string, class-string<PaymentGateway>> */
    private static array $adapters = [];

    /** Adds an adapter (called from App once a provider has been chosen; the automatic tests add a pretend one). */
    public static function register(string $provider, string $class): void
    {
        self::$adapters[$provider] = $class;
    }

    public static function adapter(string $provider): ?PaymentGateway
    {
        $class = self::$adapters[$provider] ?? null;

        return $class === null ? null : new $class();
    }

    /** May payments be made with this method through a gateway now? */
    public static function ready(Db $db, string $method): bool
    {
        return self::state($db, $method)['status'] === 'active';
    }

    /** @return array{status: string, label: string, provider: ?string, environment: ?string, message: ?string} */
    public static function state(Db $db, string $method): array
    {
        $row = $db->one('SELECT * FROM pos_payment_gateways WHERE method_code = ?', [$method]);
        $adapter = $row !== null && $row['provider'] !== null ? self::adapter((string) $row['provider']) : null;
        if ($adapter !== null && $row['status'] === 'active' && $adapter->configured()) {
            return ['status' => 'active', 'label' => 'Aktif', 'provider' => (string) $row['provider'], 'environment' => (string) $row['environment'], 'message' => null];
        }

        return ['status' => 'inactive', 'label' => 'Nonaktif', 'provider' => null, 'environment' => null,
            'message' => 'Belum terhubung ke penyedia pembayaran. QRIS tidak tampil di kasir.'];
    }
}
