<?php

declare(strict_types=1);

namespace VanDamik\Panduan\Core;

/** Small helpers shared by the services: local time, document numbers, IDs. */
final class Support
{
    private static ?\DateTimeZone $tz = null;

    public static function timezone(): \DateTimeZone
    {
        if (self::$tz === null) {
            try {
                self::$tz = new \DateTimeZone(Env::get('APP_TIMEZONE', 'Asia/Makassar') ?? 'Asia/Makassar');
            } catch (\Exception) {
                self::$tz = new \DateTimeZone('Asia/Makassar');
            }
        }

        return self::$tz;
    }

    /** Today's date in the business timezone (Y-m-d). */
    public static function today(): string
    {
        return (new \DateTimeImmutable('now', self::timezone()))->format('Y-m-d');
    }

    /** Offset such as "+08:00" for CONVERT_TZ (works without MySQL time zone tables). */
    public static function sqlOffset(): string
    {
        return (new \DateTimeImmutable('now', self::timezone()))->format('P');
    }

    /**
     * Local date range → UTC datetimes [start, endExclusive] for WHERE created_at >= ? AND created_at < ?.
     *
     * @return array{0: string, 1: string}
     */
    public static function utcRange(string $fromDate, string $toDate): array
    {
        $tz = self::timezone();
        $utc = new \DateTimeZone('UTC');
        $start = (new \DateTimeImmutable($fromDate . ' 00:00:00', $tz))->setTimezone($utc);
        $end = (new \DateTimeImmutable($toDate . ' 00:00:00', $tz))->modify('+1 day')->setTimezone($utc);

        return [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')];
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
