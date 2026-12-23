<?php

declare(strict_types=1);

namespace VanDamik\Karyawan\Domain;

use VanDamik\Karyawan\Core\Db;
use VanDamik\Karyawan\Core\Support;

/**
 * Works out an employee's planned shift for a business date:
 * a date override (libur / tukar jam) wins over the weekly schedule; no row = day off.
 * Times are local (APP_TIMEZONE); end <= start means the shift ends the next day.
 */
final class Schedule
{
    public const DAYS = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];

    /** @var array<int, array<int, array<string, mixed>>> employee => weekday => row */
    private array $weekly = [];
    /** @var array<int, array<string, array<string, mixed>>> employee => date => row */
    private array $overrides = [];

    /** @param list<int> $employeeIds */
    public function __construct(private readonly Db $db, array $employeeIds, string $from, string $to)
    {
        if ($employeeIds === []) {
            return;
        }
        $in = implode(',', array_map('intval', $employeeIds));
        foreach ($db->all("SELECT * FROM hr_schedules WHERE employee_id IN ($in)") as $r) {
            $this->weekly[(int) $r['employee_id']][(int) $r['weekday']] = $r;
        }
        foreach ($db->all("SELECT * FROM hr_schedule_overrides WHERE employee_id IN ($in) AND work_date BETWEEN ? AND ?", [$from, $to]) as $r) {
            $this->overrides[(int) $r['employee_id']][(string) $r['work_date']] = $r;
        }
    }

    public static function one(Db $db, int $employeeId, string $date): array
    {
        return (new self($db, [$employeeId], $date, $date))->forDate($employeeId, $date);
    }

    /**
     * @return array{scheduled: bool, source: string, start: ?string, end: ?string, start_local: ?string,
     *   end_local: ?string, overnight: bool, opening_duty: bool, closing_duty: bool, note: ?string}
     */
    public function forDate(int $employeeId, string $date): array
    {
        $o = $this->overrides[$employeeId][$date] ?? null;
        if ($o !== null) {
            if ((bool) $o['is_off'] || $o['start_time'] === null || $o['end_time'] === null) {
                return self::off('override', $o['note'] ?? null);
            }

            return self::build($date, (string) $o['start_time'], (string) $o['end_time'], (bool) $o['opening_duty'], (bool) $o['closing_duty'], 'override', $o['note'] ?? null);
        }
        $weekday = (int) (new \DateTimeImmutable($date . ' 12:00:00', Support::timezone()))->format('N');
        $w = $this->weekly[$employeeId][$weekday] ?? null;
        if ($w === null) {
            return self::off('weekly', null);
        }

        return self::build($date, (string) $w['start_time'], (string) $w['end_time'], (bool) $w['opening_duty'], (bool) $w['closing_duty'], 'weekly', null);
    }

    private static function off(string $source, ?string $note): array
    {
        return ['scheduled' => false, 'source' => $source, 'start' => null, 'end' => null, 'start_local' => null, 'end_local' => null,
            'overnight' => false, 'opening_duty' => false, 'closing_duty' => false, 'note' => $note];
    }

    private static function build(string $date, string $start, string $end, bool $open, bool $close, string $source, ?string $note): array
    {
        $tz = Support::timezone();
        $utc = new \DateTimeZone('UTC');
        $s = new \DateTimeImmutable($date . ' ' . $start, $tz);
        $e = new \DateTimeImmutable($date . ' ' . $end, $tz);
        $overnight = $e <= $s;
        if ($overnight) {
            $e = $e->modify('+1 day');
        }

        return [
            'scheduled' => true,
            'source' => $source,
            'start' => $s->setTimezone($utc)->format('Y-m-d H:i:s'),
            'end' => $e->setTimezone($utc)->format('Y-m-d H:i:s'),
            'start_local' => substr($start, 0, 5),
            'end_local' => substr($end, 0, 5),
            'overnight' => $overnight,
            'opening_duty' => $open,
            'closing_duty' => $close,
            'note' => $note,
        ];
    }

    /** Dates from..to inclusive (Y-m-d). @return list<string> */
    public static function dates(string $from, string $to): array
    {
        $out = [];
        $d = new \DateTimeImmutable($from . ' 12:00:00', new \DateTimeZone('UTC'));
        $end = new \DateTimeImmutable($to . ' 12:00:00', new \DateTimeZone('UTC'));
        for ($i = 0; $d <= $end && $i < 400; $i++, $d = $d->modify('+1 day')) {
            $out[] = $d->format('Y-m-d');
        }

        return $out;
    }

    /** Minutes between two UTC datetimes (b − a), never negative. */
    public static function minutes(?string $a, ?string $b): int
    {
        if ($a === null || $b === null) {
            return 0;
        }
        $diff = strtotime($b . ' UTC') - strtotime($a . ' UTC');

        return $diff > 0 ? intdiv($diff, 60) : 0;
    }
}
