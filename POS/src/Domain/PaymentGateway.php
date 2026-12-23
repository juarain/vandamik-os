<?php

declare(strict_types=1);

namespace VanDamik\Pos\Domain;

/** What an adapter for a payment provider has to offer (see PaymentGateways). No adapter exists yet. */
interface PaymentGateway
{
    /** Are all keys of this provider present in the server's .env? */
    public function configured(): bool;

    /**
     * Asks the provider for a payment code for one transaction.
     *
     * @return array{ref: string, qr_content: string, expires_at: string}
     */
    public function createCharge(string $transactionNo, string $amount, int $expiryMinutes): array;

    /**
     * Checks the signature of a callback and translates it; null when it is not genuine.
     *
     * @param array<string, string> $headers
     * @return array{event_id: string, ref: string, status: 'paid'|'expired'|'failed', amount: string}|null
     */
    public function verifyCallback(string $rawBody, array $headers): ?array;
}
