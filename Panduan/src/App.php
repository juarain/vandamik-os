<?php

declare(strict_types=1);

namespace VanDamik\Panduan;

use VanDamik\Panduan\Auth\Authenticator;
use VanDamik\Panduan\Auth\PortalAccess;
use VanDamik\Panduan\Core\ApiException;
use VanDamik\Panduan\Core\Audit;
use VanDamik\Panduan\Core\ClientIp;
use VanDamik\Panduan\Core\Db;
use VanDamik\Panduan\Core\Env;
use VanDamik\Panduan\Core\RateLimiter;
use VanDamik\Panduan\Core\Request;
use VanDamik\Panduan\Core\Response;
use VanDamik\Panduan\Core\Router;
use VanDamik\Panduan\Core\Schema;
use VanDamik\Panduan\Core\Support;
use VanDamik\Panduan\Domain\Activity;
use VanDamik\Panduan\Domain\Guides;
use VanDamik\Panduan\Domain\Photos;

/** Wires configuration, services and routes for VAN DAMIK PANDUAN (everything under /api). */
final class App
{
    public const NAME = 'Van Damik Panduan';
    private const ID = '{id:[1-9][0-9]{0,11}}';

    private readonly Router $router;
    private readonly Db $db;
    private readonly string $storage;
    private ?RateLimiter $limiter = null;

    public function __construct(?Db $db = null)
    {
        $this->storage = rtrim(Env::get('STORAGE_PATH', KB_ROOT . '/storage') ?? '', '/\\');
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
            Schema::ensure($this->db, $this->storage, Env::get('DB_DATABASE', '') ?? '');
            Guides::sync($this->db, $this->storage, Env::get('DB_DATABASE', '') ?? '');
            $this->limit('ip:' . $request->clientIp, Env::int('RATE_LIMIT_IP_PER_MINUTE', 600));
            if ($route['options']['auth']) {
                $request->actor = (new Authenticator($this->portal(), []))->authenticate($request);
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

        $r->add('GET', '/', static fn (): array => ['service' => 'van-damik-panduan', 'health' => '/api/health'], $public);
        $r->add('GET', '/health', fn (): array => $this->health(), $public);
        $r->add('GET', '/config', fn (Request $q): array => $this->config($q), $public);
        $r->add('GET', '/me', static fn (Request $q): array => ['user' => $q->actor->toArray()]);

        $r->add('GET', '/guides', fn (Request $q): array => $this->guides($q)->list());
        $r->add('POST', '/guides', fn (Request $q): array => $this->guides($q)->save($q->json()), ['created' => true]);
        $r->add('GET', "/guides/$id", fn (Request $q, array $p): array => $this->guides($q)->get($p['id']));
        $r->add('PUT', "/guides/$id", fn (Request $q, array $p): array => $this->guides($q)->save($q->json(), $p['id']));
        $r->add('DELETE', "/guides/$id", fn (Request $q, array $p): array => $this->guides($q)->delete($p['id']));
        $r->add('POST', "/guides/$id/read", fn (Request $q, array $p): array => $this->guides($q)->markRead($p['id']));
        $r->add('GET', "/guides/$id/readers", fn (Request $q, array $p): array => $this->guides($q)->readers($p['id'], Env::get('PORTAL_MODULE_KEY', 'knowledge') ?? 'knowledge'));
        $r->add('PUT', "/guides/$id/status", fn (Request $q, array $p): array => $this->guides($q)->setStatus($p['id'], $q->json()));
        $r->add('POST', "/guides/$id/restore", fn (Request $q, array $p): array => $this->guides($q)->restore($p['id']));

        $r->add('POST', '/photos', fn (Request $q): array => $this->photos($q)->store($q->file('file')), ['created' => true]);
        $r->add('GET', "/photos/$id", fn (Request $q, array $p): Response => $this->photos($q)->serve($p['id']));
        $r->add('GET', '/activity', function (Request $q): array {
            [$limit, $offset, $page] = Support::page($q, 40);

            return Activity::list($this->db, $q->actor, [
                'group' => $q->query('group'), 'from' => $this->date($q, 'from'), 'to' => $this->date($q, 'to'),
            ], $limit, $offset, $page);
        });
    }

    // ----- services

    private function portal(): PortalAccess
    {
        return new PortalAccess(
            Env::get('PORTAL_API_URL', '') ?? '',
            Env::get('PORTAL_MODULE_KEY', 'knowledge') ?? 'knowledge',
            $this->storage . '/cache/access',
            Env::int('PORTAL_ACCESS_CACHE_SECONDS', 15),
            Env::get('CA_BUNDLE_PATH'),
        );
    }

    private function audit(Request $q): Audit
    {
        return new Audit($this->db, 'kb_audit_logs', $q->actor, $q->clientIp, (string) $q->header('user-agent'));
    }

    private function guides(Request $q): Guides
    {
        return new Guides($this->db, $q->actor, $this->audit($q));
    }

    private function photos(Request $q): Photos
    {
        return new Photos($this->db, $q->actor, $this->storage . '/uploads/panduan');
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
            'app' => 'panduan',
            'name' => self::NAME,
            'module_key' => Env::get('PORTAL_MODULE_KEY', 'knowledge'),
            'portal_url' => rtrim(Env::get('PORTAL_URL', '') ?? '', '/'),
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
        $guides = null;
        if ($this->db->isConfigured()) {
            try {
                $this->db->scalar('SELECT 1');
                $database = 'ok';
                $schema = $this->db->scalar('SELECT COUNT(*) FROM kb_migrations WHERE version = ?', [Schema::VERSION]) ? 'ok' : 'missing';
            } catch (\PDOException $e) {
                $database = str_contains($e->getMessage(), 'kb_migrations') ? 'ok' : 'error';
                $schema = 'missing';
            }
            if ($schema === 'ok') {
                $guides = (int) $this->db->scalar('SELECT COUNT(*) FROM kb_articles WHERE builtin_key IS NOT NULL');
            }
        }
        $uploads = $this->storage . '/uploads/panduan';
        if (!is_dir($uploads)) {
            @mkdir($uploads, 0750, true);
        }
        $storageOk = is_writable($this->storage . '/cache') && is_writable($this->storage . '/logs') && is_writable($uploads);
        $ok = ($guides ?? 0) > 0 && $database === 'ok' && $schema === 'ok' && $storageOk && Env::get('PORTAL_API_URL') !== null;

        return [
            'status' => $ok ? 'ok' : 'degraded',
            'database' => $database,
            'schema' => $schema,
            'schema_version' => Schema::VERSION,
            'guides' => $guides,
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
        error_log('VanDamik Panduan ' . trim($line));
    }
}
