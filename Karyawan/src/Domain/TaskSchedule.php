<?php

declare(strict_types=1);

namespace VanDamik\Karyawan\Domain;

use VanDamik\Karyawan\Core\Db;
use VanDamik\Karyawan\Core\Input;
use VanDamik\Karyawan\Core\Outlet;

/**
 * When is a task of the opening/closing report due, in which outlet, and for which group of employees?
 *
 *   daily    every business date
 *   weekly   on the chosen weekdays (1 = Senin … 7 = Minggu)
 *   monthly  on the chosen dates of the month (31 = the last day in shorter months)
 *   dates    on the chosen dates only
 *   interval every N days (1–365), counted from a start date (freq_start): start, start + N, start + 2N, …
 *
 * All dates are business dates of the outlet. A weekly/monthly/dated task that was not done on its day stays
 * on the list as "Terlambat" until it is done or its next day comes. Nothing is ever late because of days
 * before the schedule was set (freq_since). Reports keep their own copy, so a change never touches them.
 */
final class TaskSchedule
{
    public const FREQ = ['daily' => 'Setiap hari', 'weekly' => 'Setiap minggu', 'monthly' => 'Setiap bulan', 'dates' => 'Tanggal tertentu', 'interval' => 'Setiap beberapa hari'];
    public const MAX_EVERY = 365;
    private const DAYS = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];

    // ------------------------------------------------------------------ calculation

    /** Latest due date on or before $date, or null. */
    public static function lastDue(array $item, string $date): ?string
    {
        $freq = (string) ($item['freq'] ?? 'daily');
        if ($freq === 'daily') {
            return $date;
        }
        $since = $item['freq_since'] ?? null;
        if ($freq === 'interval') {
            [$every, $start] = self::interval($item);
            $diff = $every === null ? -1 : self::dayNo($date) - self::dayNo($start);
            if ($diff < 0) {
                return null;
            }
            $due = Outlet::addDays($start, $diff - $diff % $every);

            return $since !== null && $due < $since ? null : $due;
        }
        if ($freq === 'dates') {
            $past = array_filter(self::days($item), static fn (string $d): bool => $d <= $date && ($since === null || $d >= $since));

            return $past === [] ? null : max($past);
        }
        for ($i = 0, $d = $date; $i <= 62; $i++, $d = Outlet::addDays($d, -1)) {
            if ($since !== null && $d < $since) {
                return null;
            }
            if (self::matches($item, $d)) {
                return $d;
            }
        }

        return null;
    }

    /** First due date on or after $date, or null. */
    public static function nextDue(array $item, string $date): ?string
    {
        $freq = (string) ($item['freq'] ?? 'daily');
        if ($freq === 'daily') {
            return $date;
        }
        if ($freq === 'interval') {
            [$every, $start] = self::interval($item);
            if ($every === null) {
                return null;
            }
            $diff = self::dayNo($date) - self::dayNo($start);

            return $diff <= 0 ? $start : Outlet::addDays($start, intdiv($diff + $every - 1, $every) * $every);
        }
        if ($freq === 'dates') {
            $next = array_filter(self::days($item), static fn (string $d): bool => $d >= $date);

            return $next === [] ? null : min($next);
        }
        for ($i = 0, $d = $date; $i <= 62; $i++, $d = Outlet::addDays($d, 1)) {
            if (self::matches($item, $d)) {
                return $d;
            }
        }

        return null;
    }

    private static function matches(array $item, string $date): bool
    {
        $days = self::days($item);
        if ($item['freq'] === 'weekly') {
            return in_array((new \DateTimeImmutable($date . ' 12:00:00'))->format('N'), $days, true);
        }
        $d = (int) substr($date, 8, 2);
        $last = (int) (new \DateTimeImmutable($date . ' 12:00:00'))->format('t');

        return in_array((string) $d, $days, true) || ($d === $last && array_filter($days, static fn (string $x): bool => (int) $x > $last) !== []);
    }

    /** @return array{0: ?int, 1: ?string} every N days, from this date — [null, null] when incomplete */
    private static function interval(array $item): array
    {
        $every = (int) ($item['freq_every'] ?? 0);
        $start = (string) ($item['freq_start'] ?? '');

        return $every >= 1 && preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) === 1 ? [$every, $start] : [null, null];
    }

    /** Day number of a calendar date; the same everywhere, whatever the server's time zone or daylight saving. */
    private static function dayNo(string $date): int
    {
        return intdiv(gmmktime(0, 0, 0, (int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)), 86400);
    }

    /** @return list<string> */
    private static function days(array $item): array
    {
        return array_values(array_filter(explode(',', (string) ($item['freq_days'] ?? '')), static fn (string $x): bool => $x !== ''));
    }

    // ------------------------------------------------------------------ what to do on a business date

    /**
     * Tasks to do in this outlet on this business date, each with its due_date.
     *
     * @return list<array<string, mixed>>
     */
    public static function due(Db $db, string $kind, int $outletId, string $date): array
    {
        $items = self::active($db, $kind, $outletId);
        $done = self::lastDone($db, $kind, $outletId, $date);
        $out = [];
        foreach ($items as $i) {
            $due = self::lastDue($i, $date);
            if ($due === null || ($due < $date && ($done[(int) $i['id']] ?? '') >= $due)) {
                continue;
            }
            $out[] = $i + ['due_date' => $due];
        }

        return $out;
    }

    /**
     * The active tasks of one report in one outlet, in the order chosen for that outlet. A task that was never
     * placed (a new one) comes last. @return list<array<string, mixed>>
     */
    public static function active(Db $db, string $kind, int $outletId): array
    {
        return $db->all(
            "SELECT i.* FROM hr_checklist_items i LEFT JOIN hr_checklist_order o ON o.checklist_item_id = i.id AND o.outlet_id = ? AND o.kind = ?
             WHERE i.kind IN (?, 'both') AND i.is_active = 1 AND (i.outlet_id IS NULL OR i.outlet_id = ?) ORDER BY o.position IS NULL, o.position, i.sort_order, i.id",
            [$outletId, $kind, $kind, $outletId]
        );
    }

    /**
     * task id => last business date (before $before) it was done in a sent report of this outlet. A task for both
     * reports is done once per report; a task that was moved to the other report keeps what was done before.
     * @return array<int, string>
     */
    public static function lastDone(Db $db, string $kind, int $outletId, string $before): array
    {
        $out = [];
        foreach ($db->all(
            "SELECT i.checklist_item_id AS id, MAX(r.business_date) AS d FROM hr_store_report_items i JOIN hr_store_reports r ON r.id = i.report_id
             JOIN hr_checklist_items t ON t.id = i.checklist_item_id
             WHERE i.checked = 1 AND (t.kind <> 'both' OR r.kind = ?) AND r.outlet_id = ? AND r.status = 'submitted' AND r.business_date < ? GROUP BY i.checklist_item_id",
            [$kind, $outletId, $before]
        ) as $r) {
            $out[(int) $r['id']] = (string) $r['d'];
        }

        return $out;
    }

    /** upcoming | due | done | late — as shown to the Admin for one outlet today. */
    public static function status(array $item, string $today, ?string $doneBefore, bool $doneToday): string
    {
        if ($doneToday) {
            return 'done';
        }
        $due = self::lastDue($item, $today);
        if ($due === null) {
            return 'upcoming';
        }
        if ($due === $today) {
            return 'due';
        }

        return $doneBefore !== null && $doneBefore >= $due ? 'done' : 'late';
    }

    // ------------------------------------------------------------------ employee groups (jabatan)

    /** @return list<string> */
    public static function positions(array $item): array
    {
        $p = json_decode((string) ($item['positions'] ?? ''), true);

        return is_array($p) ? array_values(array_filter($p, 'is_string')) : [];
    }

    public static function isFor(array $item, ?string $position): bool
    {
        $p = self::positions($item);

        return $p === [] || in_array(self::norm((string) $position), array_map([self::class, 'norm'], $p), true);
    }

    private static function norm(string $s): string
    {
        return mb_strtolower(trim($s));
    }

    // ------------------------------------------------------------------ input and display

    /** @return array{positions: ?string, freq: string, freq_days: ?string, freq_every: ?int, freq_start: ?string} */
    public static function read(Input $in): array
    {
        $freq = $in->enum('freq', array_keys(self::FREQ), 'daily', 'Frekuensi') ?? 'daily';
        $days = [];
        if ($freq === 'weekly' || $freq === 'monthly') {
            $max = $freq === 'weekly' ? 7 : 31;
            foreach ($in->list('freq_days', false, 31, 'Hari') as $d) {
                if (!is_numeric($d) || (int) $d < 1 || (int) $d > $max) {
                    $in->error('freq_days', $freq === 'weekly' ? 'Hari tidak valid.' : 'Tanggal tidak valid (1–31).');
                    break;
                }
                $days[(int) $d] = (string) (int) $d;
            }
            ksort($days);
            if ($days === []) {
                $in->error('freq_days', $freq === 'weekly' ? 'Pilih minimal satu hari.' : 'Pilih minimal satu tanggal.');
            }
        } elseif ($freq === 'dates') {
            foreach ($in->list('freq_days', false, 60, 'Tanggal') as $d) {
                if (!is_string($d) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                    $in->error('freq_days', 'Tanggal tidak valid.');
                    break;
                }
                $days[$d] = $d;
            }
            ksort($days);
            if ($days === []) {
                $in->error('freq_days', 'Pilih minimal satu tanggal.');
            }
        }
        $every = $start = null;
        if ($freq === 'interval') {
            $raw = $in->raw('freq_every');
            $ok = is_int($raw) || is_string($raw) && preg_match('/^\s*\d{1,3}\s*$/', $raw) === 1;
            if ($raw === null || $raw === '') {
                $in->error('freq_every', 'Isi setiap berapa hari tugas ini dikerjakan.');
            } elseif (!$ok || (int) $raw < 1 || (int) $raw > self::MAX_EVERY) {
                $in->error('freq_every', 'Isi angka 1 sampai ' . self::MAX_EVERY . ' hari.');
            }
            $every = $ok && (int) $raw >= 1 && (int) $raw <= self::MAX_EVERY ? (int) $raw : null;
            $start = $in->date('freq_start', true, 'Tanggal mulai');
        }
        $positions = [];
        foreach ($in->list('positions', false, 20, 'Kelompok karyawan') as $p) {
            $p = is_string($p) ? trim($p) : '';
            if ($p === '' || mb_strlen($p) > 80) {
                $in->error('positions', 'Kelompok karyawan tidak valid.');
                break;
            }
            $positions[self::norm($p)] = $p;
        }
        $json = $positions === [] ? null : (string) json_encode(array_values($positions), JSON_UNESCAPED_UNICODE);
        if ($json !== null && mb_strlen($json) > 500) {
            $in->error('positions', 'Terlalu banyak kelompok karyawan.');
        }

        return ['positions' => $json, 'freq' => $freq, 'freq_days' => $days === [] ? null : implode(',', array_values($days)), 'freq_every' => $every, 'freq_start' => $start];
    }

    public static function toArray(array $item): array
    {
        $freq = (string) ($item['freq'] ?? 'daily');

        [$every, $start] = self::interval($item);

        return ['freq' => $freq, 'freq_days' => $freq === 'dates' ? self::days($item) : array_map('intval', self::days($item)),
            'every' => $freq === 'interval' ? $every : null, 'start' => $freq === 'interval' ? $start : null, 'label' => self::label($item)];
    }

    public static function label(array $item): string
    {
        $freq = (string) ($item['freq'] ?? 'daily');
        $days = self::days($item);

        return match ($freq) {
            'weekly' => 'Setiap ' . self::join(array_map(static fn (string $d): string => self::DAYS[(int) $d] ?? $d, $days)),
            'monthly' => 'Setiap tanggal ' . self::join($days),
            'interval' => (int) ($item['freq_every'] ?? 0) <= 1 ? 'Setiap hari' : 'Setiap ' . (int) $item['freq_every'] . ' hari',
            'dates' => count($days) === 1 ? 'Tanggal ' . self::short($days[0]) : count($days) . ' tanggal tertentu',
            default => 'Setiap hari',
        };
    }

    private static function short(string $d): string
    {
        return ((int) substr($d, 8, 2)) . '/' . ((int) substr($d, 5, 2)) . '/' . substr($d, 0, 4);
    }

    /** @param list<string> $parts */
    private static function join(array $parts): string
    {
        $last = array_pop($parts);

        return $parts === [] ? (string) $last : implode(', ', $parts) . ' dan ' . $last;
    }
}
