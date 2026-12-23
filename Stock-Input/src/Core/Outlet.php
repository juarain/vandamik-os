<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Core;

/**
 * The outlet (cabang) this request works in, and the business date rules of that outlet.
 * MASTER COPY: shared/php/Outlet.php. Edit it there, then run: node shared/sync.mjs
 *
 * Outlets and "who works where" live in the Portal tables outlets and user_outlets. The browser only
 * names an outlet (header X-Outlet); whether this user may use it is decided here on every request:
 *   Owner → every outlet · everyone else → the outlets in user_outlets.
 * Owner/Admin with more than one outlet may also ask for "all" to read several outlets together.
 *
 * Rules for the rest of the code:
 *   reading   → always add Outlet::sql('t.outlet_id') to the WHERE clause
 *   one row   → Outlet::check($row['outlet_id']) right after loading it
 *   writing   → use Outlet::id() (refuses "all"); later changes use the outlet stored on the row
 *
 * Business date: a new day starts at the outlet's cutoff (default 02:00 local time), not at midnight.
 */
final class Outlet
{
    /** @var array<int, array<string, mixed>> outlets this user may use */
    private static array $allowed = [];
    private static ?int $active = null;
    private static bool $all = false;
    private static ?Db $db = null;
    /** @var array<int, array<string, mixed>> */
    private static array $known = [];
    private static ?string $organization = null;

    /** Before the user is known (public routes, scripts): the first outlet. */
    public static function boot(Db $db): void
    {
        self::$db = $db;
        self::$known = [];
        self::$organization = null;
        self::$allowed = [];
        self::$active = null;
        self::$all = false;
    }

    public static function resolve(Db $db, int $userId, string $roleKey, ?string $wanted): void
    {
        self::boot($db);
        $rows = self::rows();
        foreach ($rows as $o) {
            self::$known[(int) $o['id']] = $o;
        }
        if ($roleKey === 'owner') {
            $mine = $rows;
        } else {
            $ids = self::assigned($userId);
            // One outlet in the whole system: nobody has to be placed anywhere.
            $mine = $ids === [] && count($rows) === 1 ? $rows : array_values(array_filter($rows, static fn (array $o): bool => in_array((int) $o['id'], $ids, true)));
            if ($roleKey !== 'admin') {
                $mine = array_values(array_filter($mine, static fn (array $o): bool => $o['status'] === 'active'));
            }
        }
        if ($mine === []) {
            throw ApiException::forbidden('Anda belum ditempatkan di cabang mana pun. Minta Owner atau Admin menempatkan Anda di Portal.', 'no_outlet');
        }
        foreach ($mine as $o) {
            self::$allowed[(int) $o['id']] = $o;
        }
        $wanted = trim((string) $wanted);
        if ($wanted === 'all' && count(self::$allowed) > 1 && in_array($roleKey, ['owner', 'admin'], true)) {
            self::$all = true;
        } elseif ($wanted !== '' && $wanted !== 'all') {
            if (!ctype_digit($wanted) || !isset(self::$allowed[(int) $wanted])) {
                throw ApiException::forbidden('Anda tidak memiliki akses ke cabang ini.', 'outlet_forbidden');
            }
            self::$active = (int) $wanted;
        }
        // Work that is still open decides for an employee, whatever was chosen in the browser.
        if ($roleKey !== 'owner' && $roleKey !== 'admin' && count(self::$allowed) > 1) {
            self::$active = self::openWork($userId) ?? self::$active;
        }
        if (self::$active === null) {
            $open = array_filter(self::$allowed, static fn (array $o): bool => $o['status'] === 'active');
            self::$active = (int) array_key_first($open !== [] ? $open : self::$allowed);
        }
    }

    /** Works as another outlet for the duration of $fn (background work that follows a row's own outlet). */
    public static function within(int $outletId, callable $fn): mixed
    {
        [$active, $all, $allowed] = [self::$active, self::$all, self::$allowed];
        self::$active = $outletId;
        self::$all = false;
        self::$allowed[$outletId] ??= self::get($outletId);
        try {
            return $fn();
        } finally {
            [self::$active, self::$all, self::$allowed] = [$active, $all, $allowed];
        }
    }

    // ------------------------------------------------------------------ scope

    /** The outlet to write to. Refused while the user looks at all outlets together. */
    public static function id(): int
    {
        if (self::$all) {
            throw ApiException::conflict('Pilih satu cabang dulu di bagian atas, lalu ulangi.', 'outlet_required');
        }
        if (self::current()['status'] !== 'active') {
            throw ApiException::conflict('Cabang ini sedang nonaktif. Datanya hanya bisa dilihat.', 'outlet_inactive');
        }

        return (int) self::current()['id'];
    }

    public static function isAll(): bool
    {
        return self::$all;
    }

