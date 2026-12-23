<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Auth;

use VanDamik\StockInput\Core\ApiException;

/**
 * Asks the Van Damik OS Portal API whether the owner of a Portal session token
 * may use this module: GET {PORTAL_API_URL}/v1/access/check?module=purchase.
 *
 * The Portal API looks the session up (not ended, not expired, account active),
 * loads the user, role and app permissions from its database, and answers yes/no.
 * This module therefore never verifies tokens with its own copy of the rules and
 * never keeps its own user or permission table.
 *
 * Positive answers are cached for a few seconds per token,
 * so a revoked permission takes effect within PORTAL_ACCESS_CACHE_SECONDS.
 */
final class PortalAccess
{
    /** @var (\Closure(string, array<string, string>): array{status: int, body: string})|null */
    private ?\Closure $transport;

    public function __construct(
        private readonly string $apiUrl,
        private readonly string $moduleKey,
        private readonly string $cacheDir,
        private readonly int $cacheSeconds = 30,
        private readonly ?string $caBundle = null,
        ?\Closure $transport = null,
    ) {
        $this->transport = $transport;
    }

    /**
     * @return array{user: array<string, mixed>, role: array<string, mixed>, capabilities: list<string>|null, apps?: list<array<string, string>>}
     */
    public function check(string $token, string $clientIp = '', string $userAgent = ''): array
    {
        if ($this->apiUrl === '') {
            throw ApiException::unavailable('Alamat API Portal belum diatur (PORTAL_API_URL).', 'portal_not_configured');
        }

        // The module key is part of the cache key: an answer for one app is never reused by another.
        $cacheFile = $this->cacheDir . '/' . hash('sha256', $this->moduleKey . '|' . $token) . '.json';
        $cached = $this->readCache($cacheFile);
        if ($cached !== null) {
            return $cached;
        }

        $url = rtrim($this->apiUrl, '/') . '/v1/access/check?module=' . rawurlencode($this->moduleKey);
        $result = $this->send($url, [
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
            'User-Agent' => 'VanDamikOS-' . $this->moduleKey . '/1.0',
            'X-VDOS-Client-IP' => $clientIp,
            'X-VDOS-Client-UA' => mb_substr($userAgent, 0, 255),
        ]);

        $body = json_decode($result['body'], true);
        if (!is_array($body) || !isset($body['ok'])) {
            throw ApiException::unavailable('Portal Van Damik OS memberi jawaban yang tidak dikenali. Coba lagi beberapa saat.', 'portal_bad_response');
        }

        if ($body['ok'] !== true) {
            $code = (string) ($body['error']['code'] ?? 'portal_error');
            $message = (string) ($body['error']['message'] ?? 'Akses ditolak.');
            if ($result['status'] === 401) {
                throw new ApiException(401, $code === 'session_expired' ? 'session_expired' : 'session_invalid', $message);
            }
            if ($result['status'] === 403) {
                throw new ApiException(403, $code, $message);
            }
            if ($result['status'] === 429) {
                throw ApiException::unavailable('Portal sedang sibuk. Coba lagi beberapa detik lagi.', 'portal_busy');
            }
            throw ApiException::unavailable('Portal Van Damik OS sedang tidak dapat dihubungi. Coba lagi beberapa saat.', 'portal_unavailable');
        }

        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        if (($data['allowed'] ?? false) !== true) {
            $reason = (string) ($data['reason'] ?? 'module_forbidden');
            throw new ApiException(
                403,
                $reason === 'module_unavailable' ? 'module_unavailable' : 'module_forbidden',
                $reason === 'module_unavailable'
                    ? 'Aplikasi ini belum diaktifkan di Portal (Pengaturan Modul).'
                    : 'Anda belum diberi akses ke aplikasi ini. Hubungi Owner atau Admin.'
            );
        }

        $user = is_array($data['user'] ?? null) ? $data['user'] : [];
        $role = is_array($data['role'] ?? null) ? $data['role'] : [];
        if (!isset($user['id'], $role['key'])) {
            throw ApiException::unavailable('Data pengguna dari Portal tidak lengkap.', 'portal_bad_response');
        }

        $capabilities = null;
        if (isset($data['capabilities']) && is_array($data['capabilities'])) {
            $capabilities = array_values(array_filter($data['capabilities'], 'is_string'));
        }

        // The other apps this user may open (for the "pindah aplikasi" links). Older Portal: empty list.
        $apps = [];
        foreach (is_array($data['apps'] ?? null) ? $data['apps'] : [] as $a) {
            if (is_array($a) && isset($a['key'], $a['name']) && $a['key'] !== $this->moduleKey) {
                $apps[] = ['key' => (string) $a['key'], 'name' => (string) $a['name'], 'icon' => (string) ($a['icon'] ?? 'app')];
            }
        }

        $access = ['user' => $user, 'role' => $role, 'capabilities' => $capabilities, 'apps' => $apps];
        $this->writeCache($cacheFile, $access);

        return $access;
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    private function send(string $url, array $headers): array
    {
        if ($this->transport !== null) {
            return ($this->transport)($url, $headers);
        }
        if (!function_exists('curl_init')) {
            throw ApiException::unavailable('Ekstensi PHP curl tidak tersedia di hosting.', 'curl_missing');
        }

        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . str_replace(["\r", "\n"], '', $value);
        }
        $ch = curl_init($url);
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        ];
        if ($this->caBundle !== null && $this->caBundle !== '') {
            $options[CURLOPT_CAINFO] = $this->caBundle;
        }
        curl_setopt_array($ch, $options);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_errno($ch);
        curl_close($ch);

        if ($body === false || $error !== 0) {
            throw ApiException::unavailable('Portal Van Damik OS tidak dapat dihubungi. Coba lagi beberapa saat.', 'portal_unreachable');
        }

        return ['status' => $status, 'body' => (string) $body];
    }

    /** @return array{user: array<string, mixed>, role: array<string, mixed>, capabilities: list<string>|null, apps?: list<array<string, string>>}|null */
    private function readCache(string $file): ?array
    {
        if ($this->cacheSeconds <= 0 || !is_file($file)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($file), true);
        if (!is_array($data) || ($data['until'] ?? 0) < time()) {
            @unlink($file);

            return null;
        }

        return $data['access'] ?? null;
    }

    /** @param array<string, mixed> $access */
    private function writeCache(string $file, array $access): void
    {
        if ($this->cacheSeconds <= 0) {
            return;
        }
        $until = time() + $this->cacheSeconds;
        if ($until <= time()) {
            return;
        }
        if (!is_dir($this->cacheDir) && !@mkdir($this->cacheDir, 0750, true)) {
            return;
        }
        @file_put_contents($file, json_encode(['until' => $until, 'access' => $access]), LOCK_EX);

        // Occasionally sweep expired entries so the folder does not grow forever.
        if (random_int(1, 50) === 1) {
            foreach (glob($this->cacheDir . '/*.json') ?: [] as $old) {
                if (@filemtime($old) < time() - 300) {
                    @unlink($old);
                }
            }
        }
    }
}
