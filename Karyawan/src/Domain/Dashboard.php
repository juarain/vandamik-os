<?php

declare(strict_types=1);

namespace VanDamik\Karyawan\Domain;

use VanDamik\Karyawan\Auth\Actor;
use VanDamik\Karyawan\Core\ApiException;
use VanDamik\Karyawan\Core\Audit;
use VanDamik\Karyawan\Core\Db;
use VanDamik\Karyawan\Core\Decimal;
use VanDamik\Karyawan\Core\Outlet;
use VanDamik\Karyawan\Core\Support;

/** Employee "Hari ini" screen and the admin operational overview — real records only. */
final class Dashboard
{
    public function __construct(
        private readonly Db $db,
        private readonly Actor $actor,
        private readonly Audit $audit,
        private readonly array $settings,
    ) {
    }

    public function today(): array
    {
        $this->actor->require('self.work', 'Anda tidak memiliki izin.');
        $e = Employees::byUser($this->db, $this->actor->userId);
        if ($e === null) {
            return ['employee' => null, 'not_employee' => true, 'today' => Support::today()];
        }
        $emp = new Employees($this->db, $this->actor, $this->audit);
        $emp->syncFromPortal();
        $e = Employees::byUser($this->db, $this->actor->userId) ?? $e;
        $flow = Flow::build($this->db, $e, $this->settings);
        $today = Support::today();
        $week = [];
        $last = Outlet::addDays($today, 6);
        $sched = new Schedule($this->db, [(int) $e['id']], $today, $last);
        foreach (Schedule::dates($today, $last) as $d) {
            $week[] = ['date' => $d] + $sched->forDate((int) $e['id'], $d);
        }
        $recent = $this->db->all('SELECT * FROM hr_attendance WHERE employee_id = ? ORDER BY work_date DESC LIMIT 7', [(int) $e['id']]);

        return [
            'employee' => $emp->row($e),
            'not_employee' => false,
            'today' => $today,
            'server_time' => Support::nowUtc(),
            'flow' => $flow,
            'rules' => [
                'location' => (bool) $this->settings['location_enabled'] && $this->settings['location_lat'] !== null,
                'radius_m' => (int) $this->settings['location_radius_m'],
                'photo' => (bool) $this->settings['attendance_photo_required'],
            ],
            'week' => $week,
            'estimate' => (new Payroll($this->db, $this->actor, $this->audit))->estimate($e),
            'recent_attendance' => array_map([Attendance::class, 'row'], $recent),
            'activity' => Activity::rows($this->db->all('SELECT * FROM hr_audit_logs WHERE actor_id = ? ORDER BY id DESC LIMIT 10', [$this->actor->userId])),
        ];
    }

