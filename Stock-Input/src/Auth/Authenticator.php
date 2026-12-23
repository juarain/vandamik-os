<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Auth;

use VanDamik\StockInput\Core\ApiException;
use VanDamik\StockInput\Core\Env;
use VanDamik\StockInput\Core\Request;

/**
 * Turns the visitor's Portal session into an Actor via the Portal API.
 *
 * The Portal sets one HttpOnly cookie (vdos_session) for the whole Van Damik domain, so the browser
 * sends it to this app too. This app never reads users or passwords itself: it forwards the token
 * to GET {PORTAL_API_URL}/v1/access/check and uses the answer.
 *
 * Local development only: when APP_ENV=local, DEV_AUTH=true, the app runs on
 * PHP's built-in server (php -S) and the request comes from this computer,
 * the header "X-Dev-User: owner|admin|staff|staff2" picks a test user. All four
 * conditions are required, so this path can never be active on cPanel (which
 * never runs the built-in server).
 */
final class Authenticator
{
    private const DEV_USERS = [
        'owner' => [1, 'Owner Uji', 'owner'],
        'admin' => [2, 'Admin Uji', 'admin'],
        'staff' => [3, 'Staff Uji', 'staff'],
        'staff2' => [4, 'Staff Kedua', 'staff'],
    ];

    /** @param array<string, mixed> $settings */
    public function __construct(
        private readonly PortalAccess $portal,
        private readonly array $settings,
    ) {
    }

    public static function devAuthEnabled(array $server): bool
    {
        $remote = (string) ($server['REMOTE_ADDR'] ?? '');

        return Env::get('APP_ENV', 'production') === 'local'
            && Env::bool('DEV_AUTH')
            && PHP_SAPI === 'cli-server'
            && in_array($remote, ['127.0.0.1', '::1'], true);
    }

    public function authenticate(Request $request): Actor
    {
        $dev = $request->header('x-dev-user');
        if ($dev !== null && self::devAuthEnabled($request->server)) {
            $user = self::DEV_USERS[$dev] ?? null;
            if ($user === null) {
                throw ApiException::unauthorized('session_invalid', 'Pengguna uji tidak dikenal.');
            }
            [$id, $name, $role] = $user;

            return new Actor($id, $name, $dev . '@contoh.test', $role, ucfirst($role), Capabilities::resolve($role, null, $this->settings));
        }

        [$token, $fromCookie] = self::token($request);
        if ($token === null) {
            throw ApiException::unauthorized('unauthenticated', 'Sesi tidak ditemukan. Silakan masuk melalui Portal.');
        }
        // The browser sends the cookie automatically, also when another website starts the request:
        // changes are only accepted from this app's own pages.
        if ($fromCookie && $request->isWrite()) {
            self::requireSameOrigin($request);
        }

        $access = $this->portal->check($token, $request->clientIp, $request->header('user-agent') ?? '');
        $user = $access['user'];
        $role = $access['role'];
        $roleKey = in_array($role['key'] ?? '', ['owner', 'admin', 'staff'], true) ? (string) $role['key'] : 'staff';

        return new Actor(
            (int) $user['id'],
            mb_substr((string) ($user['full_name'] ?? $user['email'] ?? 'Pengguna'), 0, 120),
            (string) ($user['email'] ?? ''),
            $roleKey,
            (string) ($role['name'] ?? ucfirst($roleKey)),
            Capabilities::resolve($roleKey, $access['capabilities'], $this->settings),
            $access['apps'] ?? [],
        );
    }

    /** @return array{0: ?string, 1: bool} the session token, and whether it came from the cookie */
    public static function token(Request $request): array
    {
        $bearer = $request->bearerToken();
        if ($bearer !== null) {
            return [$bearer, false];
        }
        $name = Env::get('SESSION_COOKIE_NAME', 'vdos_session') ?? 'vdos_session';
        $cookie = $request->cookie($name);

        return $cookie !== null && preg_match('/^vds_[A-Za-z0-9_-]{43}$/', $cookie) === 1 ? [$cookie, true] : [null, false];
    }

    public static function requireSameOrigin(Request $request): void
    {
        $origin = $request->header('origin');
        $host = strtolower((string) ($request->server['HTTP_HOST'] ?? ''));
        $parts = $origin !== null ? parse_url($origin) : false;
        $originHost = is_array($parts) && isset($parts['host']) ? strtolower($parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '')) : '';
        if ($originHost !== '' && $host !== '' && $originHost === $host) {
            return;
        }
        // Pages served from the frontend host (Vercel), which forwards /api to this server.
        if ($originHost !== '' && in_array($originHost, self::frontendHosts(), true)) {
            return;
        }
        throw ApiException::forbidden('Permintaan ditolak karena tidak berasal dari halaman aplikasi ini. Muat ulang halaman lalu coba lagi.', 'origin_required');
    }

    /** @return list<string> hosts (with port, if any) listed in FRONTEND_ORIGINS */
    public static function frontendHosts(): array
    {
        $hosts = [];
        foreach (Env::list('FRONTEND_ORIGINS') as $origin) {
            $p = parse_url(trim($origin));
            if (is_array($p) && isset($p['host'])) {
                $hosts[] = strtolower($p['host'] . (isset($p['port']) ? ':' . $p['port'] : ''));
            }
        }

        return $hosts;
    }
}
