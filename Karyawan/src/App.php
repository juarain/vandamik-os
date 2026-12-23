<?php

declare(strict_types=1);

namespace VanDamik\Karyawan;

use VanDamik\Karyawan\Auth\Authenticator;
use VanDamik\Karyawan\Auth\PortalAccess;
use VanDamik\Karyawan\Core\ApiException;
use VanDamik\Karyawan\Core\Audit;
use VanDamik\Karyawan\Core\ClientIp;
use VanDamik\Karyawan\Core\Db;
use VanDamik\Karyawan\Core\Device;
use VanDamik\Karyawan\Core\Env;
use VanDamik\Karyawan\Core\RateLimiter;
use VanDamik\Karyawan\Core\Outlet;
use VanDamik\Karyawan\Core\Request;
use VanDamik\Karyawan\Core\Response;
use VanDamik\Karyawan\Core\Router;
use VanDamik\Karyawan\Core\Schema;
use VanDamik\Karyawan\Core\Support;
use VanDamik\Karyawan\Domain\Activity;
use VanDamik\Karyawan\Domain\Attendance;
use VanDamik\Karyawan\Domain\Checklists;
use VanDamik\Karyawan\Domain\Dashboard;
use VanDamik\Karyawan\Domain\Employees;
use VanDamik\Karyawan\Domain\Overrides;
use VanDamik\Karyawan\Domain\Payroll;
use VanDamik\Karyawan\Domain\Photos;
use VanDamik\Karyawan\Domain\Settings;
use VanDamik\Karyawan\Domain\StoreReports;

/** Wires configuration, services and routes for VAN DAMIK KARYAWAN (everything under /api). */
final class App
{
    public const NAME = 'Van Damik Karyawan';
    private const ID = '{id:[1-9][0-9]{0,11}}';
    private const KIND = '{kind:opening|closing}';

    private readonly Router $router;
    private readonly Db $db;
    private readonly string $storage;
    private ?RateLimiter $limiter = null;
    private ?array $settings = null;

    public function __construct(?Db $db = null)
    {
        $this->storage = rtrim(Env::get('STORAGE_PATH', HR_ROOT . '/storage') ?? '', '/\\');
        $this->db = $db ?? new Db([
            'host' => Env::get('DB_HOST', 'localhost') ?? 'localhost',
            'port' => Env::int('DB_PORT', 3306),
            'database' => Env::get('DB_DATABASE', '') ?? '',
            'username' => Env::get('DB_USERNAME', '') ?? '',
            'password' => Env::get('DB_PASSWORD', '') ?? '',
            'ssl' => Env::bool('DB_SSL'),
            'ssl_ca' => Env::get('DB_SSL_CA'),
        ]);
        $this->router = new Router();
        $this->routes();
    }

    public function run(): void
    {
        $this->handle(Request::fromGlobals())->send();
    }

    public function handle(Request $request): Response
    {
        $requestId = bin2hex(random_bytes(8));
        $headers = ['X-Request-Id' => $requestId];
        $this->settings = null;
        try {
            $request->clientIp = ClientIp::resolve($request->server, Env::bool('TRUST_CLOUDFLARE', false), Env::get('PROXY_SECRET'));
            $route = $this->router->match($request->method, $request->path);
            Schema::ensure($this->db, $this->storage, Env::get('DB_DATABASE', '') ?? '');
            Outlet::boot($this->db);
            $this->limit('ip:' . $request->clientIp, Env::int('RATE_LIMIT_IP_PER_MINUTE', 600));
            if ($route['options']['auth']) {
                $request->actor = (new Authenticator($this->portal(), []))->authenticate($request);
                Outlet::resolve($this->db, $request->actor->userId, $request->actor->roleKey, $request->header('x-outlet') ?? $request->query('outlet'));
                if ($request->isWrite()) {
                    $this->limit('write:' . $request->actor->userId, Env::int('RATE_LIMIT_WRITE_PER_MINUTE', 120));
                }
            }
            $params = [];
            foreach ($route['params'] as $k => $v) {
                $params[$k] = ctype_digit((string) $v) ? (int) $v : $v;
            }
            $data = ($route['handler'])($request, $params);
            if ($data instanceof Response) {
                return $data->withHeaders($headers);
            }

            return Response::ok($data, ($route['options']['created'] ?? false) ? 201 : 200)->withHeaders($headers);
        } catch (ApiException $e) {
            return Response::fromException($e)->withHeaders($headers);
        } catch (\PDOException $e) {
            $this->logError($requestId, $request, $e);
            // Only a lost/refused connection means "database down"; any other SQL error is a server error.
            if (preg_match('/SQLSTATE\[08|\[(2002|2003|2006|2013|1040|1045|1203)\]|gone away|Lost connection|Too many connections/i', $e->getMessage()) === 1) {
                return Response::fromException(ApiException::unavailable('Database sedang tidak dapat diakses. Coba lagi beberapa saat.', 'database_unavailable'))->withHeaders($headers);
            }

            return Response::serverError($requestId)->withHeaders($headers);
        } catch (\Throwable $e) {
            $this->logError($requestId, $request, $e);

            return Response::serverError($requestId)->withHeaders($headers);
        }
    }

