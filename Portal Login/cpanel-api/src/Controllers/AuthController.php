<?php

declare(strict_types=1);

namespace VanDamik\Api\Controllers;

use VanDamik\Api\Audit\AuditLogger;
use VanDamik\Api\Auth\Authenticator;
use VanDamik\Api\Auth\LinkTokens;
use VanDamik\Api\Auth\Passwords;
use VanDamik\Api\Auth\SessionStore;
use VanDamik\Api\Database\Db;
use VanDamik\Api\Domain\Presenter;
use VanDamik\Api\Domain\UserRepository;
use VanDamik\Api\Domain\Validator;
use VanDamik\Api\Http\ApiException;
use VanDamik\Api\Http\Request;
use VanDamik\Api\Mail\Mailer;
use VanDamik\Api\Mail\Messages;
use VanDamik\Api\Security\RateLimiter;

/**
 * Public sign-in endpoints: login, logout, invitation activation, forgotten password, and the
 * one-time setup of the first Owner. Every endpoint that sets the session cookie only accepts
 * requests from the Van Damik pages (Origin check), and is rate limited per IP.
 */
final class AuthController
{
    public const LOCK_AFTER_FAILURES = 10;
    public const LOCK_MINUTES = 15;

    private const BAD_LOGIN = 'Email atau password salah. Jika akun Anda baru dibuat, buka dulu link aktivasi dari Owner atau Admin.';
    private const BAD_LINK = 'Link ini tidak valid, sudah dipakai, atau sudah kedaluwarsa. Minta Owner atau Admin membuat link baru.';

    /** @param list<string> $allowedOrigins */
    public function __construct(
        private readonly Db $db,
        private readonly UserRepository $users,
        private readonly SessionStore $sessions,
        private readonly LinkTokens $links,
        private readonly AuditLogger $audit,
        private readonly RateLimiter $limiter,
        private readonly Mailer $mailer,
        private readonly array $allowedOrigins,
        private readonly string $portalUrl,
    ) {
    }

    /** POST /v1/auth/login {email, password} */
    public function login(Request $request): array
    {
        Authenticator::requireTrustedOrigin($request, $this->allowedOrigins);
        $this->limit('login-ip:' . $request->clientIp, max(1, \VanDamik\Api\Support\Env::int('RATE_LIMIT_LOGIN_PER_10_MINUTES', 20)), 600);

        $input = $request->json();
        $email = is_string($input['email'] ?? null) ? mb_strtolower(trim($input['email'])) : '';
        $password = is_string($input['password'] ?? null) ? $input['password'] : '';
        $fields = [];
        if ($email === '') {
            $fields['email'] = 'Email wajib diisi.';
        }
        if ($password === '') {
            $fields['password'] = 'Password wajib diisi.';
        }
        if ($fields !== []) {
            throw ApiException::validation($fields);
        }
        $this->limit('login-email:' . $email, 30, 3600);

        $row = mb_strlen($email) <= 191 ? $this->users->findByEmail($email) : null;
        if ($row !== null && $row['locked_until'] !== null && (int) $this->db->scalar('SELECT ? > UTC_TIMESTAMP()', [$row['locked_until']]) === 1) {
            Passwords::verify($password, null);
            throw new ApiException(429, 'account_locked', 'Akun dikunci sementara karena terlalu banyak salah password. Coba lagi dalam ' . self::LOCK_MINUTES . ' menit, atau minta Admin membuat link reset password.');
        }

        if (!Passwords::verify($password, $row['password_hash'] ?? null)) {
            if ($row !== null && $row['password_hash'] !== null) {
                $this->recordFailure($row);
            }
            throw ApiException::unauthorized('invalid_credentials', self::BAD_LOGIN);
        }
        if ($row['status'] !== 'active') {
            throw ApiException::forbidden('Akun Anda sedang dinonaktifkan. Hubungi Owner atau Admin.', 'account_inactive');
        }

        $newHash = Passwords::needsRehash((string) $row['password_hash']) ? Passwords::hash($password) : null;
        $this->db->run(
            'UPDATE app_users SET failed_logins = 0, locked_until = NULL, last_login_at = UTC_TIMESTAMP(),
                password_hash = COALESCE(?, password_hash), updated_at = updated_at WHERE id = ?',
            [$newHash, $row['id']]
        );

        return $this->startSession($request, (int) $row['id'], 'auth.login', ['via' => 'password']);
    }

