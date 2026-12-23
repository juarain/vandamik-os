<?php

declare(strict_types=1);

namespace VanDamik\Pos;

use VanDamik\Pos\Auth\Authenticator;
use VanDamik\Pos\Auth\PortalAccess;
use VanDamik\Pos\Core\ApiException;
use VanDamik\Pos\Core\Audit;
use VanDamik\Pos\Core\ClientIp;
use VanDamik\Pos\Core\Db;
use VanDamik\Pos\Core\Env;
use VanDamik\Pos\Core\RateLimiter;
use VanDamik\Pos\Core\Outlet;
use VanDamik\Pos\Core\Request;
use VanDamik\Pos\Core\Response;
use VanDamik\Pos\Core\Router;
use VanDamik\Pos\Core\Schema;
use VanDamik\Pos\Core\Support;
use VanDamik\Pos\Domain\CashCategories;
use VanDamik\Pos\Domain\Catalog;
use VanDamik\Pos\Domain\MenuAdmin;
use VanDamik\Pos\Domain\PaymentGateways;
use VanDamik\Pos\Domain\PaymentMethods;
use VanDamik\Pos\Domain\ReportService;
use VanDamik\Pos\Domain\ResetService;
use VanDamik\Pos\Domain\Settings;
use VanDamik\Pos\Domain\ShiftService;
use VanDamik\Pos\Domain\StockView;
use VanDamik\Pos\Domain\TransactionService;

/** Wires configuration, services and routes for VAN DAMIK POS (everything under /api). */
final class App
{
    public const NAME = 'Van Damik POS';
    public const LOGO = 'assets/logo.png';
    private const ID = '{id:[1-9][0-9]{0,11}}';

    private readonly Router $router;
    private readonly Db $db;
    private readonly string $storage;
    private ?RateLimiter $limiter = null;

