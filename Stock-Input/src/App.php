<?php

declare(strict_types=1);

namespace VanDamik\StockInput;

use VanDamik\StockInput\Auth\Authenticator;
use VanDamik\StockInput\Auth\PortalAccess;
use VanDamik\StockInput\Core\ApiException;
use VanDamik\StockInput\Core\Audit;
use VanDamik\StockInput\Core\ClientIp;
use VanDamik\StockInput\Core\Db;
use VanDamik\StockInput\Core\Env;
use VanDamik\StockInput\Core\RateLimiter;
use VanDamik\StockInput\Core\Outlet;
use VanDamik\StockInput\Core\Request;
use VanDamik\StockInput\Core\Response;
use VanDamik\StockInput\Core\Router;
use VanDamik\StockInput\Core\Schema;
use VanDamik\StockInput\Core\Support;
use VanDamik\StockInput\Domain\Activity;
use VanDamik\StockInput\Domain\Counts;
use VanDamik\StockInput\Domain\Deliveries;
use VanDamik\StockInput\Domain\InventoryBridge;
use VanDamik\StockInput\Domain\Photos;
use VanDamik\StockInput\Domain\Reports;
use VanDamik\StockInput\Domain\Settings;

/** Wires configuration, services and routes for VAN DAMIK STOCK INPUT (everything under /api). */
final class App
{
    public const NAME = 'Van Damik Stock Input';
    private const ID = '{id:[1-9][0-9]{0,11}}';
    private const LINE = '{line:[1-9][0-9]{0,11}}';

    private readonly Router $router;
    private readonly Db $db;
    /** @var array<string, mixed> */
    private readonly array $dbConfig;
    private readonly string $storage;
    private ?RateLimiter $limiter = null;
    private ?array $settings = null;

