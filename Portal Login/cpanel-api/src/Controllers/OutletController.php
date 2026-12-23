<?php

declare(strict_types=1);

namespace VanDamik\Api\Controllers;

use VanDamik\Api\Audit\AuditLogger;
use VanDamik\Api\Auth\Actor;
use VanDamik\Api\Database\Db;
use VanDamik\Api\Domain\Location;
use VanDamik\Api\Domain\OutletRepository;
use VanDamik\Api\Domain\Validator;
use VanDamik\Api\Http\ApiException;
use VanDamik\Api\Http\Request;

/**
 * Outlets (cabang). The Owner adds, renames and (de)activates them; an Admin may change the location and
 * opening hours of the outlets they were given. Every app reads these rows: working hours, when closing
 * may start, and the hour at which a new business date begins are always per outlet.
 */
final class OutletController
{
    /** Time zones of Indonesia. */
    private const TIMEZONES = ['Asia/Jakarta', 'Asia/Makassar', 'Asia/Jayapura'];

    public function __construct(
        private readonly Db $db,
        private readonly OutletRepository $outlets,
        private readonly AuditLogger $audit,
    ) {
    }

    public function index(Request $request): array
    {
        $actor = $this->manager($request);
        $mine = $this->outlets->idsForActor($actor);
        $people = [];
        foreach ($this->db->all('SELECT o.outlet_id, COUNT(*) AS n FROM user_outlets o JOIN app_users u ON u.id = o.user_id WHERE u.deleted_at IS NULL AND u.status <> \'inactive\' GROUP BY o.outlet_id') as $r) {
            $people[(int) $r['outlet_id']] = (int) $r['n'];
        }

        return [
            'items' => array_values(array_map(
                static fn (array $o): array => OutletRepository::present($o) + ['user_count' => $people[(int) $o['id']] ?? 0],
                array_filter($this->outlets->all(), static fn (array $o): bool => in_array((int) $o['id'], $mine, true))
            )),
            'organization' => $this->outlets->organization(),
            'can_create' => $actor->isOwner(),
        ];
    }

    public function store(Request $request): array
    {
        $actor = $this->manager($request);
        if (!$actor->isOwner()) {
            throw ApiException::forbidden('Menambah cabang hanya dapat dilakukan oleh Owner.', 'owner_only');
        }
        $f = $this->fields($request->json(), null);
        $f['sort_order'] = (int) $this->db->scalar('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM outlets');
        $id = $this->db->transaction(function () use ($f, $actor): int {
            try {
                $id = $this->db->insert(
                    'INSERT INTO outlets (' . implode(', ', array_keys($f)) . ', created_by) VALUES (' . str_repeat('?, ', count($f)) . '?)',
                    [...array_values($f), $actor->id]
                );
            } catch (\PDOException $e) {
                throw $this->nameTaken($e);
            }
            $this->audit->record('outlet.created', $actor, 'outlet', $id, (string) $f['name'], ['timezone' => $f['timezone'] ?? null]);

            return $id;
        });

        return OutletRepository::present($this->outlets->find($id) ?? []);
    }

    public function update(Request $request, array $params): array
    {
        $actor = $this->manager($request);
        $id = (int) $params['id'];
        if (!in_array($id, $this->outlets->idsForActor($actor), true)) {
            throw ApiException::notFound('Cabang tidak ditemukan.', 'outlet_not_found');
        }
        $data = $request->json();
        $this->db->transaction(function () use ($actor, $id, $data): void {
            $old = $this->outlets->find($id, true) ?? throw ApiException::notFound('Cabang tidak ditemukan.', 'outlet_not_found');
            $new = $this->fields($data, $old);
            $changes = [];
            foreach ($new as $k => $v) {
                $before = $old[$k];
                $same = str_ends_with($k, '_time') || $k === 'day_cutoff' ? ($before === null ? null : substr((string) $before, 0, 5)) === $v : $before === $v;
                if (!$same) {
                    $changes[$k] = ['from' => $before, 'to' => $v];
                }
            }
            if ($changes === []) {
                return;
            }
            if (!$actor->isOwner() && (isset($changes['status']) || isset($changes['name']))) {
                throw ApiException::forbidden('Nama dan status cabang hanya dapat diubah oleh Owner.', 'owner_only');
            }
            if (($changes['status']['to'] ?? null) === 'inactive') {
                $this->assertCanClose($id);
            }
            try {
                $this->db->run(
                    'UPDATE outlets SET ' . implode(', ', array_map(static fn (string $k): string => "$k = ?", array_keys($changes))) . ' WHERE id = ?',
                    [...array_map(static fn (array $c): mixed => $c['to'], array_values($changes)), $id]
                );
            } catch (\PDOException $e) {
                throw $this->nameTaken($e);
            }
            $this->audit->record('outlet.updated', $actor, 'outlet', $id, (string) ($new['name'] ?? $old['name']), $changes);
        });

        return OutletRepository::present($this->outlets->find($id) ?? []);
    }