    private function routes(): void
    {
        $r = $this->router;
        $public = ['auth' => false];
        $id = self::ID;
        $kind = self::KIND;

        $r->add('GET', '/', static fn (): array => ['service' => 'van-damik-karyawan', 'health' => '/api/health'], $public);
        $r->add('GET', '/health', fn (): array => $this->health(), $public);
        $r->add('GET', '/config', fn (Request $q): array => $this->config($q), $public);

        $r->add('GET', '/me', function (Request $q): array {
            // Owner/Admin manage the app; even when an old employee record exists they do not work in it.
            $e = $q->actor->can('self.work') ? Employees::byUser($this->db, $q->actor->userId) : null;

            return [
                'user' => $q->actor->toArray(),
                'employee_id' => $e !== null ? (int) $e['id'] : null,
                'employee_active' => $e !== null && $e['status'] === 'active',
                'outlet' => Outlet::toArray(),
            ];
        });

        // ---- employee: today, attendance
        $r->add('GET', '/today', fn (Request $q): array => $this->dashboard($q)->today());
        $r->add('POST', '/attendance/check-location', fn (Request $q): array => $this->ownAttendance($q)->checkLocation($q->json()));
        $r->add('POST', '/attendance/clock-in', fn (Request $q): array => $this->ownAttendance($q)->clockIn($q->json(), $q->file('file'), $this->photos($q)));
        $r->add('POST', '/attendance/clock-out', fn (Request $q): array => $this->ownAttendance($q)->clockOut($q->json(), $q->file('file'), $this->photos($q)));
        $r->add('GET', '/attendance', function (Request $q): array {
            [$limit, $offset, $page] = Support::page($q, 31);

            return ($q->actor->can('hr.view') ? $this->attendance($q) : $this->ownAttendance($q))->list(['from' => $this->date($q, 'from'), 'to' => $this->date($q, 'to'), 'employee_id' => $q->query('employee_id'), 'status' => $q->query('status')], $limit, $offset, $page);
        });
        $r->add('POST', '/attendance/admin-clock-in', fn (Request $q): array => $this->attendance($q)->adminClockIn($q->json()), ['created' => true]);
        $r->add('POST', "/attendance/$id/admin-clock-out", fn (Request $q, array $p): array => $this->attendance($q)->adminClockOut($p['id'], $q->json()));
        $r->add('POST', "/attendance/$id/edit", fn (Request $q, array $p): array => $this->attendance($q)->edit($p['id'], $q->json()));

        // ---- opening / closing store reports
        $r->add('GET', "/reports/$kind/current", fn (Request $q, array $p): array => $this->reports($q)->current($p['kind']));
        $r->add('POST', "/reports/$kind/items/$id", fn (Request $q, array $p): array => $this->reports($q)->saveItem($p['kind'], $p['id'], $q->json()));
        $r->add('POST', "/reports/$kind/items/$id/photos", fn (Request $q, array $p): array => $this->reports($q)->addPhoto($p['kind'], $p['id'], $this->photos($q), $q->file('file'), $this->live($q), Photos::key($q->json()['upload_key'] ?? null)), ['created' => true]);
        $r->add('DELETE', "/reports/$kind/photos/$id", fn (Request $q, array $p): array => $this->reports($q)->removePhoto($p['kind'], $p['id'], $this->photos($q)));
        $r->add('POST', "/reports/$kind/submit", fn (Request $q, array $p): array => $this->reports($q)->submit($p['kind'], $q->json()));
        $r->add('GET', '/reports', function (Request $q): array {
            [$limit, $offset, $page] = Support::page($q, 30);

            return $this->reports($q)->list($q->query('kind'), $this->date($q, 'from'), $this->date($q, 'to'), $limit, $offset, $page);
        });
        $r->add('GET', "/reports/$id", fn (Request $q, array $p): array => $this->reports($q)->get($p['id']));
        $r->add('POST', "/reports/$id/reopen", fn (Request $q, array $p): array => $this->reports($q)->reopen($p['id'], $q->json()));

        // ---- checklist templates
        $r->add('GET', "/checklists/$kind/preview", fn (Request $q, array $p): array => $this->reports($q)->preview($p['kind'], $q->query('all') === '1', $q->query('position')));
        $r->add('GET', "/checklists/$kind", fn (Request $q, array $p): array => $this->checklists($q)->list($p['kind'], $q->query('all') === '1'));
        $r->add('POST', '/checklists', fn (Request $q): array => $this->checklists($q)->save($q->json(), null, $this->photos($q)), ['created' => true]);
        $r->add('PUT', "/checklists/$id", fn (Request $q, array $p): array => $this->checklists($q)->save($q->json(), $p['id'], $this->photos($q)));
        $r->add('DELETE', "/checklists/$id", fn (Request $q, array $p): array => $this->checklists($q)->delete($p['id']));
        $r->add('POST', "/checklists/$kind/reorder", fn (Request $q, array $p): array => $this->checklists($q)->reorder($p['kind'], $q->json()));
        $r->add('POST', "/checklists/$id/example", fn (Request $q, array $p): array => $this->checklists($q)->setExample($p['id'], $this->photos($q), $q->file('file')));
        $r->add('DELETE', "/checklists/$id/example", fn (Request $q, array $p): array => $this->checklists($q)->removeExample($p['id']));

        // ---- employees
        $r->add('GET', '/employees', fn (Request $q): array => $this->employees($q)->list($q->query('status'), $q->query('search')));
        $r->add('GET', '/employees/portal-users', fn (Request $q): array => $this->employees($q)->portalUsers());
        $r->add('POST', '/employees', fn (Request $q): array => $this->employees($q)->create($q->json()), ['created' => true]);
        $r->add('GET', "/employees/$id/delete-check", fn (Request $q, array $p): array => $this->employees($q)->deleteCheck($p['id']));
        $r->add('DELETE', "/employees/$id", fn (Request $q, array $p): array => $this->employees($q)->delete($p['id'], $q->json()));
        $r->add('GET', "/employees/$id", fn (Request $q, array $p): array => $this->employees($q)->get($p['id']));
        $r->add('PUT', "/employees/$id", fn (Request $q, array $p): array => $this->employees($q)->update($p['id'], $q->json()));
        $r->add('PUT', "/employees/$id/schedule", fn (Request $q, array $p): array => $this->employees($q)->saveSchedule($p['id'], $q->json()));
        $r->add('POST', "/employees/$id/schedule-overrides", fn (Request $q, array $p): array => $this->employees($q)->saveOverride($p['id'], $q->json()));
        $r->add('DELETE', "/employees/$id/schedule-overrides/{oid:[1-9][0-9]{0,11}}", fn (Request $q, array $p): array => $this->employees($q)->deleteOverride($p['id'], $p['oid']));
        $r->add('POST', "/employees/$id/absences", fn (Request $q, array $p): array => $this->employees($q)->saveAbsence($p['id'], $q->json()));
        $r->add('DELETE', "/employees/$id/absences/{aid:[1-9][0-9]{0,11}}", fn (Request $q, array $p): array => $this->employees($q)->deleteAbsence($p['id'], $p['aid']));
        $r->add('POST', "/employees/$id/components", fn (Request $q, array $p): array => $this->employees($q)->saveComponent($p['id'], $q->json()));
        $r->add('PUT', "/employees/$id/components/{cid:[1-9][0-9]{0,11}}", fn (Request $q, array $p): array => $this->employees($q)->saveComponent($p['id'], $q->json(), $p['cid']));
        $r->add('POST', "/employees/$id/photo", fn (Request $q, array $p): array => $this->employees($q)->setPhoto($p['id'], $this->photos($q), $q->file('file')));
        $r->add('GET', "/employees/$id/estimate", function (Request $q, array $p): array {
            $q->actor->require('payroll.manage', 'Anda tidak memiliki izin melihat gaji karyawan.');
            $e = $this->employees($q)->find($p['id']);

            return (new Payroll($this->db, $q->actor, $this->audit($q)))->estimate($e);
        });

        // ---- admin dashboard & overrides
        $r->add('GET', '/admin/overview', fn (Request $q): array => $this->dashboard($q)->overview($this->date($q, 'date')));
        $r->add('GET', "/admin/employees/$id/day", fn (Request $q, array $p): array => $this->dashboard($q)->employeeDay($p['id'], $this->date($q, 'date') ?? Support::today()));
        $r->add('POST', '/overrides', fn (Request $q): array => (new Overrides($this->db, $q->actor, $this->audit($q)))->grant($q->json()), ['created' => true]);
        $r->add('GET', '/overrides', function (Request $q): array {
            [$limit, $offset, $page] = Support::page($q, 30);
            $emp = $q->query('employee_id');

            return (new Overrides($this->db, $q->actor, $this->audit($q)))->list($emp !== null && ctype_digit($emp) ? (int) $emp : null, $this->date($q, 'from'), $this->date($q, 'to'), $limit, $offset, $page);
        });

        // ---- payroll
        $r->add('GET', '/payroll/mine', fn (Request $q): array => $this->payroll($q)->mine());
        $r->add('GET', '/payroll/runs', function (Request $q): array {
            [$limit, $offset, $page] = Support::page($q, 20);

            return $this->payroll($q)->runs($limit, $offset, $page);
        });
        $r->add('POST', '/payroll/runs', fn (Request $q): array => $this->payroll($q)->createRun($q->json()), ['created' => true]);
        $r->add('GET', "/payroll/runs/$id", fn (Request $q, array $p): array => $this->payroll($q)->getRun($p['id']));
        $r->add('POST', "/payroll/runs/$id/recompute", fn (Request $q, array $p): array => $this->payroll($q)->recompute($p['id']));
        $r->add('POST', "/payroll/runs/$id/finalize", fn (Request $q, array $p): array => $this->payroll($q)->finalize($p['id']));
        $r->add('DELETE', "/payroll/runs/$id", fn (Request $q, array $p): array => $this->payroll($q)->deleteRun($p['id']));
        $r->add('POST', "/payroll/payslips/$id/lines", fn (Request $q, array $p): array => $this->payroll($q)->addLine($p['id'], $q->json()));
        $r->add('DELETE', "/payroll/lines/$id", fn (Request $q, array $p): array => $this->payroll($q)->removeLine($p['id']));
        $r->add('POST', "/payroll/payslips/$id/payments", fn (Request $q, array $p): array => $this->payroll($q)->addPayment($p['id'], $q->json(), $q->file('file'), $this->photos($q)));
        $r->add('POST', "/payroll/payments/$id/proof", fn (Request $q, array $p): array => $this->payroll($q)->setProof($p['id'], $q->json(), $q->file('file'), $this->photos($q)));
        $r->add('GET', "/payroll/payslips/$id/pdf", function (Request $q, array $p): Response {
            [$name, $pdf] = $this->payroll($q)->slipPdf($p['id']);

            return Response::file($pdf, 'application/pdf', $name);
        });
        $r->add('POST', "/payroll/payments/$id/reverse", fn (Request $q, array $p): array => $this->payroll($q)->reversePayment($p['id'], $q->json()));

        // ---- photos, settings, activity
        // Photos are sent as soon as they are taken; the attendance, task or payment refers to them later.
        $r->add('POST', '/uploads', fn (Request $q): array => $this->photos($q)->stage($q->file('file'), (string) ($q->json()['purpose'] ?? ''), Photos::key($q->json()['upload_key'] ?? null), $this->live($q)), ['created' => true]);
        $r->add('DELETE', "/uploads/$id", fn (Request $q, array $p): array => $this->photos($q)->discard($p['id']));
        $r->add('GET', "/photos/$id", fn (Request $q, array $p): Response => $this->photos($q)->serve($p['id']));
        $r->add('GET', '/settings', function (Request $q): array {
            $q->actor->require('settings.manage', 'Hanya Owner/Admin yang dapat melihat aturan.');

            return Settings::view($this->db);
        });
        $r->add('PUT', '/settings', fn (Request $q): array => Settings::update($this->db, $q->actor, $this->audit($q), $q->json()));
        $r->add('GET', '/activity', function (Request $q): array {
            [$limit, $offset, $page] = Support::page($q, 40);

            return Activity::list($this->db, $q->actor, [
                'employee_id' => $q->query('employee_id'), 'group' => $q->query('group'), 'from' => $this->date($q, 'from'), 'to' => $this->date($q, 'to'),
            ], $limit, $offset, $page);
        });
    }

