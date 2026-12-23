<?php

declare(strict_types=1);

namespace VanDamik\Inventory;

use VanDamik\Inventory\Auth\Authenticator;
use VanDamik\Inventory\Auth\PortalAccess;
use VanDamik\Inventory\Core\ApiException;
use VanDamik\Inventory\Core\Audit;
use VanDamik\Inventory\Core\ClientIp;
use VanDamik\Inventory\Core\Db;
use VanDamik\Inventory\Core\Env;
use VanDamik\Inventory\Core\RateLimiter;
use VanDamik\Inventory\Core\Outlet;
use VanDamik\Inventory\Core\Request;
use VanDamik\Inventory\Core\Response;
use VanDamik\Inventory\Core\Router;
use VanDamik\Inventory\Core\Schema;
use VanDamik\Inventory\Core\Support;
use VanDamik\Inventory\Domain\MasterService;
use VanDamik\Inventory\Domain\PurchaseService;
use VanDamik\Inventory\Domain\ReportService;
use VanDamik\Inventory\Domain\RequestOrderService;
use VanDamik\Inventory\Domain\ResetService;
use VanDamik\Inventory\Domain\Settings;
use VanDamik\Inventory\Domain\StockService;
use VanDamik\Inventory\Domain\SupplierItems;

/** Wires configuration, services and routes, and runs one API request (everything under /api). */
final class App
{
    public const NAME = 'Van Damik Inventory & Purchase';
    public const LOGO = 'assets/logo.png';
    private const ID = '{id:[1-9][0-9]{0,9}}';

    private readonly Router $router;
    private readonly Db $db;
    private readonly string $storage;
    private ?RateLimiter $limiter = null;

