<?php

declare(strict_types=1);

namespace VanDamik\Api;

use VanDamik\Api\Audit\AuditLogger;
use VanDamik\Api\Auth\Authenticator;
use VanDamik\Api\Auth\LinkTokens;
use VanDamik\Api\Auth\SessionStore;
use VanDamik\Api\Controllers\AccessController;
use VanDamik\Api\Controllers\AdminModuleController;
use VanDamik\Api\Controllers\AdminRoleController;
use VanDamik\Api\Controllers\AdminUserController;
use VanDamik\Api\Controllers\AuditLogController;
use VanDamik\Api\Controllers\AuthController;
use VanDamik\Api\Controllers\HealthController;
use VanDamik\Api\Controllers\MeController;
use VanDamik\Api\Controllers\OutletController;
use VanDamik\Api\Database\Db;
use VanDamik\Api\Domain\Avatars;
use VanDamik\Api\Domain\ModuleRepository;
use VanDamik\Api\Domain\OutletRepository;
use VanDamik\Api\Domain\RoleRepository;
use VanDamik\Api\Domain\UserRepository;
use VanDamik\Api\Http\ApiException;
use VanDamik\Api\Http\ClientIp;
use VanDamik\Api\Http\Request;
use VanDamik\Api\Http\Response;
use VanDamik\Api\Http\Router;
use VanDamik\Api\Mail\Mailer;
use VanDamik\Api\Security\RateLimiter;
use VanDamik\Api\Support\Env;

/** Wires configuration, services and routes, and runs one request. */
final class App
{
    private const MODULE_KEY = '{key:[a-z][a-z0-9_]{1,31}}';
    private const USER_ID = '{id:[1-9][0-9]{0,9}}';

    private readonly Router $router;
    private readonly Db $db;
    private readonly string $storage;
    private ?AuditLogger $audit = null;
    private ?RateLimiter $limiter = null;

    /** @var list<string> */
    private readonly array $allowedOrigins;

