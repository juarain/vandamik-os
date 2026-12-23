<?php

/**
 * A pretend payment provider, ONLY for the automatic tests: it makes the waiting-payment path (stock reservation,
 * confirm, cancel, expire) testable while no real provider is connected. The apps never load this file.
 */

declare(strict_types=1);

final class GatewayUji implements VanDamik\Pos\Domain\PaymentGateway
{
    public function configured(): bool
    {
        return true;
    }

    public function createCharge(string $transactionNo, string $amount, int $expiryMinutes): array
    {
        return ['ref' => 'uji-' . $transactionNo, 'qr_content' => '', 'expires_at' => gmdate('Y-m-d H:i:s', time() + $expiryMinutes * 60)];
    }

    public function verifyCallback(string $rawBody, array $headers): ?array
    {
        return null;
    }
}

function gatewayUji(PDO $pdo): void
{
    VanDamik\Pos\Domain\PaymentGateways::register('uji', GatewayUji::class);
    $pdo->exec("UPDATE pos_payment_gateways SET provider = 'uji', status = 'active' WHERE method_code = 'qris'");
    $pdo->exec("UPDATE pos_payment_methods SET is_active = 1 WHERE code = 'qris'");
    VanDamik\Pos\Domain\PaymentMethods::flush();
}