    // ----- services

    private function settings(): array
    {
        return $this->settings ??= Settings::all($this->db);
    }

    private function portal(): PortalAccess
    {
        return new PortalAccess(
            Env::get('PORTAL_API_URL', '') ?? '',
            Env::get('PORTAL_MODULE_KEY', 'absence') ?? 'absence',
            $this->storage . '/cache/access',
            Env::int('PORTAL_ACCESS_CACHE_SECONDS', 15),
            Env::get('CA_BUNDLE_PATH'),
        );
    }

    private function audit(Request $q): Audit
    {
        return new Audit($this->db, 'hr_audit_logs', $q->actor, $q->clientIp, (string) $q->header('user-agent'));
    }

    private function attendance(Request $q): Attendance
    {
        return new Attendance($this->db, $q->actor, $this->audit($q), $this->settings(), $q->clientIp);
    }

    /** Attendance as the employee uses it: only from a phone or tablet. */
    private function ownAttendance(Request $q): Attendance
    {
        Device::requireMobile($q);

        return $this->attendance($q);
    }

    private function dashboard(Request $q): Dashboard
    {
        return new Dashboard($this->db, $q->actor, $this->audit($q), $this->settings());
    }

    private function reports(Request $q): StoreReports
    {
        return new StoreReports($this->db, $q->actor, $this->audit($q));
    }