    /** POST /v1/auth/logout — ends this device's session (if any) and removes the cookie. */
    public function logout(Request $request): array
    {
        [$token] = Authenticator::token($request);
        $request->responseHeaders['Set-Cookie'] = SessionStore::cookie(null);
        $session = $token !== null ? $this->sessions->find($token) : null;
        if ($session !== null && $session['state'] === 'ok') {
            $this->sessions->revoke((int) $session['id'], 'logout');
            $user = $this->users->findById((int) $session['user_id']);
            if ($user !== null) {
                $label = $user['full_name'] . ' <' . $user['email'] . '>';
                $this->audit->record('auth.logout', null, 'user', (int) $user['id'], $label, [], actorUserId: (int) $user['id'], actorLabel: $label);
            }
        }

        return ['logged_out' => true];
    }

    /** GET /v1/auth/link?purpose=activation|password_reset|owner_setup&token=… — what the link page shows. */
    public function linkInfo(Request $request): array
    {
        $this->limit('link-ip:' . $request->clientIp, 60, 600);
        $purpose = $request->query('purpose');
        if (!in_array($purpose, ['activation', 'password_reset', 'owner_setup'], true)) {
            throw ApiException::badRequest('Jenis link tidak dikenal.', 'link_invalid');
        }
        $link = $this->links->find((string) $request->query('token'), $purpose);
        if ($link === null) {
            throw ApiException::notFound(self::BAD_LINK, 'link_invalid');
        }
        if ($purpose === 'owner_setup') {
            if ($this->users->anyOwnerExists()) {
                throw ApiException::conflict('Owner sudah dibuat. Silakan masuk.', 'owner_exists');
            }

            return ['purpose' => $purpose, 'expires_at' => Presenter::time($link['expires_at'])];
        }
        $user = $this->users->findById((int) $link['user_id']);
        $expectedStatus = $purpose === 'activation' ? 'invited' : 'active';
        if ($user === null || $user['status'] !== $expectedStatus) {
            throw ApiException::notFound(self::BAD_LINK, 'link_invalid');
        }

        return [
            'purpose' => $purpose,
            'email' => (string) $user['email'],
            'full_name' => (string) $user['full_name'],
            'role' => (string) $user['role_name'],
            'expires_at' => Presenter::time($link['expires_at']),
        ];
    }

    /** POST /v1/auth/activate {token, password, full_name?} — accepts an invitation and signs in. */
    public function activate(Request $request): array
    {
        Authenticator::requireTrustedOrigin($request, $this->allowedOrigins);
        $this->limit('link-ip:' . $request->clientIp, 60, 600);
        $input = $request->json();

        $userId = $this->db->transaction(function () use ($input): int {
            $link = $this->links->find((string) ($input['token'] ?? ''), 'activation', true) ?? throw ApiException::notFound(self::BAD_LINK, 'link_invalid');
            $user = $this->users->findById((int) $link['user_id'], true);
            if ($user === null || $user['status'] !== 'invited') {
                $this->links->markUsed((int) $link['id']);
                throw ApiException::notFound(self::BAD_LINK, 'link_invalid');
            }
            $validator = new Validator($input);
            $name = $validator->has('full_name') ? $validator->text('full_name', 'Nama lengkap', 2, 120) : (string) $user['full_name'];
            $validator->validate();
            $this->assertPassword($input['password'] ?? null, (string) $user['email'], (string) $name);

            $this->db->run(
                "UPDATE app_users SET password_hash = ?, password_changed_at = UTC_TIMESTAMP(), status = 'active', full_name = ?,
                    activated_at = COALESCE(activated_at, UTC_TIMESTAMP()), last_login_at = UTC_TIMESTAMP(), failed_logins = 0, locked_until = NULL
                 WHERE id = ?",
                [Passwords::hash((string) $input['password']), $name, $user['id']]
            );
            $this->links->markUsed((int) $link['id']);
            $label = $name . ' <' . $user['email'] . '>';
            $this->audit->record('user.activated', null, 'user', (int) $user['id'], $label, ['via' => 'invitation_link'], actorUserId: (int) $user['id'], actorLabel: $label);

            return (int) $user['id'];
        });

        return $this->startSession($request, $userId, 'auth.login', ['via' => 'activation']);
    }

