<?php

declare(strict_types=1);

namespace VanDamik\Kontrak\Domain;

use VanDamik\Kontrak\Core\ApiException;
use VanDamik\Kontrak\Core\Crypto;
use VanDamik\Kontrak\Core\Db;

/**
 * The link for one candidate: https://…/kontrak/warung-van-damik/nama-karyawan#K7QM-2XRA-9TPB
 *
 * The address itself is only readable; it opens nothing. The access key (60 random bits) stands behind
 * the "#", a part that browsers never send to a server, so it does not end up in logs or in the
 * "referrer" of other sites. The page exchanges it for an HttpOnly cookie and removes it from the bar.
 */
final class Links
{
    /** Crockford base32: no I, L, O, U, so a key can also be read out over the phone. */
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    private const SESSION_HOURS = 12;

    public function __construct(private readonly Db $db, private readonly string $publicUrl)
    {
    }

    /** Makes a new key and ends every earlier one of this contract. */
    public function create(int $contractId, int $days, ?string $by): void
    {
        $this->revoke($contractId, 'replaced');
        $key = '';
        for ($i = 0; $i < 12; $i++) {
            $key .= self::ALPHABET[random_int(0, 31)];
        }
        $this->db->run('INSERT INTO ct_links (contract_id, key_hash, key_enc, expires_at, created_by_name) VALUES (?, ?, ?, ?, ?)',
            [$contractId, Crypto::hash($key), Crypto::seal($key), gmdate('Y-m-d H:i:s', time() + $days * 86400), $by]);
    }

    public function revoke(int $contractId, string $reason): bool
    {
        $n = $this->db->run('UPDATE ct_links SET revoked_at = UTC_TIMESTAMP(), revoked_reason = ? WHERE contract_id = ? AND revoked_at IS NULL', [$reason, $contractId]);
        // Open sessions stay in the table: session() refuses them, and can then say why.

        return $n > 0;
    }

    public function current(int $contractId): ?array
    {
        return $this->db->one('SELECT * FROM ct_links WHERE contract_id = ? ORDER BY id DESC LIMIT 1', [$contractId]);
    }

    /** What the admin sees; the full address only for whoever may issue contracts. */
    public function present(array $contract, bool $withAddress): ?array
    {
        $l = $this->current((int) $contract['id']);
        if ($l === null) {
            return null;
        }
        $state = $l['revoked_at'] !== null ? 'revoked' : ($l['expires_at'] <= gmdate('Y-m-d H:i:s') ? 'expired' : 'active');

        return [
            'state' => $state, 'expires_at' => (string) $l['expires_at'], 'created_at' => (string) $l['created_at'], 'created_by' => $l['created_by_name'],
            'first_opened_at' => $l['first_opened_at'], 'last_opened_at' => $l['last_opened_at'], 'open_count' => (int) $l['open_count'],
            'url' => $state === 'active' && $withAddress ? $this->address($contract, (string) Crypto::open((string) $l['key_enc'])) : null,
        ];
    }

    public function address(array $contract, string $key): string
    {
        $company = json_decode((string) $contract['snapshot'], true)['company']['company_name'] ?? '';

        return rtrim($this->publicUrl, '/') . '/kontrak/' . (Text::slug((string) $company) ?: 'perusahaan') . '/' . $contract['slug'] . '#' . implode('-', str_split($key, 4));
    }

    /** A readable, unique last part of the address. */
    public function slugFor(string $name, int $contractId): string
    {
        $base = Text::slug($name) ?: 'calon-karyawan';
        for ($i = 1; ; $i++) {
            $slug = $i === 1 ? $base : $base . '-' . $i;
            if ($this->db->scalar('SELECT id FROM ct_contracts WHERE slug = ? AND id <> ?', [$slug, $contractId]) === null) {
                return $slug;
            }
        }
    }

    /**
     * Exchanges slug + key for a session. A wrong key and an unknown name give the same answer.
     * @return array{token: string, contract_id: int, link: array<string, mixed>}
     */
    public function open(string $slug, string $key): array
    {
        $key = strtr(strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $key)), ['O' => '0', 'I' => '1', 'L' => '1']);
        $l = strlen($key) === 12 && strlen($slug) <= 80
            ? $this->db->one('SELECT l.*, c.slug, c.status FROM ct_links l JOIN ct_contracts c ON c.id = l.contract_id WHERE l.key_hash = ?', [Crypto::hash($key)]) : null;
        if ($l === null || !hash_equals((string) $l['slug'], $slug)) {
            throw ApiException::forbidden('Link atau kode akses tidak cocok. Buka lagi link asli yang dikirim kepada Anda.', 'link_invalid');
        }
        $this->assertUsable($l);
        $token = bin2hex(random_bytes(32));
        $this->db->run('INSERT INTO ct_sessions (token_hash, link_id, expires_at) VALUES (?, ?, ?)', [hash('sha256', $token), $l['id'], gmdate('Y-m-d H:i:s', time() + self::SESSION_HOURS * 3600)]);
        $this->db->run('UPDATE ct_links SET first_opened_at = COALESCE(first_opened_at, UTC_TIMESTAMP()), last_opened_at = UTC_TIMESTAMP(), open_count = open_count + 1 WHERE id = ?', [$l['id']]);

        return ['token' => $token, 'contract_id' => (int) $l['contract_id'], 'link' => $l];
    }

    /** @return array{contract_id: int, link_id: int} */
    public function session(?string $token): array
    {
        $l = $token !== null && preg_match('/^[a-f0-9]{64}$/', $token) === 1
            ? $this->db->one('SELECT l.*, c.status FROM ct_sessions s JOIN ct_links l ON l.id = s.link_id JOIN ct_contracts c ON c.id = l.contract_id WHERE s.token_hash = ? AND s.expires_at > UTC_TIMESTAMP()', [hash('sha256', $token)]) : null;
        if ($l === null) {
            throw ApiException::unauthorized('link_session', 'Buka lagi link yang dikirim kepada Anda untuk melanjutkan.');
        }
        $this->assertUsable($l);

        return ['contract_id' => (int) $l['contract_id'], 'link_id' => (int) $l['id']];
    }

    private function assertUsable(array $l): void
    {
        if ($l['revoked_at'] !== null || $l['status'] === 'cancelled') {
            throw ApiException::forbidden('Link ini sudah tidak aktif. Minta link baru kepada pihak yang mengirimnya.', 'link_revoked');
        }
        if ($l['expires_at'] <= gmdate('Y-m-d H:i:s')) {
            throw ApiException::forbidden('Masa berlaku link ini sudah habis. Minta link baru kepada pihak yang mengirimnya.', 'link_expired');
        }
    }
}