    public function __construct()
    {
        $this->storage = rtrim(Env::get('STORAGE_PATH', VDOS_ROOT . '/storage') ?? '', '/\\');
        $this->allowedOrigins = array_map(static fn (string $origin): string => rtrim($origin, '/'), Env::list('ALLOWED_ORIGINS'));
        $this->db = new Db([
            'host' => Env::get('DB_HOST', 'localhost') ?? 'localhost',
            'port' => Env::int('DB_PORT', 3306),
            'database' => Env::get('DB_DATABASE', '') ?? '',
            'username' => Env::get('DB_USERNAME', '') ?? '',
            'password' => Env::get('DB_PASSWORD', '') ?? '',
            'ssl' => Env::bool('DB_SSL'),
            'ssl_ca' => Env::get('DB_SSL_CA'),
        ]);
        $this->router = new Router();
        $this->registerRoutes();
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

            $origin = $request->header('origin');
            if ($origin !== null) {
                $origin = rtrim($origin, '/');
                if (!in_array($origin, $this->allowedOrigins, true)) {
                    throw ApiException::forbidden('Asal permintaan tidak diizinkan.', 'origin_not_allowed');
                }
                $headers += ['Access-Control-Allow-Origin' => $origin, 'Vary' => 'Origin'];
            }

            if ($request->method === 'OPTIONS') {
                return Response::noContent()->withHeaders($headers + [
                    'Access-Control-Allow-Methods' => 'GET, POST, PUT, PATCH, DELETE, OPTIONS',
                    'Access-Control-Allow-Headers' => 'Authorization, Content-Type',
                    'Access-Control-Max-Age' => '600',
                ]);
            }

            $route = $this->router->match($request->method, $request->path);
            $this->limit('ip:' . $request->clientIp, Env::int('RATE_LIMIT_IP_PER_MINUTE', 300));

            if ($route['options']['auth']) {
                $this->authenticate($request);
            }

            $data = ($route['handler'])($request, $route['params']);
            $status = ($route['options']['created'] ?? false) ? 201 : 200;

            if ($data instanceof Response) {
                return $data->withHeaders($headers + $request->responseHeaders);
            }

            return Response::ok($data, $status)->withHeaders($headers + $request->responseHeaders);
        } catch (ApiException $e) {
            return Response::fromException($e)->withHeaders($headers + $request->responseHeaders);
        } catch (\PDOException $e) {
            $this->logError($requestId, $request, $e);

            return Response::fromException(ApiException::unavailable(
                'Database sedang tidak dapat diakses. Coba lagi beberapa saat.',
                'database_unavailable'
            ))->withHeaders($headers);
        } catch (\Throwable $e) {
            $this->logError($requestId, $request, $e);

            return Response::serverError($requestId)->withHeaders($headers);
        }
    }

    private function authenticate(Request $request): void
    {
        $authFailLimit = Env::int('RATE_LIMIT_AUTH_FAIL_PER_MINUTE', 30);
        $retry = $this->limiter()->exceeded('authfail:' . $request->clientIp, $authFailLimit, 60);
        if ($retry > 0) {
            throw ApiException::tooManyRequests($retry);
        }

        try {
            $request->actor = $this->authenticator()->authenticate($request);
        } catch (ApiException $e) {
            if ($e->status === 401) {
                $this->limiter()->hit('authfail:' . $request->clientIp, $authFailLimit, 60);
            }
            throw $e;
        }

        $this->limit('user:' . $request->actor->id, Env::int('RATE_LIMIT_USER_PER_MINUTE', 120));
        if ($request->isWrite()) {
            $this->limit('user-write:' . $request->actor->id, Env::int('RATE_LIMIT_WRITE_PER_MINUTE', 30));
        }
    }

    private function limit(string $bucket, int $perMinute): void
    {
        $retry = $this->limiter()->hit($bucket, $perMinute, 60);
        if ($retry > 0) {
            throw ApiException::tooManyRequests($retry);
        }
    }

    private function registerRoutes(): void
    {
        $r = $this->router;
        $public = ['auth' => false];

        $r->add('GET', '/', static fn (): array => ['service' => 'van-damik-os-api', 'health' => '/v1/health'], $public);
        $r->add('GET', '/v1/health', fn (): array => $this->health()->show(), $public);
        $r->add('GET', '/v1/avatars/{file:' . Avatars::FILE_PATTERN . '}', fn (Request $q, array $p): Response => $this->avatar($p['file']), $public);

        $r->add('POST', '/v1/auth/login', fn (Request $q): array => $this->auth($q)->login($q), $public);
        $r->add('POST', '/v1/auth/logout', fn (Request $q): array => $this->auth($q)->logout($q), $public);
        $r->add('GET', '/v1/auth/link', fn (Request $q): array => $this->auth($q)->linkInfo($q), $public);
        $r->add('POST', '/v1/auth/activate', fn (Request $q): array => $this->auth($q)->activate($q), $public);
        $r->add('POST', '/v1/auth/forgot', fn (Request $q): array => $this->auth($q)->forgot($q), $public);
        $r->add('POST', '/v1/auth/reset', fn (Request $q): array => $this->auth($q)->reset($q), $public);
        $r->add('POST', '/v1/auth/setup-owner', fn (Request $q): array => $this->auth($q)->setupOwner($q), $public);

        $r->add('GET', '/v1/me', fn (Request $q): array => $this->me($q)->show($q));
        $r->add('PATCH', '/v1/me', fn (Request $q): array => $this->me($q)->update($q));
        $r->add('POST', '/v1/me/password', fn (Request $q): array => $this->me($q)->changePassword($q));
        $r->add('POST', '/v1/me/avatar', fn (Request $q): array => $this->me($q)->uploadAvatar($q));
        $r->add('DELETE', '/v1/me/avatar', fn (Request $q): array => $this->me($q)->deleteAvatar($q));
        $r->add('GET', '/v1/me/modules/' . self::MODULE_KEY . '/launch', fn (Request $q, array $p): array => $this->me($q)->launch($q, $p));
        $r->add('GET', '/v1/access/check', fn (Request $q): array => (new AccessController($this->modules()))->check($q));

        $r->add('GET', '/v1/admin/users', fn (Request $q): array => $this->users($q)->index($q));
        $r->add('POST', '/v1/admin/users', fn (Request $q): array => $this->users($q)->store($q), ['created' => true]);
        $r->add('GET', '/v1/admin/users/' . self::USER_ID, fn (Request $q, array $p): array => $this->users($q)->show($q, $p));
        $r->add('PATCH', '/v1/admin/users/' . self::USER_ID, fn (Request $q, array $p): array => $this->users($q)->update($q, $p));
        $r->add('DELETE', '/v1/admin/users/' . self::USER_ID, fn (Request $q, array $p): array => $this->users($q)->destroy($q, $p));
        $r->add('PUT', '/v1/admin/users/' . self::USER_ID . '/role', fn (Request $q, array $p): array => $this->users($q)->changeRole($q, $p));
        $r->add('PUT', '/v1/admin/users/' . self::USER_ID . '/permissions', fn (Request $q, array $p): array => $this->users($q)->updatePermissions($q, $p));
        $r->add('POST', '/v1/admin/users/' . self::USER_ID . '/deactivate', fn (Request $q, array $p): array => $this->users($q)->deactivate($q, $p));
        $r->add('POST', '/v1/admin/users/' . self::USER_ID . '/reactivate', fn (Request $q, array $p): array => $this->users($q)->reactivate($q, $p));
        $r->add('POST', '/v1/admin/users/' . self::USER_ID . '/resend-invitation', fn (Request $q, array $p): array => $this->users($q)->resendInvitation($q, $p));
        $r->add('POST', '/v1/admin/users/' . self::USER_ID . '/password-reset', fn (Request $q, array $p): array => $this->users($q)->passwordResetLink($q, $p));
        $r->add('POST', '/v1/admin/users/' . self::USER_ID . '/sign-out', fn (Request $q, array $p): array => $this->users($q)->signOutEverywhere($q, $p));

        $r->add('PUT', '/v1/admin/users/' . self::USER_ID . '/outlets', fn (Request $q, array $p): array => $this->users($q)->updateOutlets($q, $p));

        $r->add('GET', '/v1/admin/outlets', fn (Request $q): array => $this->outletAdmin($q)->index($q));
        $r->add('POST', '/v1/admin/outlets', fn (Request $q): array => $this->outletAdmin($q)->store($q), ['created' => true]);
        $r->add('PATCH', '/v1/admin/outlets/' . self::USER_ID, fn (Request $q, array $p): array => $this->outletAdmin($q)->update($q, $p));

        $r->add('GET', '/v1/admin/modules', fn (Request $q): array => $this->moduleAdmin($q)->index($q));
        $r->add('POST', '/v1/admin/modules', fn (Request $q): array => $this->moduleAdmin($q)->store($q), ['created' => true]);
        $r->add('PATCH', '/v1/admin/modules/' . self::MODULE_KEY, fn (Request $q, array $p): array => $this->moduleAdmin($q)->update($q, $p));
        $r->add('DELETE', '/v1/admin/modules/' . self::MODULE_KEY, fn (Request $q, array $p): array => $this->moduleAdmin($q)->destroy($q, $p));

        $r->add('GET', '/v1/admin/roles', fn (Request $q): array => (new AdminRoleController($this->db, new RoleRepository($this->db), $this->audit($q)))->index($q));
        $r->add('PUT', '/v1/admin/roles/' . self::MODULE_KEY, fn (Request $q, array $p): array => (new AdminRoleController($this->db, new RoleRepository($this->db), $this->audit($q)))->update($q, $p));

        $r->add('GET', '/v1/admin/audit-logs', fn (Request $q): array => (new AuditLogController($this->db))->index($q));
    }

    // ----- services (created lazily, so /v1/health works even when parts are not configured)

    private function authenticator(): Authenticator
    {
        return new Authenticator($this->db, new UserRepository($this->db), new SessionStore($this->db), $this->allowedOrigins);
    }

    private function auth(Request $request): AuthController
    {
        return new AuthController(
            $this->db,
            new UserRepository($this->db),
            new SessionStore($this->db),
            new LinkTokens($this->db),
            $this->audit($request),
            $this->limiter(),
            Mailer::fromEnv(),
            $this->allowedOrigins,
            $this->portalUrl()
        );
    }

    private function portalUrl(): string
    {
        return Env::get('PORTAL_URL') ?? ($this->allowedOrigins[0] ?? '');
    }

    private function avatars(): Avatars
    {
        return new Avatars($this->storage . '/avatars');
    }

    private function avatar(string $file): Response
    {
        $bytes = $this->avatars()->read($file) ?? throw ApiException::notFound('Foto tidak ditemukan.');

        return Response::binary($bytes, 'image/jpeg', 31536000);
    }

    private function audit(?Request $request): AuditLogger
    {
        if ($request === null) {
            return new AuditLogger($this->db);
        }
        if ($this->audit === null) {
            // The portal forwards the visitor's IP and browser, since its own server makes the call.
            $forwardedIp = $request->header('x-vdos-client-ip');
            $ip = ($forwardedIp !== null && filter_var($forwardedIp, FILTER_VALIDATE_IP) !== false) ? $forwardedIp : $request->clientIp;
            $userAgent = $request->header('x-vdos-client-ua') ?? $request->header('user-agent');
            $this->audit = new AuditLogger($this->db, $ip, $userAgent);
        }

        return $this->audit;
    }

    private function limiter(): RateLimiter
    {
        return $this->limiter ??= new RateLimiter($this->storage . '/ratelimit', Env::bool('RATE_LIMIT_ENABLED', true));
    }

    private function modules(): ModuleRepository
    {
        return new ModuleRepository($this->db);
    }

    private function me(Request $request): MeController
    {
        return new MeController($this->db, new UserRepository($this->db), $this->modules(), $this->audit($request), new SessionStore($this->db), $this->avatars());
    }

    private function users(Request $request): AdminUserController
    {
        return new AdminUserController(
            $this->db,
            new UserRepository($this->db),
            new RoleRepository($this->db),
            $this->modules(),
            new OutletRepository($this->db),
            $this->audit($request),
            new LinkTokens($this->db),
            new SessionStore($this->db),
            Mailer::fromEnv(),
            $this->portalUrl()
        );
    }

    private function moduleAdmin(Request $request): AdminModuleController
    {
        return new AdminModuleController(
            $this->db,
            $this->modules(),
            $this->audit($request),
            Env::get('APP_ENV', 'production') !== 'production',
            Env::list('MODULE_URL_ALLOWED_HOSTS')
        );
    }

    private function outletAdmin(Request $request): OutletController
    {
        return new OutletController($this->db, new OutletRepository($this->db), $this->audit($request));
    }

    private function health(): HealthController
    {
        $writable = true;
        foreach (['ratelimit', 'avatars', 'logs'] as $dir) {
            $path = $this->storage . '/' . $dir;
            $writable = $writable && (is_dir($path) || @mkdir($path, 0750, true)) && is_writable($path);
        }

        return new HealthController($this->db, Mailer::fromEnv()->enabled(), $writable);
    }

    private function logError(string $requestId, Request $request, \Throwable $e): void
    {
        $line = sprintf(
            "[%s] %s %s %s — %s: %s (%s:%d)\n",
            gmdate('Y-m-d H:i:s'),
            $requestId,
            $request->method,
            $request->path,
            $e::class,
            $e->getMessage(),
            basename($e->getFile()),
            $e->getLine()
        );
        $dir = $this->storage . '/logs';
        if (is_dir($dir) || @mkdir($dir, 0750, true)) {
            @file_put_contents($dir . '/api-' . gmdate('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX);
        }
        error_log('VanDamikOS API ' . trim($line));
    }
}
