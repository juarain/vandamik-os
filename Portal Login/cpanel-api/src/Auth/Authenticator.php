<?php

declare(strict_types=1);

namespace VanDamik\Api\Auth;

use VanDamik\Api\Database\Db;
use VanDamik\Api\Domain\UserRepository;
use VanDamik\Api\Http\ApiException;
use VanDamik\Api\Http\Request;

/**
 * Turns the session token into an Actor.
 *
 * The token arrives either as the HttpOnly cookie (browser → Portal) or as a Bearer header
 * (POS / Inventory server → GET /v1/access/check, forwarding the visitor's cookie value).
 * Roles and permissions always come from the database and are re-read on every call, so a
 * revoked permission or a deactivated account takes effect on the very next request.
 */
final class Authenticator
{
    /** @param list<string> $allowedOrigins */
    public function __construct(
        private readonly Db $db,
        private readonly UserRepository $users,
        private readonly SessionStore $sessions,
        private readonly array $allowedOrigins,
    ) {
    }

    public function authenticate(Request $request): Actor
    {
        [$token, $fromCookie] = self::token($request);
        if ($token === null) {
            throw ApiException::unauthorized('unauthenticated', 'Sesi tidak ditemukan. Silakan masuk kembali.');
        }

        $session = $this->sessions->find($token);
        if ($session === null || $session['state'] !== 'ok') {
            if ($fromCookie) {
                $request->responseHeaders['Set-Cookie'] = SessionStore::cookie(null);
            }
            $expired = $session !== null && $session['state'] === 'expired';
            throw ApiException::unauthorized(
                $expired ? 'session_expired' : 'session_invalid',
                $expired ? 'Sesi Anda sudah berakhir. Silakan masuk kembali.' : 'Sesi tidak valid. Silakan masuk kembali.'
            );
        }

        // A cookie is sent by the browser automatically, also when another website starts the request.
        // Changes are therefore only accepted from the Van Damik pages themselves.
        if ($fromCookie && $request->isWrite()) {
            self::requireTrustedOrigin($request, $this->allowedOrigins);
        }

        $row = $this->users->findById((int) $session['user_id']);
        if ($row === null) {
            $this->sessions->revoke((int) $session['id'], 'user_missing');
            throw ApiException::unauthorized('session_invalid', 'Sesi tidak valid. Silakan masuk kembali.');
        }
        if ($row['status'] !== 'active') {
            throw ApiException::forbidden('Akun Anda sedang dinonaktifkan. Hubungi Owner atau Admin.', 'account_inactive');
        }

        $this->sessions->touch((int) $session['id']);
        $this->users->touchLastSeen((int) $row['id']);

        return Actor::fromRow($row, $this->users->moduleKeys((int) $row['id']), (int) $session['id']);
    }

    /** @return array{0: ?string, 1: bool} token, and whether it came from the cookie */
    public static function token(Request $request): array
    {
        $bearer = $request->bearerToken();
        if ($bearer !== null) {
            return [$bearer, false];
        }
        $cookie = $request->cookie(SessionStore::cookieName());

        return $cookie !== null && $cookie !== '' ? [$cookie, true] : [null, false];
    }

    /** @param list<string> $allowedOrigins */
    public static function requireTrustedOrigin(Request $request, array $allowedOrigins): void
    {
        $origin = $request->header('origin');
        if ($origin === null || !in_array(rtrim($origin, '/'), $allowedOrigins, true)) {
            throw ApiException::forbidden('Permintaan ditolak karena tidak berasal dari halaman Van Damik OS. Muat ulang halaman lalu coba lagi.', 'origin_required');
        }
    }
}
