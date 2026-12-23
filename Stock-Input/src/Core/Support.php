<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Core;

/**
 * Small helpers shared by the services: local time, document numbers, IDs.
 * MASTER COPY: shared/php/Support.php. Edit it there, then run: node shared/sync.mjs
 *
 * "Today" is the BUSINESS DATE of the outlet this request works in (see Outlet): until the outlet's
 * cutoff hour (default 02:00) it is still the day before.
 */
final class Support
{
    public static function timezone(): \DateTimeZone
    {
        return Outlet::timezone();
    }

    /** Today's business date of the outlet (Y-m-d). */
    public static function today(): string
    {
        return Outlet::businessDate();
    }

    /** The calendar date on the wall (Y-m-d), also after midnight. */
    public static function calendarToday(): string
    {
        return (new \DateTimeImmutable('now', self::timezone()))->format('Y-m-d');
    }

    /** Offset such as "+08:00" for CONVERT_TZ (works without MySQL time zone tables). */
    public static function sqlOffset(): string
    {
        return (new \DateTimeImmutable('now', self::timezone()))->format('P');
    }

    /**
     * Business dates → UTC datetimes [start, endExclusive] for WHERE created_at >= ? AND created_at < ?.
     * Rows that carry their own business_date must be filtered on that column instead.
     *
     * @return array{0: string, 1: string}
     */
    public static function utcRange(string $fromDate, string $toDate): array
    {
        return Outlet::range($fromDate, $toDate);
    }

    public static function nowUtc(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    /** Next document number for today, e.g. PB-261105-0001. Safe under concurrent requests. */
    public static function nextNumber(Db $db, string $table, string $key, string $prefix): string
    {
        $period = (new \DateTimeImmutable('now', self::timezone()))->format('ymd');
        $db->run(
            "INSERT INTO {$table} (seq_key, period, last_value) VALUES (?, ?, LAST_INSERT_ID(1))
             ON DUPLICATE KEY UPDATE last_value = LAST_INSERT_ID(last_value + 1)",
            [$key, $period]
        );
        $n = (int) $db->scalar('SELECT LAST_INSERT_ID()');

        return sprintf('%s-%s-%04d', $prefix, $period, $n);
    }

    public static function isUuidish(?string $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{16,64}$/', $value) === 1;
    }

    /** Pagination helper → [limit, offset, page]. @return array{0: int, 1: int, 2: int} */
    public static function page(Request $request, int $perPage = 30): array
    {
        $page = $request->queryInt('page', 1, 1, 100000);
        $limit = $request->queryInt('per_page', $perPage, 1, 200);

        return [$limit, ($page - 1) * $limit, $page];
    }

    /** Escapes LIKE wildcards in user search text. */
    public static function like(string $text): string
    {
        return '%' . addcslashes($text, '%_\\') . '%';
    }
}