    /** @return list<int> outlets whose rows this request may read */
    public static function ids(): array
    {
        return self::$all ? array_keys(self::$allowed) : [(int) self::current()['id']];
    }

    /** Condition for a WHERE clause, e.g. "t.outlet_id = 2" or "t.outlet_id IN (1,2)". */
    public static function sql(string $column = 'outlet_id'): string
    {
        $ids = self::ids();

        return count($ids) === 1 ? $column . ' = ' . $ids[0] : $column . ' IN (' . implode(',', $ids) . ')';
    }

    /** Stock per item in the chosen outlet(s), to JOIN as a table: item_id, on_hand, updated_at. */
    public static function stock(): string
    {
        return '(SELECT item_id, SUM(on_hand) AS on_hand, MAX(updated_at) AS updated_at FROM inventory_stock_balances WHERE ' . self::sql() . ' GROUP BY item_id)';
    }

    public static function allows(int|string|null $outletId): bool
    {
        return in_array((int) $outletId, self::ids(), true);
    }

    /** May this user see this outlet at all, whichever outlet is chosen now? (photos opened by their address) */
    public static function permits(int|string|null $outletId): bool
    {
        return self::$allowed === [] ? (int) $outletId === (int) self::current()['id'] : isset(self::$allowed[(int) $outletId]);
    }

    /** Does this user look after every outlet? Needed to change things that apply to all of them. */
    public static function coversAll(): bool
    {
        return count(self::$allowed) === count(self::rows());
    }

    /** A row of another outlet answers "tidak ditemukan", so nothing about it is revealed. */
    public static function check(int|string|null $outletId, string $message = 'Data tidak ditemukan di cabang ini.'): int
    {
        if (!self::allows($outletId)) {
            throw ApiException::notFound($message);
        }

        return (int) $outletId;
    }

    // ------------------------------------------------------------------ outlet data

    /** @return array<string, mixed> */
    public static function current(): array
    {
        if (self::$active !== null) {
            return self::$allowed[self::$active] ?? self::get(self::$active);
        }
        $rows = self::$db !== null ? self::rows() : [];

        return $rows[0] ?? self::fallback();
    }

    /** @return array<string, mixed> any outlet by id, also one outside the scope (for names and settings) */
    public static function get(int $id): array
    {
        if (!isset(self::$known[$id]) && self::$db !== null) {
            foreach (self::rows() as $o) {
                self::$known[(int) $o['id']] = $o;
            }
        }

        return self::$known[$id] ?? ['id' => $id] + self::fallback();
    }

    public static function name(int|string|null $id): ?string
    {
        return $id === null ? null : (string) self::get((int) $id)['name'];
    }

    /** The business the outlets belong to ("Warung Van Damik"). An outlet name never repeats it. */
    public static function organization(): string
    {
        if (self::$organization === null) {
            try {
                $name = self::$db?->scalar('SELECT name FROM organizations ORDER BY id LIMIT 1');
            } catch (\PDOException) {
                $name = null; // the Portal database was not updated yet
            }
            self::$organization = is_string($name) && $name !== '' ? $name : 'Warung Van Damik';
        }

        return self::$organization;
    }

    /** "Warung Van Damik · Outlet - Buduk": wherever the outlet has to be recognised on its own. */
    public static function fullName(int|string|null $id): ?string
    {
        return $id === null ? null : self::organization() . ' · ' . self::name($id);
    }

    /** @return list<array<string, mixed>> every active outlet (background work) */
    public static function every(): array
    {
        return self::$db === null ? [self::fallback()] : self::rows();
    }

    /** For /me: what the browser needs to show the outlet picker and to format times. */
    public static function toArray(): array
    {
        $row = static fn (array $o): array => ['id' => (int) $o['id'], 'name' => (string) $o['name'], 'active' => $o['status'] === 'active'];

        return [
            'organization' => self::organization(),
            'current' => self::$all ? null : $row(self::current()),
            'all' => self::$all,
            'covers_all' => self::coversAll(),
            'items' => array_values(array_map($row, self::$allowed)),
            'timezone' => self::timezone()->getName(),
            'today' => self::businessDate(),
            'open_time' => self::hm(self::current()['open_time']),
            'close_time' => self::hm(self::current()['close_time']),
            'closing_start_time' => self::hm(self::current()['closing_start_time']),
            'day_cutoff' => self::hm(self::current()['day_cutoff']),
        ];
    }

    // ------------------------------------------------------------------ business date

    public static function timezone(?int $outletId = null): \DateTimeZone
    {
        $o = $outletId !== null ? self::get($outletId) : self::current();
        try {
            return new \DateTimeZone((string) $o['timezone']);
        } catch (\Exception) {
            return new \DateTimeZone('Asia/Makassar');
        }
    }