    public function overview(?string $date): array
    {
        $this->actor->require('hr.view', 'Anda tidak memiliki izin melihat dashboard admin.');
        $today = Support::today();
        $date ??= $today;
        $pos = new PosLink($this->db);
        (new Employees($this->db, $this->actor, $this->audit))->syncFromPortal();
        // Who belongs to the chosen outlet(s), plus who worked there that day.
        $employees = Employees::withoutManagers($this->db, $this->db->all(
            "SELECT * FROM hr_employees e WHERE (e.deleted_at IS NULL AND e.status = 'active' AND " . Outlet::sql('e.outlet_id') . ')
               OR EXISTS (SELECT 1 FROM hr_attendance a WHERE a.employee_id = e.id AND a.work_date = ? AND ' . Outlet::sql('a.outlet_id') . ') ORDER BY e.full_name',
            [$date]
        ));
        $sched = new Schedule($this->db, array_map(static fn (array $e): int => (int) $e['id'], $employees), $date, $date);
        $rows = [];
        $c = ['employees' => count($employees), 'scheduled' => 0, 'clocked_in' => 0, 'not_in' => 0, 'late' => 0, 'on_duty' => 0, 'finished' => 0, 'worked_minutes' => 0];
        $now = Support::nowUtc();
        foreach ($employees as $e) {
            $plan = Outlet::within((int) $e['outlet_id'], static fn (): array => $sched->forDate((int) $e['id'], $date));
            $flow = Flow::build($this->db, $e, $this->settings, $pos, $date);
            $att = $flow['attendance'];
            $c['scheduled'] += $plan['scheduled'] ? 1 : 0;
            if ($att !== null) {
                $c['clocked_in']++;
                $c['late'] += $att['status_in'] === 'late' ? 1 : 0;
                $c['on_duty'] += $att['status'] === 'open' ? 1 : 0;
                $c['finished'] += $att['status'] === 'closed' ? 1 : 0;
                $c['worked_minutes'] += $att['status'] === 'closed' ? (int) $att['worked_minutes'] : Schedule::minutes($att['clock_in_at'], $now);
            } elseif ($plan['scheduled']) {
                $c['not_in']++;
            }
            $rows[] = [
                'employee' => ['id' => (int) $e['id'], 'full_name' => $e['full_name'], 'position' => $e['position'], 'outlet_name' => Outlet::name($att['outlet_id'] ?? $e['outlet_id']), 'photo' => $e['photo_id'] !== null ? 'photos/' . (int) $e['photo_id'] : null],
                'schedule' => $plan,
                'attendance' => $att,
                'status' => $flow['status'],
                'steps' => array_map(static fn (array $s): array => ['key' => $s['key'], 'label' => $s['label'], 'phase' => $s['phase'], 'state' => $s['state']], array_merge($flow['opening'], $flow['closing']['steps'] ?? [])),
                'complete' => $flow['complete'],
                'shift' => $flow['shift'],
                'late_not_in' => $att === null && $plan['scheduled'] && $plan['start'] !== null && $now > $plan['start'],
            ];
        }
        $shifts = $pos->shiftsOn($date);
        $stores = [];
        foreach (Outlet::ids() as $oid) {
            $reports = Flow::storeReports($this->db, $date, $oid);
            $stores[] = [
                'outlet_id' => $oid, 'outlet_name' => Outlet::name($oid),
                'opening' => $reports['opening'], 'opening_tasks' => count(TaskSchedule::due($this->db, 'opening', $oid, $date)),
                'closing' => $reports['closing'], 'closing_tasks' => count(TaskSchedule::due($this->db, 'closing', $oid, $date)),
                'stock' => StockLink::report($this->db, $date, $oid), 'stock_items_due' => StockLink::due($this->db, $date, $oid),
            ];
        }
        $estimate = null;
        if ($this->actor->can('payroll.manage')) {
            $payroll = new Payroll($this->db, $this->actor, $this->audit);
            $total = '0';
            $n = 0;
            foreach ($employees as $e) {
                if ($e['pay_type'] === 'none') {
                    continue;
                }
                $total = Decimal::add($total, $payroll->estimate($e)['net'], 2);
                $n++;
            }
            $estimate = ['net' => $total, 'employees' => $n];
        }

        return [
            'date' => $date,
            'is_today' => $date === $today,
            'counts' => $c,
            'employees' => $rows,
            'stores' => $stores,
            'stock_pending_review' => StockLink::pending($this->db),
            // Sessions of earlier days that were never finished: they block the next clock-in and the payroll.
            'unfinished' => array_map([Attendance::class, 'row'], $this->db->all(
                "SELECT a.*, e.full_name FROM hr_attendance a JOIN hr_employees e ON e.id = a.employee_id WHERE a.status = 'open' AND a.work_date < ? AND " . Outlet::sql('a.outlet_id') . ' ORDER BY a.work_date LIMIT 50',
                [$today]
            )),
            'shifts' => [
                'items' => $shifts,
                'open' => count(array_filter($shifts, static fn (array $s): bool => $s['status'] === 'open')),
                'closed' => count(array_filter($shifts, static fn (array $s): bool => $s['status'] === 'closed')),
                'with_difference' => count(array_filter($shifts, static fn (array $s): bool => $s['difference'] !== null && !Decimal::isZero($s['difference']))),
                'pos_available' => $pos->available(),
            ],
            'payroll_estimate' => $estimate,
            'overrides_today' => (int) $this->db->scalar('SELECT COUNT(*) FROM hr_overrides o JOIN hr_employees e ON e.id = o.employee_id WHERE o.work_date = ? AND ' . Employees::scope('e'), [$date]),
            'activity' => Activity::rows($this->db->all('SELECT * FROM hr_audit_logs WHERE (outlet_id IS NULL OR ' . Outlet::sql() . ') ORDER BY id DESC LIMIT 15')),
        ];
    }

    /** One employee's full day (admin detail by date). */
    public function employeeDay(int $employeeId, string $date): array
    {
        $this->actor->require('hr.view', 'Anda tidak memiliki izin melihat data ini.');
        $e = (new Employees($this->db, $this->actor, $this->audit))->find($employeeId);
        [$fromUtc, $toUtc] = Support::utcRange($date, $date);

        return [
            'employee' => (new Employees($this->db, $this->actor, $this->audit))->row($e),
            'date' => $date,
            'flow' => Flow::build($this->db, $e, $this->settings, null, $date),
            'overrides' => array_map(fn (array $o): array => (new Overrides($this->db, $this->actor, $this->audit))->row($o + ['full_name' => $e['full_name']]),
                $this->db->all('SELECT * FROM hr_overrides WHERE employee_id = ? AND work_date = ? ORDER BY id', [$employeeId, $date])),
            'activity' => Activity::rows($this->db->all(
                "SELECT * FROM hr_audit_logs WHERE (actor_id = ? OR (target_type IN ('employee','attendance') AND target_label = ?)) AND created_at >= ? AND created_at < ? ORDER BY id",
                [(int) $e['user_id'], $e['full_name'], $fromUtc, $toUtc]
            )),
        ];
    }
}
