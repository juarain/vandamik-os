<?php

declare(strict_types=1);

namespace VanDamik\Cashflow;

use VanDamik\Cashflow\Auth\Authenticator;
use VanDamik\Cashflow\Auth\PortalAccess;
use VanDamik\Cashflow\Core\ApiException;
use VanDamik\Cashflow\Core\Audit;
use VanDamik\Cashflow\Core\ClientIp;
use VanDamik\Cashflow\Core\Db;
use VanDamik\Cashflow\Core\Env;
use VanDamik\Cashflow\Core\RateLimiter;
use VanDamik\Cashflow\Core\Outlet;
use VanDamik\Cashflow\Core\Request;
use VanDamik\Cashflow\Core\Response;
use VanDamik\Cashflow\Core\Router;
use VanDamik\Cashflow\Core\Schema;
use VanDamik\Cashflow\Core\Support;
use VanDamik\Cashflow\Domain\Dashboard;
use VanDamik\Cashflow\Domain\EntryService;
use VanDamik\Cashflow\Domain\Master;
use VanDamik\Cashflow\Domain\PurchasePayments;
use VanDamik\Cashflow\Domain\ResetService;
use VanDamik\Cashflow\Domain\Settings;
use VanDamik\Cashflow\Domain\Sync;

/** Wires configuration, services and routes for VAN DAMIK CASHFLOW (everything under /api). */
final class App
{
    public const NAME = 'Van Damik Cashflow';
    private const ID = '{id:[1-9][0-9]{0,11}}';

    private readonly Router $router;
    private readonly Db $db;
    private readonly string $storage;
    private ?RateLimiter $limiter = null;
    private ?array $synced = null;