    private function checklists(Request $q): Checklists
    {
        return new Checklists($this->db, $q->actor, $this->audit($q));
    }

    private function employees(Request $q): Employees
    {
        return new Employees($this->db, $q->actor, $this->audit($q));
    }

    private function payroll(Request $q): Payroll
    {
        return new Payroll($this->db, $q->actor, $this->audit($q));
    }

    private function photos(Request $q): Photos
    {
        return new Photos($this->db, $q->actor, $this->storage . '/uploads/hr', (int) $this->settings()['photo_max_mb'] * 1048576);
    }

    /** Did the photo come straight from the camera in the app? null = the app did not say. */
    private function live(Request $q): ?bool
    {
        $v = $q->json()['photo_live'] ?? null;

        return $v === null ? null : filter_var($v, FILTER_VALIDATE_BOOL);
    }

    private function date(Request $q, string $key): ?string
    {
        $v = $q->query($key);

        return $v !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)) ? $v : null;
    }

    private function limit(string $bucket, int $perMinute): void
    {
        $this->limiter ??= new RateLimiter($this->storage . '/ratelimit', Env::bool('RATE_LIMIT_ENABLED', true));
        $retry = $this->limiter->hit($bucket, $perMinute, 60);
        if ($retry > 0) {
            throw ApiException::tooManyRequests($retry);
        }
    }

    private function config(Request $q): array
    {
        return [
            'app' => 'karyawan',
            'name' => self::NAME,
            'module_key' => Env::get('PORTAL_MODULE_KEY', 'absence'),
            'portal_url' => rtrim(Env::get('PORTAL_URL', '') ?? '', '/'),
            'pos_url' => rtrim(Env::get('POS_URL', '') ?? '', '/'),
            'stock_url' => rtrim(Env::get('STOCK_URL', '') ?? '', '/'),
            'timezone' => Support::timezone()->getName(),
            'today' => Support::today(),
            'server_time' => Support::nowUtc(),
            'dev_auth' => Authenticator::devAuthEnabled($q->server),
        ];
    }

    private function health(): array
    {
        $database = 'not_configured';
        $schema = 'unknown';
        $tables = ['portal' => 'unknown', 'inventory' => 'unknown', 'pos' => 'unknown'];
        if ($this->db->isConfigured()) {
            try {
                $this->db->scalar('SELECT 1');
                $database = 'ok';
                $schema = $this->db->scalar('SELECT COUNT(*) FROM hr_migrations WHERE version = ?', [Schema::VERSION]) ? 'ok' : 'missing';
            } catch (\PDOException $e) {
                $database = str_contains($e->getMessage(), 'hr_migrations') ? 'ok' : 'error';
                $schema = 'missing';
            }
            if ($database === 'ok') {
                foreach (['portal' => 'app_users', 'inventory' => 'inventory_stock_balances', 'pos' => 'pos_shifts'] as $k => $t) {
                    try {
                        $this->db->scalar("SELECT COUNT(*) FROM $t WHERE 1 = 0");
                        $tables[$k] = 'ok';
                    } catch (\PDOException) {
                        $tables[$k] = 'missing';
                    }
                }
            }
        }
        $uploads = $this->storage . '/uploads/hr';
        if (!is_dir($uploads)) {
            @mkdir($uploads, 0750, true);
        }
        $storageOk = is_writable($this->storage . '/cache') && is_writable($this->storage . '/logs') && is_writable($uploads);
        $ok = $database === 'ok' && $schema === 'ok' && $storageOk && Env::get('PORTAL_API_URL') !== null;

        return [
            'status' => $ok ? 'ok' : 'degraded',
            'database' => $database,
            'schema' => $schema,
            'schema_version' => Schema::VERSION,
            'tables' => $tables,
            'portal_api' => Env::get('PORTAL_API_URL') !== null ? 'configured' : 'missing',
            'storage' => $storageOk ? 'ok' : 'not_writable',
            'upload_max' => ini_get('upload_max_filesize'),
            'extensions' => ['pdo_mysql' => extension_loaded('pdo_mysql'), 'curl' => extension_loaded('curl'), 'gd' => extension_loaded('gd'), 'fileinfo' => extension_loaded('fileinfo')],
            'dev_auth_warning' => Env::bool('DEV_AUTH') && Env::get('APP_ENV') === 'local' ? 'DEV_AUTH aktif — hanya untuk komputer developer.' : null,
        ];
    }

    private function logError(string $requestId, Request $request, \Throwable $e): void
    {
        $line = sprintf("[%s] %s %s %s — %s: %s (%s:%d)\n", gmdate('Y-m-d H:i:s'), $requestId, $request->method, $request->path, $e::class, $e->getMessage(), basename($e->getFile()), $e->getLine());
        $dir = $this->storage . '/logs';
        if (is_dir($dir) || @mkdir($dir, 0750, true)) {
            @file_put_contents($dir . '/app-' . gmdate('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX);
        }
        error_log('VanDamik Karyawan ' . trim($line));
    }
}