    public function __construct(?Db $db = null)
    {
        $this->storage = rtrim(Env::get('STORAGE_PATH', SI_ROOT . '/storage') ?? '', '/\\');
        $this->dbConfig = [
            'host' => Env::get('DB_HOST', 'localhost') ?? 'localhost',
            'port' => Env::int('DB_PORT', 3306),
            'database' => Env::get('DB_DATABASE', '') ?? '',
            'username' => Env::get('DB_USERNAME', '') ?? '',
            'password' => Env::get('DB_PASSWORD', '') ?? '',
            'ssl' => Env::bool('DB_SSL'),
            'ssl_ca' => Env::get('DB_SSL_CA'),
        ];
        $this->db = $db ?? new Db($this->dbConfig);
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
        $line = self::LINE;

        $r->add('GET', '/', static fn (): array => ['service' => 'van-damik-stock', 'health' => '/api/health'], $public);
        $r->add('GET', '/health', fn (): array => $this->health(), $public);
        $r->add('GET', '/config', fn (Request $q): array => $this->config($q), $public);
        $r->add('GET', '/me', static fn (Request $q): array => ['user' => $q->actor->toArray(), 'outlet' => Outlet::toArray()]);
        $r->add('GET', '/home', fn (Request $q): array => $this->home($q));

        // ---- goods that arrive
        $r->add('GET', '/orders', fn (Request $q): array => $this->deliveries($q)->orders());
        $r->add('GET', '/deliveries', function (Request $q): array {
            [$limit, $offset, $page] = Support::page($q, 20);

            return $this->deliveries($q)->list($q->query('status'), $this->date($q, 'from'), $this->date($q, 'to'), $limit, $offset, $page);
        });
        $r->add('POST', '/deliveries', fn (Request $q): array => $this->deliveries($q)->start($q->json()));
        $r->add('GET', "/deliveries/$id", fn (Request $q, array $p): array => $this->deliveries($q)->get($p['id']));
        $r->add('POST', "/deliveries/$id/lines/$line", fn (Request $q, array $p): array => $this->deliveries($q)->saveLine($p['id'], $p['line'], $q->json()));
        $r->add('POST', "/deliveries/$id/lines/$line/photos", fn (Request $q, array $p): array => $this->deliveries($q)->addPhoto($p['id'], $p['line'], $this->photos($q), $q->file('file'), $this->live($q), Photos::key($q->json()['upload_key'] ?? null)), ['created' => true]);
        $r->add('POST', "/deliveries/$id/photos", fn (Request $q, array $p): array => $this->deliveries($q)->addPhoto($p['id'], null, $this->photos($q), $q->file('file'), $this->live($q), Photos::key($q->json()['upload_key'] ?? null)), ['created' => true]);
        $r->add('DELETE', "/deliveries/$id/photos/$line", fn (Request $q, array $p): array => $this->deliveries($q)->removePhoto($p['id'], $p['line'], $this->photos($q)));
        $r->add('POST', "/deliveries/$id/all-ok", fn (Request $q, array $p): array => $this->deliveries($q)->allOk($p['id']));
        $r->add('POST', "/deliveries/$id/submit", fn (Request $q, array $p): array => $this->deliveries($q)->submit($p['id'], $q->json()));
        $r->add('POST', "/deliveries/$id/cancel", fn (Request $q, array $p): array => $this->deliveries($q)->cancel($p['id']));
        $r->add('POST', "/deliveries/$id/approve", fn (Request $q, array $p): array => $this->deliveries($q)->approve($p['id'], $q->json()));
        $r->add('POST', "/deliveries/$id/reject", fn (Request $q, array $p): array => $this->deliveries($q)->reject($p['id'], $q->json()));

        // ---- counting stock
        $r->add('GET', '/counts/current', fn (Request $q): array => $this->counts($q)->current());
        $r->add('POST', "/counts/current/items/$id", fn (Request $q, array $p): array => $this->counts($q)->saveLine($p['id'], $q->json()));
        $r->add('POST', "/counts/current/items/$id/photos", fn (Request $q, array $p): array => $this->counts($q)->addPhoto($p['id'], $this->photos($q), $q->file('file'), $this->live($q), Photos::key($q->json()['upload_key'] ?? null)), ['created' => true]);
        $r->add('DELETE', "/counts/current/photos/$id", fn (Request $q, array $p): array => $this->counts($q)->removePhoto($p['id'], $this->photos($q)));
        $r->add('POST', '/counts/current/submit', fn (Request $q): array => $this->counts($q)->submit($q->json()));
        $r->add('GET', '/counts', function (Request $q): array {
            [$limit, $offset, $page] = Support::page($q, 20);

            return $this->counts($q)->list($q->query('status'), $this->date($q, 'from'), $this->date($q, 'to'), $limit, $offset, $page);
        });
        $r->add('GET', "/counts/$id", fn (Request $q, array $p): array => $this->counts($q)->get($p['id']));
        $r->add('POST', "/counts/$id/approve", fn (Request $q, array $p): array => $this->counts($q)->approve($p['id'], $q->json()));
        $r->add('POST', "/counts/$id/reject", fn (Request $q, array $p): array => $this->counts($q)->reject($p['id'], $q->json()));

        // ---- which raw materials are counted
        $r->add('GET', '/check-items', fn (Request $q): array => $this->counts($q)->items());
        $r->add('GET', '/check-items/available', fn (Request $q): array => $this->counts($q)->inventoryItems());
        $r->add('POST', '/check-items', fn (Request $q): array => $this->counts($q)->addItems($q->json()), ['created' => true]);
        $r->add('PUT', "/check-items/$id", fn (Request $q, array $p): array => $this->counts($q)->saveItem($q->json(), $p['id']));
        $r->add('DELETE', "/check-items/$id", fn (Request $q, array $p): array => $this->counts($q)->removeItem($p['id']));
        $r->add('POST', "/check-items/$id/example", fn (Request $q, array $p): array => $this->counts($q)->setExample($p['id'], $this->photos($q), $q->file('file')));
        $r->add('DELETE', "/check-items/$id/example", fn (Request $q, array $p): array => $this->counts($q)->removeExample($p['id'], $this->photos($q)));

        // ---- quick reports
        $r->add('GET', '/items', fn (Request $q): array => $this->reports($q)->items());
        $r->add('GET', '/reports', function (Request $q): array {
            [$limit, $offset, $page] = Support::page($q, 20);

            return $this->reports($q)->list($q->query('status'), $limit, $offset, $page);
        });
        $r->add('POST', '/reports', fn (Request $q): array => $this->reports($q)->create($q->json(), $q->file('file'), $this->photos($q), $this->live($q)), ['created' => true]);
        $r->add('POST', "/reports/$id/done", fn (Request $q, array $p): array => $this->reports($q)->done($p['id'], $q->json()));

        $r->add('GET', "/reports/$id", fn (Request $q, array $p): array => $this->reports($q)->get($p['id']));
        $r->add('PUT', "/reports/$id", fn (Request $q, array $p): array => $this->reports($q)->correct($p['id'], $q->json()));
        $r->add('POST', "/reports/$id/cancel", fn (Request $q, array $p): array => $this->reports($q)->cancel($p['id'], $q->json()));
        $r->add('POST', "/reports/$id/cost", fn (Request $q, array $p): array => $this->reports($q)->setCost($p['id'], $q->json()));

        // ---- photos, settings, activity
        $r->add('POST', '/uploads', fn (Request $q): array => $this->photos($q)->stage($q->file('file'), Photos::key($q->json()['upload_key'] ?? null), $this->live($q)), ['created' => true]);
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
                'group' => $q->query('group'), 'from' => $this->date($q, 'from'), 'to' => $this->date($q, 'to'),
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
            Env::get('PORTAL_MODULE_KEY', 'stock_input') ?? 'stock_input',
            $this->storage . '/cache/access',
            Env::int('PORTAL_ACCESS_CACHE_SECONDS', 15),
            Env::get('CA_BUNDLE_PATH'),
        );
    }

    private function audit(Request $q): Audit
    {
        return new Audit($this->db, 'stockin_audit_logs', $q->actor, $q->clientIp, (string) $q->header('user-agent'));
    }

    private function deliveries(Request $q): Deliveries
    {
        return new Deliveries($this->db, $q->actor, $this->audit($q), $this->settings(), $this->dbConfig, $q->clientIp, (string) $q->header('user-agent'));
    }

    private function counts(Request $q): Counts
    {
        return new Counts($this->db, $q->actor, $this->audit($q), $this->settings(), $q->clientIp, (string) $q->header('user-agent'));
    }

    private function reports(Request $q): Reports
    {
        return new Reports($this->db, $q->actor, $this->audit($q), $this->settings());
    }

    /** The start screen: what is waiting for this person, in numbers. */
    private function home(Request $q): array
    {
        $orders = $this->deliveries($q)->orders()['items'];
        $count = Outlet::isAll() ? null : $this->counts($q)->current(); // counting is done in one outlet
        $state = static fn (string $s): int => count(array_filter($orders, static fn (array $o): bool => $o['state'] === $s));
        $review = $q->actor->can('stock.review');
        $openReports = $review
            ? (int) $this->db->scalar("SELECT COUNT(*) FROM stockin_reports WHERE status = 'open' AND " . Outlet::sql())
            : (int) $this->db->scalar("SELECT COUNT(*) FROM stockin_reports WHERE status = 'open' AND " . Outlet::sql() . ' AND created_by = ?', [$q->actor->userId]);

        return [
            'orders' => ['waiting' => $state('waiting'), 'draft' => $state('draft'), 'rejected' => $state('rejected'), 'submitted' => $state('submitted')],
            'count' => $count === null ? null : ['status' => $count['status'], 'progress' => $count['progress'], 'review_note' => $count['review_note'], 'attendance_required' => $count['attendance_required'], 'date' => $count['business_date']],
            'reports' => ['open' => $openReports],
            'review' => $review ? [
                'deliveries' => $state('submitted'),
                'counts' => (int) $this->db->scalar("SELECT COUNT(*) FROM stockin_counts WHERE status = 'submitted' AND " . Outlet::sql()),
                'reports' => $openReports,
                'need_cost' => (int) $this->db->scalar('SELECT COUNT(*) FROM stockin_reports WHERE ' . Outlet::sql() . ' AND ' . Reports::NEEDS_COST),
                'check_items' => (int) $this->db->scalar('SELECT COUNT(*) FROM stockin_check_items WHERE is_active = 1 AND ' . Outlet::sql()),
            ] : null,
        ];
    }

    private function photos(Request $q): Photos
    {
        return new Photos($this->db, $q->actor, $this->storage . '/uploads/stock', (int) $this->settings()['photo_max_mb'] * 1048576);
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
            'app' => 'stock',
            'name' => self::NAME,
            'module_key' => Env::get('PORTAL_MODULE_KEY', 'stock_input'),
            'portal_url' => rtrim(Env::get('PORTAL_URL', '') ?? '', '/'),
            'inventory_url' => rtrim(Env::get('INVENTORY_URL', '') ?? '', '/'),
            'karyawan_url' => rtrim(Env::get('KARYAWAN_URL', '') ?? '', '/'),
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
        $tables = ['portal' => 'unknown', 'inventory' => 'unknown', 'karyawan' => 'unknown'];
        if ($this->db->isConfigured()) {
            try {
                $this->db->scalar('SELECT 1');
                $database = 'ok';
                $schema = $this->db->scalar('SELECT COUNT(*) FROM stockin_migrations WHERE version = ?', [Schema::VERSION]) ? 'ok' : 'missing';
            } catch (\PDOException $e) {
                $database = str_contains($e->getMessage(), 'stockin_migrations') ? 'ok' : 'error';
                $schema = 'missing';
            }
            if ($database === 'ok') {
                foreach (['portal' => 'app_users', 'inventory' => 'inventory_stock_balances', 'karyawan' => 'hr_attendance'] as $k => $t) {
                    try {
                        $this->db->scalar("SELECT COUNT(*) FROM $t WHERE 1 = 0");
                        $tables[$k] = 'ok';
                    } catch (\PDOException) {
                        $tables[$k] = 'missing';
                    }
                }
            }
        }
        $uploads = $this->storage . '/uploads/stock';
        if (!is_dir($uploads)) {
            @mkdir($uploads, 0750, true);
        }
        $storageOk = is_writable($this->storage . '/cache') && is_writable($this->storage . '/logs') && is_writable($uploads);
        $inventory = InventoryBridge::path() !== null;
        $ok = $inventory && $database === 'ok' && $schema === 'ok' && $storageOk && Env::get('PORTAL_API_URL') !== null;

        return [
            'status' => $ok ? 'ok' : 'degraded',
            'database' => $database,
            'schema' => $schema,
            'schema_version' => Schema::VERSION,
            'tables' => $tables,
            'portal_api' => Env::get('PORTAL_API_URL') !== null ? 'configured' : 'missing',
            'inventory_app' => $inventory ? 'ok' : 'missing',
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
        error_log('VanDamik Stock Input ' . trim($line));
    }
}