    public function __construct(?Db $db = null)
    {
        $this->storage = rtrim(Env::get('STORAGE_PATH', POS_ROOT . '/storage') ?? '', '/\\');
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
            $this->limit('ip:' . $request->clientIp, Env::int('RATE_LIMIT_IP_PER_MINUTE', 900));
            if ($route['options']['auth']) {
                $request->actor = (new Authenticator($this->portal(), Settings::all($this->db)))->authenticate($request);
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
        $owner = '{type:product|variant|addon}/' . $id;

        $r->add('GET', '/', static fn (): array => ['service' => 'van-damik-pos', 'health' => '/api/health'], $public);
        $r->add('GET', '/health', fn (): array => $this->health(), $public);
        $r->add('GET', '/config', fn (Request $q): array => $this->config($q), $public);

        $r->add('GET', '/me', fn (Request $q): array => [
            'user' => $q->actor->toArray(),
            'settings' => $this->publicSettings(),
            'shift' => $q->actor->can('pos.sell') ? $this->shifts($q)->current() : null,
            'payment_methods' => $this->payments($q)->list(),
            'outlet' => Outlet::toArray(),
        ]);

        // ---- cashier
        $r->add('GET', '/menu', function (Request $q): array {
            if (!$q->actor->can('pos.sell') && !$q->actor->can('transactions.manual')) {
                throw ApiException::forbidden('Anda tidak memiliki izin menggunakan kasir.', 'permission_denied');
            }

            return (new Catalog($this->db))->menu();
        });
        $r->add('POST', '/transactions', fn (Request $q): array => $this->transactions($q)->create($q->json()), ['created' => true]);
        $r->add('GET', '/transactions', function (Request $q): array {
            [$limit, $offset, $page] = Support::page($q, 30);

            return $this->transactions($q)->list([
                'from' => $q->query('from'), 'to' => $q->query('to'), 'status' => $q->query('status'), 'method' => $q->query('method'),
                'channel' => $q->query('channel'), 'cashier_id' => $q->query('cashier_id'), 'search' => $q->query('search'), 'order_type' => $q->query('order_type'),
                'shift_id' => $q->query('shift_id'), 'mine' => $q->query('mine') === '1',
            ], $limit, $offset, $page);
        });
        $r->add('GET', '/transactions/pending', fn (Request $q): array => $this->transactions($q)->pending());
        $r->add('GET', "/transactions/$id", fn (Request $q, array $p): array => $this->transactions($q)->get($p['id']));
        $r->add('POST', "/transactions/$id/confirm-payment", fn (Request $q, array $p): array => $this->transactions($q)->confirmPayment($p['id']));
        $r->add('POST', "/transactions/$id/cancel", fn (Request $q, array $p): array => $this->transactions($q)->cancel($p['id'], $q->json()));
        $r->add('POST', "/transactions/$id/void", fn (Request $q, array $p): array => $this->transactions($q)->void($p['id'], $q->json()));
        $r->add('POST', "/transactions/$id/printed", fn (Request $q, array $p): array => $this->transactions($q)->markPrinted($p['id']));

        $r->add('GET', '/shifts/current', function (Request $q): array {
            $shift = $this->shifts($q)->current();

            return ['shift' => $shift, 'opening' => $shift === null ? $this->shifts($q)->opening() : null];
        });
        $r->add('POST', '/shifts', fn (Request $q): array => $this->shifts($q)->open($q->json()), ['created' => true]);
        $r->add('GET', '/shifts', function (Request $q): array {
            [$limit, $offset, $page] = Support::page($q, 30);

            return $this->shifts($q)->list($q->query('from'), $q->query('to'), $limit, $offset, $page);
        });
        $r->add('GET', "/shifts/$id", fn (Request $q, array $p): array => $this->shifts($q)->get($p['id']));
        $r->add('POST', "/shifts/$id/entries", fn (Request $q, array $p): array => $this->shifts($q)->addEntry($p['id'], $q->json()));
        $r->add('POST', "/shifts/$id/close", fn (Request $q, array $p): array => $this->shifts($q)->close($p['id'], $q->json()));
        // Cash categories: the cashier only reads the active ones; Owner/Admin manage them in Backoffice.
        $r->add('GET', '/cash-categories', fn (Request $q): array => $this->cashCategories($q)->active());
        $r->add('GET', '/admin/cash-categories', fn (Request $q): array => $this->cashCategories($q)->all());
        $r->add('POST', '/admin/cash-categories', fn (Request $q): array => $this->cashCategories($q)->create($q->json()), ['created' => true]);
        $r->add('PUT', "/admin/cash-categories/$id", fn (Request $q, array $p): array => $this->cashCategories($q)->update($p['id'], $q->json()));
        $r->add('DELETE', "/admin/cash-categories/$id", fn (Request $q, array $p): array => $this->cashCategories($q)->delete($p['id']));

        // Callbacks of a payment gateway. No provider is connected yet, so every call is refused (PaymentGateways).
        $r->add('POST', '/payments/webhook/{provider:[a-z0-9-]{2,24}}', static fn (Request $q, array $p): array => PaymentGateways::adapter((string) $p['provider']) === null
            ? throw ApiException::notFound('Penyedia pembayaran tidak dikenal.')
            : throw ApiException::unavailable('Penyedia pembayaran belum aktif.', 'gateway_inactive'), $public);

        // ---- stock (read-only)
        $r->add('GET', '/stock', fn (Request $q): array => (new StockView($this->db, $q->actor))->list(
            $q->query('search'),
            $q->query('category_id') !== null ? (int) $q->query('category_id') : null,
            in_array($q->query('status'), ['safe', 'low', 'out'], true) ? $q->query('status') : null
        ));
        $r->add('GET', '/stock/categories', fn (Request $q): array => (new StockView($this->db, $q->actor))->categories());
        $r->add('GET', "/stock/$id/movements", function (Request $q, array $p): array {
            [$limit, $offset, $page] = Support::page($q, 30);

            return (new StockView($this->db, $q->actor))->movements($p['id'], $limit, $offset) + ['page' => $page, 'per_page' => $limit];
        });

        // ---- backoffice: menu
        $r->add('GET', '/admin/categories', fn (Request $q): array => $this->menuAdmin($q)->categories());
        $r->add('POST', '/admin/categories', fn (Request $q): array => $this->menuAdmin($q)->saveCategory($q->json()), ['created' => true]);
        $r->add('PUT', '/admin/categories/order', fn (Request $q): array => $this->menuAdmin($q)->reorderCategories($q->json()));
        $r->add('PUT', "/admin/categories/$id", fn (Request $q, array $p): array => $this->menuAdmin($q)->saveCategory($q->json(), $p['id']));
        $r->add('DELETE', "/admin/categories/$id", fn (Request $q, array $p): array => $this->menuAdmin($q)->deleteCategory($p['id']));
        $r->add('POST', "/admin/categories/$id/archive", fn (Request $q, array $p): array => $this->menuAdmin($q)->setCategoryStatus($p['id'], 'archived'));
        $r->add('POST', "/admin/categories/$id/restore", fn (Request $q, array $p): array => $this->menuAdmin($q)->setCategoryStatus($p['id'], 'active'));
        $r->add('PUT', "/admin/categories/$id/addon-groups", fn (Request $q, array $p): array => $this->menuAdmin($q)->setCategoryGroups($p['id'], $q->json()));

        $r->add('GET', '/admin/products', fn (Request $q): array => $this->menuAdmin($q)->products(
            $q->query('search'),
            $q->query('category_id') !== null ? (int) $q->query('category_id') : null,
            $q->query('archived') === '1'
        ));
        $r->add('POST', '/admin/products', fn (Request $q): array => $this->menuAdmin($q)->saveProduct($q->json()), ['created' => true]);
        $r->add('GET', "/admin/products/$id", fn (Request $q, array $p): array => $this->menuAdmin($q)->product($p['id']));
        $r->add('PUT', "/admin/products/$id", fn (Request $q, array $p): array => $this->menuAdmin($q)->saveProduct($q->json(), $p['id']));
        $r->add('POST', "/admin/products/$id/archive", fn (Request $q, array $p): array => $this->menuAdmin($q)->setProductStatus($p['id'], 'archived'));
        $r->add('POST', "/admin/products/$id/restore", fn (Request $q, array $p): array => $this->menuAdmin($q)->setProductStatus($p['id'], 'active'));
        $r->add('PUT', "/admin/products/$id/availability", fn (Request $q, array $p): array => $this->menuAdmin($q)->setAvailability($p['id'], $q->json()));
        $r->add('POST', "/admin/products/$id/photo", fn (Request $q, array $p): array => $this->menuAdmin($q)->uploadProductPhoto($p['id'], $q->file('file')));
        $r->add('PUT', "/admin/products/$id/addon-overrides", fn (Request $q, array $p): array => $this->menuAdmin($q)->setOverrides($p['id'], $q->json()));
        $r->add('POST', "/admin/products/$id/variants", fn (Request $q, array $p): array => $this->menuAdmin($q)->saveVariant($q->json(), $p['id']), ['created' => true]);
        $r->add('PUT', "/admin/variants/$id", fn (Request $q, array $p): array => $this->menuAdmin($q)->saveVariant($q->json(), null, $p['id']));
        $r->add('POST', "/admin/variants/$id/archive", fn (Request $q, array $p): array => $this->menuAdmin($q)->archiveVariant($p['id']));

        $r->add('GET', '/admin/addon-groups', fn (Request $q): array => $this->menuAdmin($q)->addonGroups());
        $r->add('POST', '/admin/addon-groups', fn (Request $q): array => $this->menuAdmin($q)->saveGroup($q->json()), ['created' => true]);
        $r->add('PUT', "/admin/addon-groups/$id", fn (Request $q, array $p): array => $this->menuAdmin($q)->saveGroup($q->json(), $p['id']));
        $r->add('POST', "/admin/addon-groups/$id/archive", fn (Request $q, array $p): array => $this->menuAdmin($q)->setGroupStatus($p['id'], 'archived'));
        $r->add('POST', "/admin/addon-groups/$id/restore", fn (Request $q, array $p): array => $this->menuAdmin($q)->setGroupStatus($p['id'], 'active'));
        $r->add('PUT', "/admin/addon-groups/$id/categories", fn (Request $q, array $p): array => $this->menuAdmin($q)->setGroupCategories($p['id'], $q->json()));
        $r->add('POST', "/admin/addon-groups/$id/addons", fn (Request $q, array $p): array => $this->menuAdmin($q)->saveAddon($q->json(), $p['id']), ['created' => true]);
        $r->add('PUT', "/admin/addons/$id", fn (Request $q, array $p): array => $this->menuAdmin($q)->saveAddon($q->json(), null, $p['id']));
        $r->add('POST', "/admin/addons/$id/archive", fn (Request $q, array $p): array => $this->menuAdmin($q)->archiveAddon($p['id']));

        $r->add('GET', "/admin/recipes/$owner", fn (Request $q, array $p): array => $this->menuAdmin($q)->recipe((string) $p['type'], $p['id']));
        $r->add('PUT', "/admin/recipes/$owner", fn (Request $q, array $p): array => $this->menuAdmin($q)->saveRecipe((string) $p['type'], $p['id'], $q->json()));
        $r->add('GET', '/admin/bom', fn (Request $q): array => $this->menuAdmin($q)->bomOverview());
        $r->add('GET', '/admin/inventory-items', fn (Request $q): array => $this->menuAdmin($q)->inventoryItems());

        // ---- backoffice: payments, settings, reports, audit
        $method = '{code:[a-z0-9][a-z0-9-]{0,15}}';
        $r->add('GET', '/admin/payment-methods', fn (Request $q): array => $this->payments($q)->list());
        $r->add('POST', '/admin/payment-methods', fn (Request $q): array => $this->payments($q)->create($q->json()), ['created' => true]);
        $r->add('PUT', '/admin/payment-methods/order', fn (Request $q): array => $this->payments($q)->reorder($q->json()));
        $r->add('PUT', "/admin/payment-methods/$method", fn (Request $q, array $p): array => $this->payments($q)->update((string) $p['code'], $q->json()));
        $r->add('DELETE', "/admin/payment-methods/$method", fn (Request $q, array $p): array => $this->payments($q)->delete((string) $p['code']));
        $r->add('GET', '/admin/settings', function (Request $q): array {
            $q->actor->require('settings.manage', 'Hanya Owner yang dapat melihat pengaturan POS.');

            return Settings::all($this->db);
        });
        $r->add('PUT', '/admin/settings', fn (Request $q): array => Settings::update($this->db, $q->actor, $this->audit($q), $q->json()));
        $r->add('GET', '/admin/settings/reset', fn (Request $q): array => (new ResetService($this->db, $q->actor, $this->audit($q)))->counts());
        $r->add('POST', '/admin/settings/reset', fn (Request $q): array => (new ResetService($this->db, $q->actor, $this->audit($q)))->reset($q->json()));
        $r->add('GET', '/admin/dashboard', fn (Request $q): array => $this->reports($q)->dashboard());
        $r->add('GET', '/admin/reports/sales', fn (Request $q): array => $this->reports($q)->sales(...$this->range($q)));
        $r->add('GET', '/admin/reports/export', function (Request $q): Response {
            [$from, $to, $group] = $this->range($q);
            $file = $this->reports($q)->export($from, $to, $group);
            $this->audit($q)->record('report.exported', 'report', null, 'penjualan', ['from' => $from, 'to' => $to, 'group' => $group]);

            return Response::file($file['content'], $file['type'], 'penjualan-' . $group . '-' . $from . '_' . $to . '.' . $file['ext']);
        });
        $r->add('GET', '/admin/reports/cash', function (Request $q): array {
            [$from, $to] = $this->range($q);
            [$limit, $offset, $page] = Support::page($q, 50);

            return $this->reports($q)->cash($from, $to, $q->query('type'), $q->query('category_id') !== null ? (int) $q->query('category_id') : null, $limit, $offset) + ['page' => $page, 'per_page' => $limit];
        });
        $r->add('GET', '/admin/reports/cash/export', function (Request $q): Response {
            [$from, $to] = $this->range($q);
            $file = $this->reports($q)->cashExport($from, $to, $q->query('type'), $q->query('category_id') !== null ? (int) $q->query('category_id') : null);
            $this->audit($q)->record('report.exported', 'report', null, 'kas', ['from' => $from, 'to' => $to]);

            return Response::file($file['content'], $file['type'], 'kas-masuk-keluar-' . $from . '_' . $to . '.' . $file['ext']);
        });
        $r->add('GET', '/admin/audit-logs', function (Request $q): array {
            [$limit, $offset, $page] = Support::page($q, 50);

            return $this->reports($q)->audit($q->query('action'), $limit, $offset) + ['page' => $page, 'per_page' => $limit];
        });
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function range(Request $q): array
    {
        $today = Support::today();
        $valid = static fn (?string $d): bool => $d !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1;
        $to = $valid($q->query('to')) ? (string) $q->query('to') : $today;
        $from = $valid($q->query('from')) ? (string) $q->query('from') : $to;
        $group = in_array($q->query('group'), ReportService::GROUPS, true) ? (string) $q->query('group') : 'day';

        return [$from, $to, $group];
    }

    // ----- services

    private function portal(): PortalAccess
    {
        return new PortalAccess(
            Env::get('PORTAL_API_URL', '') ?? '',
            Env::get('PORTAL_MODULE_KEY', 'pos') ?? 'pos',
            $this->storage . '/cache/access',
            Env::int('PORTAL_ACCESS_CACHE_SECONDS', 30),
            Env::get('CA_BUNDLE_PATH'),
        );
    }

    private function audit(Request $q): Audit
    {
        return new Audit($this->db, 'pos_audit_logs', $q->actor, $q->clientIp, (string) $q->header('user-agent'));
    }

    private function transactions(Request $q): TransactionService
    {
        return new TransactionService($this->db, $q->actor, $this->audit($q));
    }

    private function shifts(Request $q): ShiftService
    {
        return new ShiftService($this->db, $q->actor, $this->audit($q));
    }

    private function cashCategories(Request $q): CashCategories
    {
        return new CashCategories($this->db, $q->actor, $this->audit($q));
    }

    private function menuAdmin(Request $q): MenuAdmin
    {
        return new MenuAdmin($this->db, $q->actor, $this->audit($q), self::publicDir() . '/uploads/products');
    }

    private function reports(Request $q): ReportService
    {
        return new ReportService($this->db, $q->actor);
    }

    private function payments(Request $q): PaymentMethods
    {
        return new PaymentMethods($this->db, $q->actor, $this->audit($q));
    }

    private function limit(string $bucket, int $perMinute): void
    {
        $this->limiter ??= new RateLimiter($this->storage . '/ratelimit', Env::bool('RATE_LIMIT_ENABLED', true));
        $retry = $this->limiter->hit($bucket, $perMinute, 60);
        if ($retry > 0) {
            throw ApiException::tooManyRequests($retry);
        }
    }

    /** Settings the cashier screen needs (never secrets). */
    private function publicSettings(): array
    {
        $s = Settings::all($this->db);

        return [
            'store_name' => $s['store_name'],
            'store_address' => $s['store_address'],
            'store_phone' => $s['store_phone'],
            'receipt_footer' => $s['receipt_footer'],
            'receipt_show_logo' => (bool) $s['receipt_show_logo'],
            'paper_width' => (int) $s['paper_width'],
            'auto_print' => (bool) $s['auto_print'],
            'require_shift' => (bool) $s['require_shift'],
            'qris_expiry_minutes' => (int) $s['qris_expiry_minutes'],
            'quick_cash_amounts' => array_values((array) $s['quick_cash_amounts']),
            // The "Tambah diskon" button on the cashier screen follows this switch for everyone.
            'cashier_can_discount' => (bool) $s['cashier_can_discount'],
        ];
    }

    private function config(Request $q): array
    {
        return [
            'app' => 'pos',
            'name' => self::NAME,
            'logo' => self::LOGO,
            'module_key' => Env::get('PORTAL_MODULE_KEY', 'pos'),
            'portal_url' => rtrim(Env::get('PORTAL_URL', '') ?? '', '/'),
            // Van Damik Karyawan (attendance + opening report come before opening the cashier).
            'karyawan_url' => rtrim(Env::get('KARYAWAN_URL', '') ?? '', '/'),
            'timezone' => Support::timezone()->getName(),
            'dev_auth' => Authenticator::devAuthEnabled($q->server),
        ];
    }

    /** Web folder of this installation; on cPanel it can sit apart from the code folder. */
    private static function publicDir(): string
    {
        return defined('POS_PUBLIC_DIR') ? (string) constant('POS_PUBLIC_DIR') : POS_ROOT . '/public';
    }

    private function health(): array
    {
        $database = 'not_configured';
        $schema = 'unknown';
        $inventory = 'unknown';
        if ($this->db->isConfigured()) {
            try {
                $this->db->scalar('SELECT 1');
                $database = 'ok';
                $schema = $this->db->scalar('SELECT COUNT(*) FROM pos_migrations WHERE version = ?', [Schema::VERSION]) ? 'ok' : 'missing';
            } catch (\PDOException $e) {
                $database = str_contains($e->getMessage(), 'pos_migrations') ? 'ok' : 'error';
                $schema = 'missing';
            }
            if ($database === 'ok') {
                try {
                    $this->db->scalar('SELECT COUNT(*) FROM inventory_stock_balances');
                    $inventory = 'ok';
                } catch (\PDOException) {
                    $inventory = 'missing';
                }
            }
        }
        $storageOk = is_writable($this->storage . '/cache') && is_writable($this->storage . '/uploads') && is_writable(self::publicDir() . '/uploads/products');
        $ok = $database === 'ok' && $schema === 'ok' && $inventory === 'ok' && $storageOk && Env::get('PORTAL_API_URL') !== null;

        return [
            'status' => $ok ? 'ok' : 'degraded',
            'database' => $database,
            'schema' => $schema,
            'schema_version' => Schema::VERSION,
            'inventory_stock' => $inventory,
            'portal_api' => Env::get('PORTAL_API_URL') !== null ? 'configured' : 'missing',
            'storage' => $storageOk ? 'ok' : 'not_writable',
            'extensions' => [
                'pdo_mysql' => extension_loaded('pdo_mysql'), 'curl' => extension_loaded('curl'), 'mbstring' => extension_loaded('mbstring'),
                'bcmath' => extension_loaded('bcmath'), 'gd' => extension_loaded('gd'), 'fileinfo' => extension_loaded('fileinfo'), 'zip' => class_exists(\ZipArchive::class),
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
        error_log('VanDamik POS ' . trim($line));
    }
}