    /** POST /v1/auth/forgot {email} — emails a reset link. Same answer whether or not the email exists. */
    public function forgot(Request $request): array
    {
        Authenticator::requireTrustedOrigin($request, $this->allowedOrigins);
        if (!$this->mailer->enabled()) {
            throw ApiException::conflict('Pengiriman email belum diaktifkan. Minta Owner atau Admin membuat link reset password untuk Anda.', 'mail_not_configured');
        }
        $this->limit('forgot-ip:' . $request->clientIp, 5, 3600);
        $validator = new Validator($request->json());
        $email = $validator->email('email');
        $validator->validate();
        $this->limit('forgot-email:' . $email, 3, 3600);

        $user = $this->users->findByEmail((string) $email);
        if ($user !== null && $user['status'] === 'active') {
            $token = $this->links->issue('password_reset', (int) $user['id'], LinkTokens::RESET_TTL_EMAIL, null);
            [$subject, $body] = Messages::passwordReset((string) $user['full_name'], $this->link('/reset-password', $token), '1 jam');
            $sent = $this->mailer->send((string) $user['email'], $subject, $body);
            $label = $user['full_name'] . ' <' . $user['email'] . '>';
            $this->audit->record('auth.password_reset_requested', null, 'user', (int) $user['id'], $label, ['email_sent' => $sent] + ($sent ? [] : ['email_error' => $this->mailer->lastError]), actorUserId: (int) $user['id'], actorLabel: $label);
        }

        return ['sent' => true];
    }

    /** POST /v1/auth/reset {token, password} — sets a new password, ends all old sessions, signs in. */
    public function reset(Request $request): array
    {
        Authenticator::requireTrustedOrigin($request, $this->allowedOrigins);
        $this->limit('link-ip:' . $request->clientIp, 60, 600);
        $input = $request->json();

        $userId = $this->db->transaction(function () use ($input): int {
            $link = $this->links->find((string) ($input['token'] ?? ''), 'password_reset', true) ?? throw ApiException::notFound(self::BAD_LINK, 'link_invalid');
            $user = $this->users->findById((int) $link['user_id'], true);
            if ($user === null || $user['status'] !== 'active') {
                $this->links->markUsed((int) $link['id']);
                throw ApiException::notFound(self::BAD_LINK, 'link_invalid');
            }
            $this->assertPassword($input['password'] ?? null, (string) $user['email'], (string) $user['full_name']);
            $this->db->run(
                'UPDATE app_users SET password_hash = ?, password_changed_at = UTC_TIMESTAMP(), failed_logins = 0, locked_until = NULL, last_login_at = UTC_TIMESTAMP() WHERE id = ?',
                [Passwords::hash((string) $input['password']), $user['id']]
            );
            $this->links->markUsed((int) $link['id']);
            $this->links->cancel('password_reset', (int) $user['id']);
            $ended = $this->sessions->revokeAllForUser((int) $user['id'], 'password_reset');
            $label = $user['full_name'] . ' <' . $user['email'] . '>';
            $this->audit->record('auth.password_reset', null, 'user', (int) $user['id'], $label, ['sessions_ended' => $ended], actorUserId: (int) $user['id'], actorLabel: $label);

            return (int) $user['id'];
        });

        return $this->startSession($request, $userId, 'auth.login', ['via' => 'password_reset']);
    }

