<?php

declare(strict_types=1);

namespace VanDamik\Kontrak\Domain;

use VanDamik\Kontrak\Core\ApiException;

/**
 * Changes an outlet through the Portal API with the signed-in user's own session, so the Portal's rules,
 * permissions and history stay the only ones. This app never writes to the table "outlets".
 */
final class PortalOutlets
{
    public function __construct(private readonly string $apiUrl, private readonly ?string $caBundle = null)
    {
    }

    /** @return array<string, mixed> */
    public function send(string $method, string $path, array $body, ?string $token, string $ip): array
    {
        if ($token === null || $this->apiUrl === '') {
            throw ApiException::unauthorized('unauthenticated', 'Masuk melalui Portal dulu untuk mengubah daftar cabang.');
        }
        $ch = curl_init(rtrim($this->apiUrl, '/') . $path);
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json', 'Accept: application/json', 'User-Agent: VanDamikOS-contract/1.0', 'X-VDOS-Client-IP: ' . str_replace(["\r", "\n"], '', $ip)],
        ];
        if ($this->caBundle !== null && $this->caBundle !== '') {
            $options[CURLOPT_CAINFO] = $this->caBundle;
        }
        curl_setopt_array($ch, $options);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $res = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($res) || !isset($res['ok'])) {
            throw ApiException::unavailable('Portal Van Damik OS tidak dapat dihubungi. Coba lagi beberapa saat.', 'portal_unreachable');
        }
        if ($res['ok'] !== true) {
            $e = $res['error'] ?? [];

            throw new ApiException($status ?: 400, (string) ($e['code'] ?? 'portal_error'), (string) ($e['message'] ?? 'Portal menolak perubahan ini.'), isset($e['fields']) ? ['fields' => $e['fields']] : []);
        }

        return is_array($res['data'] ?? null) ? $res['data'] : [];
    }
}