    /** The business date a moment (UTC, default now) belongs to in this outlet. */
    public static function businessDate(?string $utc = null, ?int $outletId = null): string
    {
        $o = $outletId !== null ? self::get($outletId) : self::current();
        $local = (new \DateTimeImmutable($utc ?? 'now', new \DateTimeZone('UTC')))->setTimezone(self::timezone($outletId));
        $date = $local->format('Y-m-d');

        return $local->format('H:i') < self::cutoff($o) ? self::addDays($date, -1) : $date;
    }

    /** UTC [start, endExclusive] of business dates from..to. @return array{0: string, 1: string} */
    public static function range(string $from, string $to, ?int $outletId = null): array
    {
        $o = $outletId !== null ? self::get($outletId) : self::current();
        $at = static fn (string $d): string => (new \DateTimeImmutable($d . ' ' . self::cutoff($o) . ':00', self::timezone($outletId)))
            ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');

        return [$at($from), $at(self::addDays($to, 1))];
    }

    /** A wall-clock time on a business date → UTC. Times before the cutoff are in the night after it. */
    public static function moment(string $businessDate, string $time, ?int $outletId = null): string
    {
        $o = $outletId !== null ? self::get($outletId) : self::current();
        $hm = substr($time, 0, 5);
        $date = $hm < self::cutoff($o) ? self::addDays($businessDate, 1) : $businessDate;

        return (new \DateTimeImmutable($date . ' ' . $hm . ':00', self::timezone($outletId)))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * When may the closing steps of this business date start (UTC)? null = any time.
     * Someone who closes the store waits for the outlet's closing hour. Someone who only hands over during
     * the day may finish the same number of minutes before the end of their own shift.
     */
    public static function closingOpensAt(int $outletId, string $businessDate, bool $closingDuty, ?string $shiftEndUtc = null): ?string
    {
        $o = self::get($outletId);
        if ($o['closing_start_time'] === null) {
            return null;
        }
        $store = self::moment($businessDate, (string) $o['closing_start_time'], $outletId);
        if ($closingDuty || $o['close_time'] === null || $shiftEndUtc === null) {
            return $closingDuty ? $store : null;
        }
        $min = static fn (string $t): int => (int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2);
        $margin = ($min((string) $o['close_time']) - $min((string) $o['closing_start_time']) + 1440) % 1440;

        return min($store, gmdate('Y-m-d H:i:s', strtotime($shiftEndUtc . ' UTC') - $margin * 60));
    }

    /** "21.50" for a UTC moment, in the outlet's time. */
    public static function clock(string $utc, ?int $outletId = null): string
    {
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(self::timezone($outletId))->format('H.i');
    }

    public static function addDays(string $date, int $days): string
    {
        return (new \DateTimeImmutable($date . ' 12:00:00', new \DateTimeZone('UTC')))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
    }

    // ------------------------------------------------------------------ internals

    private static function cutoff(array $o): string
    {
        return self::hm($o['day_cutoff']) ?? '02:00';
    }

    private static function hm(mixed $t): ?string
    {
        return $t === null || $t === '' ? null : substr((string) $t, 0, 5);
    }

    /** @return list<array<string, mixed>> */
    private static function rows(): array
    {
        try {
            $rows = self::$db?->all('SELECT id, name, phone, location_text, location_kind, timezone, open_time, close_time, closing_start_time, day_cutoff, status FROM outlets ORDER BY sort_order, id') ?? [];
        } catch (\PDOException) {
            $rows = []; // The Portal database was not updated yet: one outlet, as before.
        }

        return $rows !== [] ? $rows : [self::fallback()];
    }

    /** @return list<int> */
    private static function assigned(int $userId): array
    {
        try {
            return array_map(static fn (array $r): int => (int) $r['outlet_id'], self::$db?->all('SELECT outlet_id FROM user_outlets WHERE user_id = ?', [$userId]) ?? []);
        } catch (\PDOException) {
            return [1];
        }
    }

    /** The outlet where this person is clocked in or has the cashier open. */
    private static function openWork(int $userId): ?int
    {
        foreach (["SELECT outlet_id FROM hr_attendance WHERE user_id = ? AND status = 'open' ORDER BY work_date DESC LIMIT 1",
            "SELECT outlet_id FROM pos_shifts WHERE open_cashier_id = ? AND status = 'open' LIMIT 1"] as $sql) {
            try {
                $id = self::$db?->scalar($sql, [$userId]);
            } catch (\PDOException) {
                continue; // that app is not installed
            }
            if ($id !== null && $id !== false && isset(self::$allowed[(int) $id])) {
                return (int) $id;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private static function fallback(): array
    {
        return ['id' => 1, 'name' => 'Outlet - Utama', 'phone' => null, 'location_text' => null, 'location_kind' => null,
            'timezone' => Env::get('APP_TIMEZONE', 'Asia/Makassar') ?? 'Asia/Makassar', 'open_time' => null, 'close_time' => null,
            'closing_start_time' => null, 'day_cutoff' => '02:00:00', 'status' => 'active'];
    }
}
