<?php

declare(strict_types=1);

namespace VanDamik\Kontrak\Domain;

use VanDamik\Kontrak\Auth\Actor;
use VanDamik\Kontrak\Core\ApiException;
use VanDamik\Kontrak\Core\Audit;
use VanDamik\Kontrak\Core\Db;
use VanDamik\Kontrak\Core\Input;
use VanDamik\Kontrak\Core\Outlet;

/**
 * Outlets as contracts need them. The list itself (name, telephone, opening hours, active) is the Portal's
 * table "outlets" and is only changed through the Portal API; what only contracts need is kept in
 * ct_outlet_profiles.
 */
final class Outlets
{
    /** ISO weekday numbers, as stored in work_weekdays ("123456" = Senin sampai Sabtu). */
    public const DAYS = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];

    public function __construct(private readonly Db $db, private readonly ?Actor $actor = null, private readonly ?Audit $audit = null, private readonly ?PortalOutlets $portal = null)
    {
    }

    /** @return list<array<string, mixed>> outlets this user may use, with what is missing for a contract */
    public function list(): array
    {
        $out = [];
        foreach (Outlet::every() as $o) {
            if (Outlet::permits((int) $o['id'])) {
                $out[] = $this->present($o);
            }
        }

        return $out;
    }

    public function get(int $id): array
    {
        if (!Outlet::permits($id)) {
            throw ApiException::notFound('Cabang tidak ditemukan.', 'outlet_not_found');
        }

        return $this->present(Outlet::get($id));
    }

    public function save(int $id, array $data): array
    {
        $this->actor->require('outlets.manage', 'Anda tidak memiliki izin mengubah data cabang.');
        $before = $this->get($id);
        $in = new Input($data);
        $province = $in->str('province_code', 2, true, 'Provinsi');
        $regency = $in->str('regency_code', 5, true, 'Kabupaten/kota');
        $district = $in->str('district', 80, false, 'Kecamatan');
        $address = $in->str('address', 400, true, 'Alamat lengkap');
        if ($province !== null && Regions::province($province) === null) {
            $in->error('province_code', 'Pilih provinsi dari daftar.');
        }
        if ($regency !== null && !Regions::belongs($regency, $province)) {
            $in->error('regency_code', 'Pilih kabupaten/kota dari daftar.');
        }
        if ($district !== null && ($district = Regions::district($regency, $district)) === null) {
            $in->error('district', 'Pilih kecamatan dari daftar.');
        }
        // 24-hour clock, HH:mm. An end before its start means the next day (a shift past midnight).
        $time = static function (string $key, string $label) use ($in, $data): ?string {
            $t = $data[$key] ?? null;
            if ($t === null || $t === '') {
                $in->error($key, $label . ' wajib diisi.');

                return null;
            }
            if (!is_string($t) || preg_match('/^([01]\d|2[0-3])[:.][0-5]\d$/', $t) !== 1) {
                $in->error($key, $label . ' tidak valid. Pakai format 24 jam, contoh 08:00 atau 22:30.');

                return null;
            }

            return str_replace('.', ':', $t);
        };
        $days = $data['work_weekdays'] ?? null;
        $days = is_array($days) ? implode('', array_map('strval', $days)) : (is_string($days) ? $days : '');
        $picked = array_values(array_unique(str_split(preg_replace('/[^1-7]/', '', $days) ?? '')));
        sort($picked);
        if ($picked === [] || preg_match('/[^1-7]/', $days) === 1) {
            $in->error('work_weekdays', $picked === [] ? 'Pilih minimal satu hari kerja.' : 'Hari kerja tidak valid.');
        }
        $new = [
            'address' => $address !== null ? Normalizer::address($address, $province, $regency, $district)['value'] : null,
            'province_code' => $province, 'regency_code' => $regency, 'district' => $district,
            'pic_name' => $in->str('pic_name', 120, true, 'Nama penanggung jawab'),
            'work_weekdays' => $picked === [] ? null : implode('', $picked),
            'open_time' => $time('open_time', 'Jam buka'),
            'close_time' => $time('close_time', 'Jam tutup'),
            'shift_start' => $time('shift_start', 'Jam masuk'),
            'shift_end' => $time('shift_end', 'Jam selesai'),
            'other_info' => $in->str('other_info', 1000, false, 'Informasi lain'),
        ];
        foreach ([['open_time', 'close_time', 'Jam tutup'], ['shift_start', 'shift_end', 'Jam selesai']] as [$a, $b, $label]) {
            if ($new[$a] !== null && $new[$b] !== null && $new[$a] === $new[$b]) {
                $in->error($b, $label . ' tidak boleh sama dengan jam mulainya.');
            }
        }
        $in->done();
        // The old free-text fields follow the new choice, so older readers of the profile see the same days and hours.
        $new['work_days'] = self::daysText($new['work_weekdays']);
        $new['open_hours'] = self::span($new['open_time'], $new['close_time']);
        $this->db->transaction(function () use ($id, $new, $before): void {
            $cols = array_keys($new);
            $this->db->run(
                'INSERT INTO ct_outlet_profiles (outlet_id, ' . implode(', ', $cols) . ', updated_by_name, updated_at) VALUES (?, ' . str_repeat('?, ', count($cols)) . '?, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(static fn (string $c): string => "$c = VALUES($c)", $cols)) . ', updated_by_name = VALUES(updated_by_name), updated_at = VALUES(updated_at)',
                [$id, ...array_values($new), $this->actor->name]
            );
            $changes = [];
            foreach ($new as $k => $v) {
                $was = $before['profile'][$k] ?? $before['work'][$k] ?? null;
                if ($was !== $v) {
                    $changes[] = ['field' => $k, 'from' => $was, 'to' => $v];
                }
            }
            if ($changes !== []) {
                $this->audit->record('outlet.profile', 'outlet', $id, $before['name'], $changes, $id);
            }
        });

        return $this->get($id);
    }

    /** Adds an outlet in the Portal (Owner only, checked there again). */
    public function create(array $data, ?string $token, string $ip): array
    {
        $this->ownerOnly();
        $in = new Input($data);
        $name = $in->str('name', 80, true, 'Nama cabang');
        $in->done();
        $o = $this->portal->send('POST', '/v1/admin/outlets', ['name' => Normalizer::spaces((string) $name)], $token, $ip);
        $this->audit->record('outlet.created', 'outlet', (int) $o['id'], (string) $o['name'], [], (int) $o['id']);

        return ['id' => (int) $o['id'], 'name' => (string) $o['name']];
    }

    /** Renames or (de)activates an outlet in the Portal. Outlets are never erased: old contracts and sales refer to them. */
    public function update(int $id, array $data, ?string $token, string $ip): array
    {
        $this->ownerOnly();
        $this->get($id);
        $patch = [];
        if (isset($data['name']) && is_string($data['name'])) {
            $patch['name'] = Normalizer::spaces($data['name']);
        }
        if (in_array($data['status'] ?? null, ['active', 'inactive'], true)) {
            $patch['status'] = $data['status'];
        }
        if ($patch === []) {
            throw ApiException::badRequest('Tidak ada yang diubah.');
        }
        $o = $this->portal->send('PATCH', '/v1/admin/outlets/' . $id, $patch, $token, $ip);
        $this->audit->record(isset($patch['status']) ? 'outlet.' . ($patch['status'] === 'active' ? 'activated' : 'deactivated') : 'outlet.renamed', 'outlet', $id, (string) $o['name'], [], $id);
        Outlet::resolve($this->db, $this->actor->userId, $this->actor->roleKey, null);

        return $this->get($id);
    }

    /** Everything a contract keeps about its outlet. @return array<string, ?string> */
    public static function snapshot(array $p): array
    {
        $pr = $p['profile'];
        $region = implode(', ', array_filter([$pr['district'] !== null ? 'Kecamatan ' . $pr['district'] : null, Regions::regency($pr['regency_code']), Regions::province($pr['province_code'])]));
        $overnight = $pr['shift_start'] !== null && $pr['shift_end'] !== null && $pr['shift_end'] < $pr['shift_start'];

        return [
            'id' => (string) $p['id'], 'name' => $p['name'], 'phone' => $p['phone'],
            'address' => $pr['address'], 'region' => $region !== '' ? $region : null,
            // The company address on a contract is the address of the branch where the employee works.
            'address_full' => self::fullAddress($pr['address'], $pr['district'], $pr['regency_code'], $pr['province_code']),
            'city' => self::city($pr['regency_code']),
            'pic_name' => $pr['pic_name'], 'open_hours' => $p['work']['open_hours'], 'work_days' => $p['work']['work_days'],
            'shift_start' => Text::clock($pr['shift_start']), 'shift_end' => $pr['shift_end'] !== null ? Text::clock($pr['shift_end']) . ($overnight ? ' keesokan harinya' : '') : null,
            'break_rule' => null, 'other_info' => $pr['other_info'],
        ];
    }

    // ------------------------------------------------------------------ internals

    private function present(array $o): array
    {
        $p = $this->db->one('SELECT * FROM ct_outlet_profiles WHERE outlet_id = ?', [$o['id']]);
        $hm = static fn (mixed $t): ?string => $t === null ? null : substr((string) $t, 0, 5);
        $open = $hm($o['open_time']);
        $close = $hm($o['close_time']);
        $profile = [];
        foreach (['address', 'province_code', 'regency_code', 'district', 'pic_name', 'work_weekdays', 'open_time', 'close_time', 'shift_start', 'shift_end', 'other_info'] as $k) {
            $profile[$k] = in_array($k, ['open_time', 'close_time', 'shift_start', 'shift_end'], true) ? $hm($p[$k] ?? null) : ($p[$k] ?? null);
        }
        // Days and hours as text for the contract. A branch saved before the days could be ticked keeps its old
        // text until someone saves it again; nothing is guessed from it.
        $work = [
            'work_days' => $profile['work_weekdays'] !== null ? self::daysText($profile['work_weekdays']) : ($p['work_days'] ?? null),
            'open_hours' => $profile['open_time'] !== null && $profile['close_time'] !== null ? self::span($profile['open_time'], $profile['close_time']) : ($p['open_hours'] ?? null),
        ];
        $missing = [];
        foreach (['address' => 'Alamat lengkap', 'regency_code' => 'Kabupaten/kota', 'pic_name' => 'Penanggung jawab', 'open_hours' => 'Jam operasional', 'work_days' => 'Hari kerja', 'shift_start' => 'Jam masuk', 'shift_end' => 'Jam selesai'] as $k => $label) {
            if ((array_key_exists($k, $work) ? $work[$k] : $profile[$k]) === null) {
                $missing[] = ['key' => $k, 'label' => $label . ' cabang', 'where' => 'outlet'];
            }
        }

        return [
            'id' => (int) $o['id'], 'name' => (string) $o['name'], 'phone' => $o['phone'], 'active' => $o['status'] === 'active',
            'profile' => $profile,
            'work' => $work,
            // What was typed before days and hours became choices: shown in the form until the branch is saved again.
            'legacy' => $profile['work_weekdays'] === null && (($p['work_days'] ?? null) !== null || ($p['open_hours'] ?? null) !== null)
                ? ['work_days' => $p['work_days'] ?? null, 'open_hours' => $p['open_hours'] ?? null] : null,
            'region' => implode(', ', array_filter([Regions::regency($profile['regency_code']), Regions::province($profile['province_code'])])) ?: null,
            // Starting values taken from the Portal, so nothing has to be typed twice.
            'suggest' => ['address' => $o['location_kind'] === 'address' ? $o['location_text'] : null, 'open_time' => $open, 'close_time' => $close],
            'missing' => $missing,
            'updated_at' => $p['updated_at'] ?? null, 'updated_by' => $p['updated_by_name'] ?? null,
        ];
    }

    /** "123456" → "Senin sampai Sabtu"; "135" → "Senin, Rabu, dan Jumat". */
    public static function daysText(?string $days): ?string
    {
        $d = array_values(array_unique(array_map('intval', str_split(preg_replace('/[^1-7]/', '', (string) $days) ?? ''))));
        sort($d);
        if ($d === []) {
            return null;
        }
        if (count($d) === 7) {
            return 'Setiap hari (Senin sampai Minggu)';
        }
        $names = array_map(static fn (int $x): string => self::DAYS[$x], $d);
        if (count($d) >= 3 && $d[count($d) - 1] - $d[0] === count($d) - 1) {
            return $names[0] . ' sampai ' . $names[count($names) - 1];
        }
        if (count($names) === 1) {
            return $names[0];
        }

        return implode(', ', array_slice($names, 0, -1)) . (count($names) > 2 ? ',' : '') . ' dan ' . $names[count($names) - 1];
    }

    /** "08:00", "16:00" → "08.00 sampai 16.00"; an end before the start is on the next day. */
    public static function span(?string $from, ?string $to): ?string
    {
        if ($from === null || $to === null) {
            return null;
        }

        return Text::clock($from) . ' sampai ' . Text::clock($to) . (substr($to, 0, 5) < substr($from, 0, 5) ? ' keesokan harinya' : '');
    }

    /** "Kabupaten Badung" → "Badung": the place printed above the signatures. Nothing when the branch has no regency. */
    /**
     * Address with its district, regency and province, each added only when the address does not already end with it
     * ("…, Kec. Mengwi, Kabupaten Badung, Bali 80351" stays as typed). The first part (the street) is not looked at, so
     * "Jl. Bali" still gets ", Bali" added.
     */
    public static function fullAddress(?string $address, ?string $district, ?string $regencyCode, ?string $provinceCode): ?string
    {
        if ($address === null || trim($address) === '') {
            return null;
        }
        // "Kec. Mengwi" = "Mengwi", "Kabupaten Badung" = "Badung", "Bali 80351" = "Bali".
        $plain = static fn (string $x): string => trim((string) preg_replace(['/^(kec\.?|kecamatan|kab\.?|kabupaten|kota administrasi|kota|provinsi|prov\.?)\s+/u', '/\s+\d{5}$/u', '/\s+/u'], ['', '', ' '], mb_strtolower(trim($x))));
        $tail = array_map($plain, array_slice(explode(',', $address), 1));
        $has = static fn (string $name): bool => in_array($plain($name), $tail, true);
        $parts = [$address];
        if ($district !== null && $district !== '' && !$has($district)) {
            $parts[] = 'Kecamatan ' . $district;
        }
        $regency = Regions::regency($regencyCode);
        if ($regency !== null && !$has((string) self::city($regencyCode))) {
            $parts[] = $regency;
        }
        $province = Regions::province($provinceCode);
        if ($province !== null && !$has($province)) {
            $parts[] = $province;
        }

        return implode(', ', $parts);
    }

    public static function city(?string $regencyCode): ?string
    {
        $name = Regions::regency($regencyCode);

        return $name === null ? null : (string) preg_replace('/^(Kabupaten|Kota Administrasi|Kota)\s+/u', '', $name);
    }

    private function ownerOnly(): void
    {
        if (!$this->actor->isOwner()) {
            throw ApiException::forbidden('Menambah, mengganti nama, dan menonaktifkan cabang hanya dapat dilakukan oleh Owner.', 'owner_only');
        }
    }
}