    public function __construct(?Db $db = null)
    {
        $this->storage = rtrim(Env::get('STORAGE_PATH', CF_ROOT . '/storage') ?? '', '/\\');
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
        $this->synced = null;
        try {
            $request->clientIp = ClientIp::resolve($request->server, Env::bool('TRUST_CLOUDFLARE', false), Env::get('PROXY_SECRET'));
            $route = $this->router->match($request->method, $request->path);
            // Installs / upgrades the cashflow_* tables once (flag file afterwards).
            Schema::ensure($this->db, $this->storage, Env::get('DB_DATABASE', '') ?? '');
            Outlet::boot($this->db);
            $this->limit('ip:' . $request->clientIp, Env::int('RATE_LIMIT_IP_PER_MINUTE', 600));
            if ($route['options']['auth']) {
                $request->actor = (new Authenticator($this->portal(), []))->authenticate($request);
                Outlet::resolve($this->db, $request->actor->userId, $request->actor->roleKey, $request->header('x-outlet') ?? $request->query('outlet'));
                if ($request->isWrite()) {
                    $this->limit('write:' . $request->actor->userId, Env::int('RATE_LIMIT_WRITE_PER_MINUTE', 90));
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

        $r->add('GET', '/', static fn (): array => ['service' => 'van-damik-cashflow', 'health' => '/api/health'], $public);
        $r->add('GET', '/health', fn (): array => $this->health(), $public);
        $r->add('GET', '/config', fn (Request $q): array => $this->config($q), $public);

        $r->add('GET', '/me', function (Request $q): array {
            $s = $q->actor->can('cashflow.view') ? Settings::all($this->db) : null;

            return [
                'user' => $q->actor->toArray(),
                'outlet' => Outlet::toArray(),
                'start_date' => $s['start_date'] ?? null,
                'purchase_available' => $q->actor->can('cashflow.view') && PurchasePayments::available($this->db),
            ];
        });

        // ---- dashboard & history (each read first brings in new POS money movements)
        $r->add('GET', '/dashboard', function (Request $q): array {
            $q->actor->require('cashflow.view', 'Anda tidak memiliki izin melihat Cashflow.');
            $sync = $this->sync();
            [$from, $to] = $this->range($q);

            return (new Dashboard($this->db, $q->actor, $this->audit($q)))->get($from, $to) + ['sync' => $sync];
        });
        $r->add('POST', '/sync', function (Request $q): array {
            $q->actor->require('cashflow.view', 'Anda tidak memiliki izin melihat Cashflow.');

            return $this->sync();
        });
        $r->add('GET', '/entries', function (Request $q): array {
            $q->actor->require('cashflow.view', 'Anda tidak memiliki izin melihat Cashflow.');
            $this->sync();
            [$limit, $offset, $page] = Support::page($q, 30);

            return $this->entries($q)->list([
                'from' => $q->query('from'), 'to' => $q->query('to'), 'direction' => $q->query('direction'), 'flow' => $q->query('flow'),
                'category_id' => $q->query('category_id'), 'source' => $q->query('source'),
                'search' => $q->query('search'),
            ], $limit, $offset, $page);
        });
        $r->add('GET', "/entries/$id", fn (Request $q, array $p): array => $this->entries($q)->get($p['id']));
        $r->add('POST', '/entries', function (Request $q): array {
            $this->sync();

            return $this->entries($q)->create($q->json());
        }, ['created' => true]);
        $r->add('POST', "/entries/$id/reverse", fn (Request $q, array $p): array => $this->entries($q)->reverse($p['id'], $q->json()));

        // ---- categories
        $r->add('GET', '/categories', fn (Request $q): array => $this->master($q)->categories());
        $r->add('POST', '/categories', fn (Request $q): array => $this->master($q)->saveCategory($q->json()), ['created' => true]);
        $r->add('PUT', "/categories/$id", fn (Request $q, array $p): array => $this->master($q)->saveCategory($q->json(), $p['id']));
        $r->add('POST', "/categories/$id/activate", fn (Request $q, array $p): array => $this->master($q)->setCategoryActive($p['id'], true));
        $r->add('POST', "/categories/$id/deactivate", fn (Request $q, array $p): array => $this->master($q)->setCategoryActive($p['id'], false));
        $r->add('DELETE', "/categories/$id", fn (Request $q, array $p): array => $this->master($q)->deleteCategory($p['id']));

        // ---- purchase payments (purchases themselves stay in Inventory & Purchase)
        $r->add('GET', '/purchases', function (Request $q): array {
            [$limit, $offset, $page] = Support::page($q, 20);

            return $this->purchases($q)->list(['status' => $q->query('status'), 'search' => $q->query('search')], $limit, $offset, $page);
        });
        $r->add('GET', "/purchases/$id", fn (Request $q, array $p): array => $this->purchases($q)->get($p['id']));
        $r->add('POST', "/purchases/$id/payments", function (Request $q, array $p): array {
            $this->sync();

            return $this->purchases($q)->pay($p['id'], $q->json());
        }, ['created' => true]);
        $r->add('POST', "/purchases/$id/refunds", fn (Request $q, array $p): array => $this->purchases($q)->refund($p['id'], $q->json()), ['created' => true]);

        // ---- settings, reset, activity log
        $r->add('GET', '/settings', function (Request $q): array {
            $q->actor->require('settings.manage', 'Hanya Owner yang dapat melihat pengaturan Cashflow.');

            return Settings::view($this->db);
        });
        $r->add('PUT', '/settings', fn (Request $q): array => Settings::update($this->db, $q->actor, $this->audit($q), $q->json()));
        $r->add('GET', '/settings/reset', fn (Request $q): array => (new ResetService($this->db, $q->actor, $this->audit($q)))->counts());
        $r->add('POST', '/settings/reset', fn (Request $q): array => (new ResetService($this->db, $q->actor, $this->audit($q)))->reset($q->json()));
        $r->add('GET', '/audit-logs', function (Request $q): array {
            $q->actor->require('audit.view', 'Anda tidak memiliki izin melihat log aktivitas.');
            [$limit, $offset, $page] = Support::page($q, 50);
            $rows = $this->db->all("SELECT * FROM cashflow_audit_logs WHERE (outlet_id IS NULL OR " . Outlet::sql() . ") ORDER BY id DESC LIMIT $limit OFFSET $offset");

            return [
                'items' => array_map(static fn (array $a): array => [
                    'id' => (int) $a['id'], 'action' => (string) $a['action'], 'actor_name' => $a['actor_name'],
                    'target_label' => $a['target_label'], 'outlet_name' => Outlet::name($a['outlet_id']), 'context' => $a['context'] !== null ? json_decode((string) $a['context'], true) : null,
                    'created_at' => (string) $a['created_at'],
                ], $rows),
                'total' => (int) $this->db->scalar('SELECT COUNT(*) FROM cashflow_audit_logs WHERE (outlet_id IS NULL OR ' . Outlet::sql() . ')'),
                'page' => $page,
                'per_page' => $limit,
            ];
        });
    }

    /** POS → ledger, at most once per request. Problems are logged and reported, never fatal for reading. */
    private function sync(): array
    {
        if ($this->synced !== null) {
            return $this->synced;
        }
        try {
            $r = (new Sync($this->db))->run();

            return $this->synced = $r + ['error' => null];
        } catch (\PDOException $e) {
            error_log('VanDamik Cashflow sync failed: ' . $e->getMessage());

            return $this->synced = ['ran' => false, 'error' => 'Data POS dan Stock Input terbaru belum dapat dibaca. Coba muat ulang.'];
        }
    }

    /** @return array{0: string, 1: string} */
    private function range(Request $q): array
    {
        $today = Support::today();
        $to = Dashboard::validDate($q->query('to')) ? (string) $q->query('to') : $today;
        $from = Dashboard::validDate($q->query('from')) ? (string) $q->query('from') : $to;

        return [$from, $to];
    }

    // ----- services

    private function portal(): PortalAccess
    {
        return new PortalAccess(
            Env::get('PORTAL_API_URL', '') ?? '',
            Env::get('PORTAL_MODULE_KEY', 'cashflow') ?? 'cashflow',
            $this->storage . '/cache/access',
            Env::int('PORTAL_ACCESS_CACHE_SECONDS', 15),
            Env::get('CA_BUNDLE_PATH'),
        );
    }

    private function audit(Request $q): Audit
    {
        return new Audit($this->db, 'cashflow_audit_logs', $q->actor, $q->clientIp, (string) $q->header('user-agent'));
    }

    private function entries(Request $q): EntryService
    {
        return new EntryService($this->db, $q->actor, $this->audit($q));
    }

    private function master(Request $q): Master
    {
        return new Master($this->db, $q->actor, $this->audit($q));
    }

    private function purchases(Request $q): PurchasePayments
    {
        return new PurchasePayments($this->db, $q->actor, $this->audit($q));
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
            'app' => 'cashflow',
            'name' => self::NAME,
            'module_key' => Env::get('PORTAL_MODULE_KEY', 'cashflow'),
            'portal_url' => rtrim(Env::get('PORTAL_URL', '') ?? '', '/'),
            'pos_url' => rtrim(Env::get('POS_URL', '') ?? '', '/'),
            'stock_url' => rtrim(Env::get('STOCK_URL', '') ?? '', '/'),
            'inventory_url' => rtrim(Env::get('INVENTORY_URL', '') ?? '', '/'),
            'timezone' => Support::timezone()->getName(),
            'today' => Support::today(),
            'dev_auth' => Authenticator::devAuthEnabled($q->server),
        ];
    }

    private function health(): array
    {
        $database = 'not_configured';
        $schema = 'unknown';
        $pos = 'unknown';
        $purchase = 'unknown';
        if ($this->db->isConfigured()) {
            try {
                $this->db->scalar('SELECT 1');
                $database = 'ok';
                $schema = $this->db->scalar('SELECT COUNT(*) FROM cashflow_migrations WHERE version = ?', [Schema::VERSION]) ? 'ok' : 'missing';
            } catch (\PDOException $e) {
                $database = str_contains($e->getMessage(), 'cashflow_migrations') ? 'ok' : 'error';
                $schema = 'missing';
            }
            if ($database === 'ok') {
                try {
                    $this->db->scalar('SELECT COUNT(*) FROM pos_payments WHERE 1 = 0');
                    $pos = 'ok';
                } catch (\PDOException) {
                    $pos = 'missing';
                }
                $purchase = PurchasePayments::available($this->db) ? 'ok' : 'missing';
            }
        }
        $storageOk = is_writable($this->storage . '/cache') && is_writable($this->storage . '/logs');
        $ok = $database === 'ok' && $schema === 'ok' && $storageOk && Env::get('PORTAL_API_URL') !== null;

        return [
            'status' => $ok ? 'ok' : 'degraded',
            'database' => $database,
            'schema' => $schema,
            'schema_version' => Schema::VERSION,
            'pos_tables' => $pos,
            'purchase_tables' => $purchase,
            'portal_api' => Env::get('PORTAL_API_URL') !== null ? 'configured' : 'missing',
            'storage' => $storageOk ? 'ok' : 'not_writable',
            'extensions' => ['pdo_mysql' => extension_loaded('pdo_mysql'), 'curl' => extension_loaded('curl'), 'mbstring' => extension_loaded('mbstring')],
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
        error_log('VanDamik Cashflow ' . trim($line));
    }
}