    public function __construct(?Db $db = null)
    {
        $this->storage = rtrim(Env::get('STORAGE_PATH', INV_ROOT . '/storage') ?? '', '/\\');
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

        try {
            $request->clientIp = ClientIp::resolve($request->server, Env::bool('TRUST_CLOUDFLARE', false), Env::get('PROXY_SECRET'));
            $route = $this->router->match($request->method, $request->path);
            // Upgrades an older database once (flag file afterwards): new code never runs on an old schema.
            Schema::ensure($this->db, $this->storage, Env::get('DB_DATABASE', '') ?? '');
            Outlet::boot($this->db);
            $this->limit('ip:' . $request->clientIp, Env::int('RATE_LIMIT_IP_PER_MINUTE', 600));

            if ($route['options']['auth']) {
                $request->actor = (new Authenticator($this->portal(), Settings::all($this->db)))->authenticate($request);
                Outlet::resolve($this->db, $request->actor->userId, $request->actor->roleKey, $request->header('x-outlet') ?? $request->query('outlet'));
                if ($request->isWrite()) {
                    $this->limit('write:' . $request->actor->userId, Env::int('RATE_LIMIT_WRITE_PER_MINUTE', 90));
                }
            }

            $data = ($route['handler'])($request, array_map('intval', $route['params']));
            if ($data instanceof Response) {
                return $data->withHeaders($headers);
            }

            return Response::ok($data, ($route['options']['created'] ?? false) ? 201 : 200)->withHeaders($headers);
        } catch (ApiException $e) {
            return Response::fromException($e)->withHeaders($headers);
        } catch (\PDOException $e) {
            $this->logError($requestId, $request, $e);

            return Response::fromException(ApiException::unavailable('Database sedang tidak dapat diakses. Coba lagi beberapa saat.', 'database_unavailable'))->withHeaders($headers);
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

        $r->add('GET', '/', static fn (): array => ['service' => 'van-damik-inventory', 'health' => '/api/health'], $public);
        $r->add('GET', '/health', fn (): array => $this->health(), $public);
        $r->add('GET', '/config', fn (Request $q): array => $this->config($q), $public);

        $r->add('GET', '/me', fn (Request $q): array => ['user' => $q->actor->toArray(), 'outlet' => Outlet::toArray(), 'settings' => $this->publicSettings($q)]);
        $r->add('GET', '/summary', fn (Request $q): array => $this->stock($q)->summary());
        $r->add('GET', '/lookups', fn (Request $q): array => $this->stock($q)->lookups());

        // Stock (read-only for Staff)
        $r->add('GET', '/stock', fn (Request $q): array => $this->stock($q)->list(
            $q->query('search'),
            $q->query('category_id') !== null ? (int) $q->query('category_id') : null,
            in_array($q->query('status'), ['safe', 'low', 'out'], true) ? $q->query('status') : null,
            $q->query('sort') === 'lowest' ? 'lowest' : 'name'
        ));
        $r->add('GET', "/stock/$id", fn (Request $q, array $p): array => $this->stock($q)->detail($p['id']));
        $r->add('GET', "/stock/$id/movements", function (Request $q, array $p): array {
            [$limit, $offset, $page] = Support::page($q, 30);

            return $this->stock($q)->movements($p['id'], $limit, $offset, $q->query('type')) + ['page' => $page, 'per_page' => $limit];
        });
        $r->add('GET', '/adjustments', function (Request $q): array {
            [$limit, $offset, $page] = Support::page($q, 30);

            return $this->stock($q)->adjustments($q->query('item_id') !== null ? (int) $q->query('item_id') : null, $limit, $offset) + ['page' => $page, 'per_page' => $limit];
        });
        $r->add('POST', '/adjustments', fn (Request $q): array => $this->stock($q)->adjust($q->json()), ['created' => true]);
        $r->add('POST', '/adjustments/batch', fn (Request $q): array => $this->stock($q)->adjustBatch($q->json()), ['created' => true]);

        // Request Order (plan; never touches stock)
        $r->add('GET', '/request-orders', function (Request $q): array {
            [$limit, $offset, $page] = Support::page($q, 30);

            return $this->requestOrders($q)->list(['status' => $q->query('status'), 'search' => $q->query('search'), 'mine' => $q->query('mine') === '1'], $limit, $offset, $page);
        });
        $r->add('POST', '/request-orders', fn (Request $q): array => $this->requestOrders($q)->create($q->json()), ['created' => true]);
        $r->add('GET', "/request-orders/$id", fn (Request $q, array $p): array => $this->requestOrders($q)->get($p['id']));
        $r->add('PUT', "/request-orders/$id", fn (Request $q, array $p): array => $this->requestOrders($q)->update($p['id'], $q->json()));
        $r->add('POST', "/request-orders/$id/cancel", fn (Request $q, array $p): array => $this->requestOrders($q)->cancel($p['id'], $q->json()));

        // Purchases & receiving
        $r->add('GET', '/purchases', function (Request $q): array {
            [$limit, $offset, $page] = Support::page($q, 30);

            return $this->purchases($q)->list([
                'status' => $q->query('status'),
                'mine' => $q->query('mine') === '1',
                'supplier_id' => $q->query('supplier_id'),
                'from' => $q->query('from'),
                'to' => $q->query('to'),
                'search' => $q->query('search'),
            ], $limit, $offset, $page);
        });
        $r->add('POST', '/purchases', fn (Request $q): array => $this->purchases($q)->create($q->json()), ['created' => true]);
        $r->add('GET', '/purchases/check-invoice', fn (Request $q): array => ['duplicates' => $this->purchases($q)->checkInvoice(
            $q->query('supplier_id') !== null ? (int) $q->query('supplier_id') : null,
            $q->query('store_name'),
            $q->query('invoice_no'),
            $q->query('purchase_date'),
            $q->query('exclude_id') !== null ? (int) $q->query('exclude_id') : null,
        )]);
        $r->add('GET', "/purchases/$id", fn (Request $q, array $p): array => $this->purchases($q)->get($p['id']));
        $r->add('PUT', "/purchases/$id", fn (Request $q, array $p): array => $this->purchases($q)->update($p['id'], $q->json()));
        $r->add('POST', "/purchases/$id/submit", fn (Request $q, array $p): array => $this->purchases($q)->submit($p['id']));
        foreach (['return', 'approve', 'reject', 'cancel', 'close'] as $action) {
            $r->add('POST', "/purchases/$id/$action", fn (Request $q, array $p): array => $this->purchases($q)->transition($p['id'], $action, $q->json()));
        }
        $r->add('POST', "/purchases/$id/receive", fn (Request $q, array $p): array => $this->purchases($q)->receive($p['id'], $q->json()));
        $r->add('POST', "/purchases/$id/receipt", fn (Request $q, array $p): array => $this->purchases($q)->uploadReceipt($p['id'], $q->file('file')));
        $r->add('GET', "/purchases/$id/receipt", function (Request $q, array $p): Response {
            $file = $this->purchases($q)->receipt($p['id']);

            return Response::file($file['content'], $file['type']);
        });
        $r->add('POST', "/receivings/$id/reverse", fn (Request $q, array $p): array => $this->purchases($q)->reverseReceiving($p['id'], $q->json()));

        // Master data (Admin)
        $r->add('GET', '/categories', fn (Request $q): array => $this->master($q)->categories());
        $r->add('POST', '/categories', fn (Request $q): array => $this->master($q)->saveCategory($q->json()), ['created' => true]);
        $r->add('PUT', "/categories/$id", fn (Request $q, array $p): array => $this->master($q)->saveCategory($q->json(), $p['id']));
        $r->add('PUT', "/categories/$id/items", fn (Request $q, array $p): array => $this->master($q)->assignCategoryItems($p['id'], $q->json()));
        $r->add('DELETE', "/categories/$id", fn (Request $q, array $p): array => $this->master($q)->deleteCategory($p['id'], $q->query('release') === '1'));
        $r->add('GET', '/units', fn (Request $q): array => $this->master($q)->units());
        $r->add('POST', '/units', fn (Request $q): array => $this->master($q)->saveUnit($q->json()), ['created' => true]);
        $r->add('PUT', "/units/$id", fn (Request $q, array $p): array => $this->master($q)->saveUnit($q->json(), $p['id']));
        $r->add('DELETE', "/units/$id", fn (Request $q, array $p): array => $this->master($q)->deleteUnit($p['id']));
        $r->add('GET', '/items', fn (Request $q): array => $this->master($q)->items($q->query('search'), $q->query('include_inactive') === '1'));
        $r->add('POST', '/items', fn (Request $q): array => $this->master($q)->saveItem($q->json()), ['created' => true]);
        $r->add('PUT', "/items/$id", fn (Request $q, array $p): array => $this->master($q)->saveItem($q->json(), $p['id']));
        $r->add('POST', "/items/$id/archive", fn (Request $q, array $p): array => $this->master($q)->setItemStatus($p['id'], 'inactive'));
        $r->add('POST', "/items/$id/restore", fn (Request $q, array $p): array => $this->master($q)->setItemStatus($p['id'], 'active'));
        $r->add('POST', "/items/$id/units", fn (Request $q, array $p): array => $this->master($q)->saveItemUnit($p['id'], $q->json()), ['created' => true]);
        $r->add('PUT', '/items/' . $id . '/units/{uid:[1-9][0-9]{0,9}}', fn (Request $q, array $p): array => $this->master($q)->saveItemUnit($p['id'], $q->json(), $p['uid']));
        $r->add('GET', '/suppliers', fn (Request $q): array => $this->master($q)->suppliers($q->query('include_inactive') === '1'));
        $r->add('POST', '/suppliers', fn (Request $q): array => $this->master($q)->saveSupplier($q->json()), ['created' => true]);
        $r->add('PUT', "/suppliers/$id", fn (Request $q, array $p): array => $this->master($q)->saveSupplier($q->json(), $p['id']));

        $r->add('GET', "/suppliers/$id/items", fn (Request $q, array $p): array => $this->supplierItems($q)->get($p['id']));
        $r->add('PUT', "/suppliers/$id/items", fn (Request $q, array $p): array => $this->supplierItems($q)->save($p['id'], $q->json()));

        // Reports, audit, settings
        $r->add('GET', '/reports/purchases', fn (Request $q): array => $this->reports($q)->purchases(...$this->range($q)));
        $r->add('GET', '/reports/movements', fn (Request $q): array => $this->reports($q)->movements(
            $this->range($q)[0],
            $this->range($q)[1],
            $q->query('item_id') !== null ? (int) $q->query('item_id') : null
        ));
        $r->add('GET', '/reports/consistency', fn (Request $q): array => $this->stock($q)->consistency());
        $r->add('GET', '/reports/export', function (Request $q): Response {
            [$from, $to, $group] = $this->range($q);
            $kind = $q->query('kind') === 'movements' ? 'movements' : 'purchases';
            $file = $this->reports($q)->export($kind, $from, $to, $group, $q->query('item_id') !== null ? (int) $q->query('item_id') : null);
            $this->audit($q)->record('report.exported', 'report', null, $kind, ['from' => $from, 'to' => $to, 'group' => $group]);

            return Response::file($file['content'], $file['type'], 'laporan-' . $kind . '-' . $from . '_' . $to . '.' . $file['ext']);
        });
        $r->add('GET', '/audit-logs', function (Request $q): array {
            [$limit, $offset, $page] = Support::page($q, 50);

            return $this->reports($q)->audit($q->query('action'), $limit, $offset) + ['page' => $page, 'per_page' => $limit];
        });
        $r->add('GET', '/settings', function (Request $q): array {
            $q->actor->require('settings.manage', 'Hanya Owner yang dapat melihat pengaturan.');

            return Settings::all($this->db);
        });
        $r->add('PUT', '/settings', fn (Request $q): array => Settings::update($this->db, $q->actor, $this->audit($q), $q->json()));
        $r->add('GET', '/settings/reset', fn (Request $q): array => $this->resetter($q)->counts());
        $r->add('POST', '/settings/reset', fn (Request $q): array => $this->resetter($q)->reset($q->json()));
    }

    /** @return array{0: string, 1: string, 2: string} [from, to, group] */
    private function range(Request $q): array
    {
        $today = Support::today();
        $from = $q->query('from');
        $to = $q->query('to');
        $valid = static fn (?string $d): bool => $d !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1;
        $to = $valid($to) ? $to : $today;
        $from = $valid($from) ? $from : substr($to, 0, 8) . '01';
        $group = in_array($q->query('group'), ['supplier', 'item', 'day'], true) ? (string) $q->query('group') : 'supplier';

        return [$from, $to, $group];
    }

    // ----- services

    private function portal(): PortalAccess
    {
        return new PortalAccess(
            Env::get('PORTAL_API_URL', '') ?? '',
            Env::get('PORTAL_MODULE_KEY', 'purchase') ?? 'purchase',
            $this->storage . '/cache/access',
            Env::int('PORTAL_ACCESS_CACHE_SECONDS', 30),
            Env::get('CA_BUNDLE_PATH'),
        );
    }

    private function audit(Request $q): Audit
    {
        return new Audit($this->db, 'inventory_audit_logs', $q->actor, $q->clientIp, (string) $q->header('user-agent'));
    }

    private function stock(Request $q): StockService
    {
        return new StockService($this->db, $q->actor, $this->audit($q));
    }

    private function master(Request $q): MasterService
    {
        return new MasterService($this->db, $q->actor, $this->audit($q));
    }

    private function supplierItems(Request $q): SupplierItems
    {
        return new SupplierItems($this->db, $q->actor, $this->audit($q));
    }

    private function purchases(Request $q): PurchaseService
    {
        return new PurchaseService($this->db, $q->actor, $this->audit($q), $this->storage . '/uploads/receipts');
    }

    private function requestOrders(Request $q): RequestOrderService
    {
        return new RequestOrderService($this->db, $q->actor, $this->audit($q));
    }

    private function resetter(Request $q): ResetService
    {
        return new ResetService($this->db, $q->actor, $this->audit($q), $this->storage . '/uploads/receipts');
    }

    private function reports(Request $q): ReportService
    {
        return new ReportService($this->db, $q->actor);
    }

    private function limit(string $bucket, int $perMinute): void
    {
        $this->limiter ??= new RateLimiter($this->storage . '/ratelimit', Env::bool('RATE_LIMIT_ENABLED', true));
        $retry = $this->limiter->hit($bucket, $perMinute, 60);
        if ($retry > 0) {
            throw ApiException::tooManyRequests($retry);
        }
    }

    /** @return array<string, mixed> */
    private function publicSettings(Request $q): array
    {
        $s = Settings::all($this->db);

        return [
            'allow_unregistered_store' => (bool) $s['allow_unregistered_store'],
            'auto_receive_on_submit' => (bool) $s['auto_receive_on_submit'],
        ];
    }

    /** Public, non-secret configuration for the browser app. */
    private function config(Request $q): array
    {
        return [
            'app' => 'inventory',
            'name' => self::NAME,
            'logo' => self::LOGO,
            'module_key' => Env::get('PORTAL_MODULE_KEY', 'purchase'),
            'portal_url' => rtrim(Env::get('PORTAL_URL', '') ?? '', '/'),
            'timezone' => Support::timezone()->getName(),
            'dev_auth' => Authenticator::devAuthEnabled($q->server),
        ];
    }

    /** @return array<string, mixed> */
    private function health(): array
    {
        $database = 'not_configured';
        $schema = 'unknown';
        $portalTables = 'unknown';
        if ($this->db->isConfigured()) {
            try {
                $this->db->scalar('SELECT 1');
                $database = 'ok';
                $schema = $this->db->scalar('SELECT COUNT(*) FROM inventory_migrations WHERE version = ?', [Schema::VERSION]) ? 'ok' : 'missing';
            } catch (\PDOException $e) {
                $database = str_contains($e->getMessage(), 'inventory_migrations') ? 'ok' : 'error';
                $schema = 'missing';
            }
            if ($database === 'ok') {
                try {
                    $this->db->scalar('SELECT COUNT(*) FROM app_users');
                    $portalTables = 'ok';
                } catch (\PDOException) {
                    $portalTables = 'missing';
                }
            }
        }
        $storageOk = is_writable($this->storage . '/cache') && is_writable($this->storage . '/uploads');
        $ok = $database === 'ok' && $schema === 'ok' && $storageOk && Env::get('PORTAL_API_URL') !== null;

        return [
            'status' => $ok ? 'ok' : 'degraded',
            'database' => $database,
            'schema' => $schema,
            'schema_version' => Schema::VERSION,
            'portal_tables' => $portalTables,
            'portal_api' => Env::get('PORTAL_API_URL') !== null ? 'configured' : 'missing',
            'storage' => $storageOk ? 'ok' : 'not_writable',
            'extensions' => [
                'pdo_mysql' => extension_loaded('pdo_mysql'),
                'curl' => extension_loaded('curl'),
                'mbstring' => extension_loaded('mbstring'),
                'bcmath' => extension_loaded('bcmath'),
                'gd' => extension_loaded('gd'),
                'fileinfo' => extension_loaded('fileinfo'),
                'zip' => class_exists(\ZipArchive::class),
            ],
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
        error_log('VanDamik Inventory ' . trim($line));
    }
}