    /** @return array<string, mixed> validated column => value */
    private function fields(array $data, ?array $old): array
    {
        $v = new Validator($data);
        $out = [];
        if ($old === null || $v->has('name')) {
            $name = $v->text('name', 'Nama cabang', 2, 80);
            if ($name !== null) {
                $name = OutletRepository::branchName($name, $this->outlets->organization());
                if (mb_strlen($name) < 2) {
                    $v->fail('name', 'Isi nama cabangnya saja, misalnya Outlet - Buduk.');
                }
            }
            $out['name'] = $name;
        }
        if ($v->has('phone')) {
            $out['phone'] = $v->text('phone', 'Nomor telepon', 6, 32, false);
            if ($out['phone'] !== null && preg_match('/^[0-9+() .-]+$/', $out['phone']) !== 1) {
                $v->fail('phone', 'Nomor telepon hanya boleh berisi angka, spasi, +, -, (, ).');
            }
        }
        if ($v->has('location')) {
            $raw = $data['location'];
            $loc = is_string($raw) || $raw === null ? Location::parse($raw) : ['error' => 'Lokasi tidak valid.', 'text' => null, 'kind' => null];
            if ($loc['error'] !== null) {
                $v->fail('location', $loc['error']);
            }
            $out['location_text'] = $loc['text'];
            $out['location_kind'] = $loc['kind'];
        }
        if ($v->has('timezone')) {
            $out['timezone'] = $v->enum('timezone', 'Zona waktu', self::TIMEZONES);
        }
        foreach (['open_time' => 'Jam buka', 'close_time' => 'Jam tutup', 'closing_start_time' => 'Jam mulai tutup toko', 'day_cutoff' => 'Batas ganti hari'] as $k => $label) {
            if (!$v->has($k)) {
                continue;
            }
            $t = $data[$k];
            if ($t === null || $t === '') {
                if ($k === 'day_cutoff') {
                    $v->fail($k, $label . ' wajib diisi.');
                }
                $out[$k] = null;
            } elseif (!is_string($t) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t) !== 1) {
                $v->fail($k, $label . ' tidak valid (contoh 22:00).');
            } else {
                $out[$k] = $t;
            }
        }
        $get = static fn (string $k): ?string => array_key_exists($k, $out) ? $out[$k] : (isset($old[$k]) ? substr((string) $old[$k], 0, 5) : null);
        $min = static fn (string $t): int => (int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2);
        if (isset($out['day_cutoff']) && $min($out['day_cutoff']) > 600) {
            $v->fail('day_cutoff', 'Batas ganti hari paling siang pukul 10:00.');
        }
        $start = $get('closing_start_time');
        $close = $get('close_time');
        if ($start !== null && (array_key_exists('closing_start_time', $out) || array_key_exists('close_time', $out))) {
            if ($close === null) {
                $v->fail('close_time', 'Isi jam tutup toko dulu.');
            } elseif (($min($close) - $min($start) + 1440) % 1440 > 360) {
                $v->fail('closing_start_time', 'Jam mulai tutup toko harus sebelum jam tutup, paling awal 6 jam sebelumnya.');
            }
        }
        if ($v->has('status')) {
            $out['status'] = $v->enum('status', 'Status', ['active', 'inactive']);
        }
        $v->validate();

        return $out;
    }

    private function assertCanClose(int $id): void
    {
        if ((int) $this->db->scalar("SELECT COUNT(*) FROM outlets WHERE status = 'active' AND id <> ?", [$id]) === 0) {
            throw ApiException::conflict('Harus ada minimal satu cabang yang aktif.', 'last_outlet');
        }
        $open = 0;
        foreach (["SELECT COUNT(*) FROM hr_attendance WHERE status = 'open' AND outlet_id = ?", "SELECT COUNT(*) FROM pos_shifts WHERE status = 'open' AND outlet_id = ?"] as $sql) {
            try {
                $open += (int) $this->db->scalar($sql, [$id]);
            } catch (\PDOException) {
                // That app is not installed.
            }
        }
        if ($open > 0) {
            throw ApiException::conflict('Cabang ini masih punya kasir atau absensi yang terbuka. Selesaikan dulu, lalu nonaktifkan.', 'outlet_busy');
        }
    }

    private function nameTaken(\PDOException $e): \Throwable
    {
        return Db::isDuplicateKey($e) ? ApiException::validation(['name' => 'Nama cabang ini sudah dipakai.']) : $e;
    }

    private function manager(Request $request): Actor
    {
        $actor = MeController::actor($request);
        if (!$actor->canManageUsers) {
            throw ApiException::forbidden('Menu ini khusus Owner dan Admin.', 'not_user_manager');
        }

        return $actor;
    }
}