    /** POST /v1/auth/setup-owner {token, email, full_name, password} — only while no Owner exists. */
    public function setupOwner(Request $request): array
    {
        Authenticator::requireTrustedOrigin($request, $this->allowedOrigins);
        $this->limit('link-ip:' . $request->clientIp, 60, 600);
        $input = $request->json();

        $userId = $this->db->transaction(function () use ($input): int {
            $link = $this->links->find((string) ($input['token'] ?? ''), 'owner_setup', true) ?? throw ApiException::notFound(self::BAD_LINK, 'link_invalid');
            // Lock the owner role so two simultaneous setups cannot both create the first Owner.
            $role = $this->db->one("SELECT id FROM roles WHERE role_key = 'owner' FOR UPDATE") ?? throw ApiException::unavailable('Role Owner tidak ditemukan.', 'schema_incomplete');
            if ($this->users->anyOwnerExists()) {
                $this->links->markUsed((int) $link['id']);
                throw ApiException::conflict('Owner sudah dibuat. Silakan masuk.', 'owner_exists');
            }
            $validator = new Validator($input);
            $email = $validator->email('email');
            $name = $validator->text('full_name', 'Nama lengkap', 2, 120);
            $validator->validate();
            $this->assertPassword($input['password'] ?? null, (string) $email, (string) $name);
            if ($this->users->findByEmail((string) $email) !== null) {
                throw ApiException::validation(['email' => 'Email ini sudah dipakai akun lain.']);
            }
            $id = $this->db->insert(
                "INSERT INTO app_users (email, full_name, role_id, status, password_hash, password_changed_at, activated_at, last_login_at)
                 VALUES (?, ?, ?, 'active', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
                [$email, $name, $role['id'], Passwords::hash((string) $input['password'])]
            );
            $this->links->markUsed((int) $link['id']);
            $label = $name . ' <' . $email . '>';
            $this->audit->record('owner.setup', null, 'user', $id, $label, ['via' => 'setup_link'], actorUserId: $id, actorLabel: $label);

            return $id;
        });

        return $this->startSession($request, $userId, 'auth.login', ['via' => 'owner_setup']);
    }

    /** @param array<string, mixed> $context */
    private function startSession(Request $request, int $userId, string $action, array $context): array
    {
        $userAgent = $request->header('user-agent');
        $session = $this->sessions->create($userId, $request->clientIp, $userAgent);
        $request->responseHeaders['Set-Cookie'] = SessionStore::cookie($session['token']);
        $user = $this->users->findById($userId) ?? throw ApiException::unauthorized('session_invalid', 'Sesi tidak valid.');
        $label = $user['full_name'] . ' <' . $user['email'] . '>';
        $this->audit->record($action, null, 'user', $userId, $label, $context, actorUserId: $userId, actorLabel: $label);

        return ['user' => Presenter::user($user)];
    }

    /** @param array<string, mixed> $row */
    private function recordFailure(array $row): void
    {
        $this->db->run('UPDATE app_users SET failed_logins = failed_logins + 1, updated_at = updated_at WHERE id = ?', [$row['id']]);
        $failures = (int) $this->db->scalar('SELECT failed_logins FROM app_users WHERE id = ?', [$row['id']]);
        $label = $row['full_name'] . ' <' . $row['email'] . '>';
        if ($failures >= self::LOCK_AFTER_FAILURES) {
            $this->db->run(
                'UPDATE app_users SET failed_logins = 0, locked_until = UTC_TIMESTAMP() + INTERVAL ? MINUTE, updated_at = updated_at WHERE id = ?',
                [self::LOCK_MINUTES, $row['id']]
            );
            $this->audit->record('auth.account_locked', null, 'user', (int) $row['id'], $label, ['minutes' => self::LOCK_MINUTES]);
        } else {
            $this->audit->record('auth.login_failed', null, 'user', (int) $row['id'], $label, ['failures' => $failures]);
        }
    }

    private function assertPassword(mixed $password, string $email, string $name): void
    {
        $problem = Passwords::problem($password, $email, $name);
        if ($problem !== null) {
            throw ApiException::validation(['password' => $problem]);
        }
    }

    private function limit(string $bucket, int $limit, int $window): void
    {
        $retry = $this->limiter->hit($bucket, $limit, $window);
        if ($retry > 0) {
            throw ApiException::tooManyRequests($retry);
        }
    }

    private function link(string $path, string $token): string
    {
        return rtrim($this->portalUrl, '/') . $path . '?token=' . $token;
    }
}
