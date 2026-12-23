<?php

declare(strict_types=1);

/**
 * End-to-end tests against a running API + a real MySQL/MariaDB database + a fake SMTP server.
 * Use tests/run-integration.sh to start everything.
 *
 * Required environment:
 *   INTEGRATION_API_URL   e.g. http://127.0.0.1:8081
 *   INTEGRATION_DB_DSN / INTEGRATION_DB_USER / INTEGRATION_DB_PASS
 *   INTEGRATION_MAIL_DIR  folder where tests/fake-smtp.php stores messages
 *   INTEGRATION_ENV_FILE  the API's test .env (used to run cli/owner-setup-link.php)
 */

putenv('VDOS_ENV_FILE=' . __DIR__ . '/does-not-exist.env');
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/TestCase.php';

const ORIGIN = 'http://localhost:3000';

$apiUrl = rtrim((string) getenv('INTEGRATION_API_URL'), '/');
$mailDir = (string) getenv('INTEGRATION_MAIL_DIR');
$envFile = (string) getenv('INTEGRATION_ENV_FILE');
$pdo = new PDO((string) getenv('INTEGRATION_DB_DSN'), (string) getenv('INTEGRATION_DB_USER'), (string) getenv('INTEGRATION_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

// --- helpers -----------------------------------------------------------------

/**
 * $session: the session token, sent as the browser would (cookie). $opts: bearer => true sends it
 * as "Authorization: Bearer" (how POS/Inventory call), origin => false omits the Origin header.
 *
 * @return array{status: int, body: array<string, mixed>, headers: array<string, string>, raw: string}
 */
function http(string $method, string $path, ?string $session = null, ?array $json = null, array $opts = []): array
{
    global $apiUrl;
    $ch = curl_init($apiUrl . $path);
    $send = ['Accept: application/json', 'User-Agent: VDOS-integration'];
    if ($session !== null) {
        $send[] = ($opts['bearer'] ?? false) ? 'Authorization: Bearer ' . $session : 'Cookie: vdos_session=' . $session;
    }
    $origin = $opts['origin'] ?? ($method === 'GET' ? null : ORIGIN);
    if (is_string($origin)) {
        $send[] = 'Origin: ' . $origin;
    }
    foreach ($opts['headers'] ?? [] as $name => $value) {
        $send[] = $name . ': ' . $value;
    }
    $headers = [];
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($name))] = trim($value);
            }

            return strlen($line);
        },
    ]);
    if ($json !== null) {
        $send[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json));
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $send);
    $raw = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return ['status' => $status, 'body' => json_decode($raw, true) ?? [], 'headers' => $headers, 'raw' => $raw];
}

function code(array $response): ?string
{
    return $response['body']['error']['code'] ?? null;
}

/** The session token the API set in its Set-Cookie header, or null. */
function cookieToken(array $response): ?string
{
    return preg_match('/^vdos_session=(vds_[A-Za-z0-9_-]{43});/', $response['headers']['set-cookie'] ?? '', $m) === 1 ? $m[1] : null;
}

function scalar(string $sql, array $params = []): mixed
{
    global $pdo;
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}

function userId(string $email): int
{
    return (int) scalar('SELECT id FROM app_users WHERE email = ?', [$email]);
}

function moduleKeys(array $me): array
{
    return array_map(static fn (array $m): string => $m['key'], $me['body']['data']['modules'] ?? []);
}

function tokenFromLink(?string $link): string
{
    return preg_match('/token=(vdl_[A-Za-z0-9_-]{43})/', (string) $link, $m) === 1 ? $m[1] : '';
}

/** Latest email for this address: [subject, body]. */
function lastMail(string $to): ?array
{
    global $mailDir;
    $files = glob($mailDir . '/*.eml') ?: [];
    sort($files);
    foreach (array_reverse($files) as $file) {
        $raw = (string) file_get_contents($file);
        if (!str_contains($raw, '<' . $to . '>')) {
            continue;
        }
        [$head, $body] = explode("\r\n\r\n", $raw, 2) + ['', ''];
        preg_match('/^Subject: (.*)$/mi', $head, $s);

        return [trim($s[1] ?? ''), (string) base64_decode(str_replace(["\r", "\n"], '', $body))];
    }

    return null;
}

/** Runs cli/owner-setup-link.php with the API test .env, as a technician would on the server. */
function setupLinkCli(): string
{
    global $envFile;
    $p = proc_open([PHP_BINARY, __DIR__ . '/../cli/owner-setup-link.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['VDOS_ENV_FILE' => $envFile] + getenv());
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    proc_close($p);

    return (string) $out;
}

function login(string $email, string $password): ?string
{
    return cookieToken(http('POST', '/v1/auth/login', null, ['email' => $email, 'password' => $password]));
}

const PW_OWNER = 'Roti bakar coklat 2026';
const PW_ADMIN = 'Sari kopi susu 77';
const PW_STAFF = 'Kasir pagi hari 11';

// =============================================================================
T::section('Health check');
$health = http('GET', '/v1/health');
T::eq(200, $health['status'], 'health endpoint answers');
T::eq('ok', $health['body']['data']['database'] ?? null, 'database reachable');
T::eq('ok', $health['body']['data']['schema'] ?? null, 'schema up to date');
T::eq('portal', $health['body']['data']['login'] ?? null, 'login handled by the portal itself (no outside service)');
T::eq('configured', $health['body']['data']['mail'] ?? null, 'email sending configured');
T::eq('no-store, private, max-age=0', $health['headers']['cache-control'] ?? null, 'responses are never cached');

// =============================================================================
T::section('Without a session everything private is refused');
T::eq('unauthenticated', code(http('GET', '/v1/me')), 'no session → 401');
T::eq('session_invalid', code(http('GET', '/v1/me', 'vds_' . str_repeat('x', 43))), 'made-up session → 401');
T::ok(str_contains(http('GET', '/v1/me', 'vds_' . str_repeat('x', 43))['headers']['set-cookie'] ?? '', 'Max-Age=0'), 'an invalid session cookie is removed');
T::eq('unauthenticated', code(http('GET', '/v1/me', 'eyJhbGciOiJSUzI1NiJ9.e30.sig', null, ['bearer' => true])), 'old Clerk-style token is ignored');
T::eq('unauthenticated', code(http('GET', '/v1/admin/users')), 'user management needs a session');

// =============================================================================
T::section('First Owner (one-time setup link)');
T::eq('link_invalid', code(http('POST', '/v1/auth/setup-owner', null, ['token' => 'vdl_' . str_repeat('a', 43), 'email' => 'x@y.test', 'full_name' => 'X', 'password' => PW_OWNER])), 'setup without a valid link refused');
$cli = setupLinkCli();
$setupToken = tokenFromLink($cli);
T::ok($setupToken !== '' && str_contains($cli, 'http://localhost:3000/siapkan-owner?token='), 'CLI prints the setup link', $cli);
T::eq('owner_setup', http('GET', '/v1/auth/link?purpose=owner_setup&token=' . $setupToken)['body']['data']['purpose'] ?? null, 'setup link recognised');
T::eq(0, (int) scalar('SELECT COUNT(*) FROM auth_tokens WHERE token_hash = ?', [$setupToken]), 'only the hash of the link is stored');
$weak = http('POST', '/v1/auth/setup-owner', null, ['token' => $setupToken, 'email' => 'owner@vandamik.test', 'full_name' => 'Adithya Pratama', 'password' => '12345678']);
T::eq(422, $weak['status'], 'weak password refused');
T::ok(isset($weak['body']['error']['fields']['password']), 'message shown next to the password field');
T::eq('origin_required', code(http('POST', '/v1/auth/setup-owner', null, ['token' => $setupToken, 'email' => 'owner@vandamik.test', 'full_name' => 'Adithya Pratama', 'password' => PW_OWNER], ['origin' => false])), 'setup only from the portal page (Origin check)');
$setup = http('POST', '/v1/auth/setup-owner', null, ['token' => $setupToken, 'email' => 'Owner@Vandamik.test', 'full_name' => 'Adithya Pratama', 'password' => PW_OWNER]);
T::eq(200, $setup['status'], 'first Owner created', $setup['raw']);
$owner = cookieToken($setup);
$cookieHeader = $setup['headers']['set-cookie'] ?? '';
T::ok($owner !== null && str_contains($cookieHeader, 'HttpOnly') && str_contains($cookieHeader, 'SameSite=Lax'), 'signed in with an HttpOnly cookie');
T::eq(0, (int) scalar('SELECT COUNT(*) FROM auth_sessions WHERE token_hash = ?', [$owner]), 'database never holds the session token itself');
T::ok(str_starts_with((string) scalar('SELECT password_hash FROM app_users WHERE email = ?', ['owner@vandamik.test']), '$argon2id$') || str_starts_with((string) scalar('SELECT password_hash FROM app_users WHERE email = ?', ['owner@vandamik.test']), '$2y$'), 'password stored only as a hash');
$me = http('GET', '/v1/me', $owner);
T::eq('owner', $me['body']['data']['user']['role']['key'] ?? null, 'becomes Owner');
T::eq(['pos', 'cashflow', 'purchase', 'stock_input', 'absence'], moduleKeys($me), 'Owner sees all five apps');
T::eq('link_invalid', code(http('POST', '/v1/auth/setup-owner', null, ['token' => $setupToken, 'email' => 'other@vandamik.test', 'full_name' => 'Owner Lain', 'password' => PW_OWNER])), 'setup link works only once');
$cli2 = setupLinkCli();
T::ok(str_contains($cli2, 'Owner sudah ada'), 'no new setup link once an Owner exists');
T::eq(1, (int) scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'owner.setup'"), 'setup written to the audit log');

// =============================================================================
T::section('Login');
$bad = http('POST', '/v1/auth/login', null, ['email' => 'owner@vandamik.test', 'password' => 'salah sekali']);
T::eq('invalid_credentials', code($bad), 'wrong password → 401');
$unknown = http('POST', '/v1/auth/login', null, ['email' => 'tidakada@vandamik.test', 'password' => 'salah sekali']);
T::ok(code($unknown) === 'invalid_credentials' && ($unknown['body']['error']['message'] ?? 1) === ($bad['body']['error']['message'] ?? 2), 'unknown email gets the same answer (no account guessing)');
T::eq('origin_required', code(http('POST', '/v1/auth/login', null, ['email' => 'owner@vandamik.test', 'password' => PW_OWNER], ['origin' => false])), 'login without Origin refused');
T::eq('origin_not_allowed', code(http('POST', '/v1/auth/login', null, ['email' => 'owner@vandamik.test', 'password' => PW_OWNER], ['origin' => 'https://evil.example'])), 'login from another website refused');
$owner2Device = login(' OWNER@vandamik.test ', PW_OWNER);
T::ok($owner2Device !== null && $owner2Device !== $owner, 'correct password → a new session for this device');
T::eq(200, http('GET', '/v1/me', $owner2Device)['status'], 'second device works');
T::eq(1, (int) scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'auth.login_failed'"), 'failed attempt on a real account logged');

// =============================================================================
T::section('Inviting users (activation link, email + shareable link)');
$invite = http('POST', '/v1/admin/users', $owner, ['email' => 'Admin@Vandamik.test', 'full_name' => 'Sari Admin', 'job_title' => 'Supervisor', 'role' => 'admin', 'modules' => ['pos', 'cashflow', 'stock_input']]);
T::eq(201, $invite['status'], 'Owner invites an Admin', $invite['raw']);
$adminLink = $invite['body']['data']['invite_link'] ?? null;
T::ok(str_starts_with((string) $adminLink, 'http://localhost:3000/aktivasi-akun?token=vdl_'), 'activation link returned to share by WhatsApp');
T::eq(true, $invite['body']['data']['email_sent'] ?? null, 'invitation email sent');
$mail = lastMail('admin@vandamik.test');
T::ok($mail !== null && $mail[0] === 'Undangan ke Van Damik OS' && str_contains($mail[1], (string) $adminLink), 'email contains the same link');
T::ok($mail !== null && str_contains($mail[1], 'Adithya Pratama mengundang Anda') && str_contains($mail[1], 'sebagai Admin'), 'email says who invited and as what');
T::eq('invited', $invite['body']['data']['user']['status'] ?? null, 'user waits for activation');
T::ok(($invite['body']['data']['login']['invitation_expires_at'] ?? null) !== null, 'link expiry shown');
$staffInvite = http('POST', '/v1/admin/users', $owner, ['email' => 'staff@vandamik.test', 'full_name' => 'Budi Staff', 'role' => 'staff', 'modules' => ['pos', 'stock_input']]);
T::eq(201, $staffInvite['status'], 'Owner invites a Staff');
$pending = http('POST', '/v1/admin/users', $owner, ['email' => 'pending@vandamik.test', 'full_name' => 'Belum Aktif', 'role' => 'staff']);
T::eq(201, $pending['status'], 'invite without apps');

$badInput = http('POST', '/v1/admin/users', $owner, ['email' => 'not-an-email', 'full_name' => 'X', 'role' => 'staff']);
T::eq(422, $badInput['status'], 'invalid input → 422');
T::ok(isset($badInput['body']['error']['fields']['email'], $badInput['body']['error']['fields']['full_name']), 'field-level messages returned');
T::eq('email_exists', code(http('POST', '/v1/admin/users', $owner, ['email' => 'staff@vandamik.test', 'full_name' => 'Duplikat', 'role' => 'staff'])), 'duplicate email → 409');
T::eq('validation_failed', code(http('POST', '/v1/admin/users', $owner, ['email' => 'x@vandamik.test', 'full_name' => 'Role Palsu', 'role' => 'superadmin'])), 'unknown role rejected');
T::eq('validation_failed', code(http('POST', '/v1/admin/users', $owner, ['email' => 'y@vandamik.test', 'full_name' => 'Modul Palsu', 'role' => 'staff', 'modules' => ['bitcoin']])), 'unknown app rejected');

// =============================================================================
T::section('Accepting the invitation');
$adminToken = tokenFromLink($adminLink);
$info = http('GET', '/v1/auth/link?purpose=activation&token=' . $adminToken);
T::eq('admin@vandamik.test', $info['body']['data']['email'] ?? null, 'activation page shows whose account it is');
T::eq('invalid_credentials', code(http('POST', '/v1/auth/login', null, ['email' => 'admin@vandamik.test', 'password' => PW_ADMIN])), 'cannot sign in before activation');
T::eq(422, http('POST', '/v1/auth/activate', null, ['token' => $adminToken, 'password' => 'sari'])['status'], 'too short password refused');
$act = http('POST', '/v1/auth/activate', null, ['token' => $adminToken, 'password' => PW_ADMIN]);
T::eq(200, $act['status'], 'Admin activates with own password', $act['raw']);
$admin = cookieToken($act);
T::ok($admin !== null, 'and is signed in straight away');
T::eq('active', scalar('SELECT status FROM app_users WHERE email = ?', ['admin@vandamik.test']), 'account active');
T::eq('link_invalid', code(http('POST', '/v1/auth/activate', null, ['token' => $adminToken, 'password' => 'Lagi dan lagi 99'])), 'activation link works only once');
T::eq(['pos', 'cashflow', 'stock_input'], moduleKeys(http('GET', '/v1/me', $admin)), 'Admin sees only the apps granted');
$staffAct = http('POST', '/v1/auth/activate', null, ['token' => tokenFromLink($staffInvite['body']['data']['invite_link'] ?? ''), 'password' => PW_STAFF, 'full_name' => 'Budi Santoso']);
$staff = cookieToken($staffAct);
T::eq('Budi Santoso', $staffAct['body']['data']['user']['full_name'] ?? null, 'name can be corrected while activating');
T::eq(['pos', 'stock_input'], moduleKeys(http('GET', '/v1/me', $staff)), 'Staff sees only the apps granted');

// =============================================================================
T::section('Admin limits (cannot take over or raise above their level)');
T::eq('role_not_assignable', code(http('POST', '/v1/admin/users', $admin, ['email' => 'o2@vandamik.test', 'full_name' => 'Owner Palsu', 'role' => 'owner'])), 'Admin cannot create an Owner');
T::eq('role_not_assignable', code(http('POST', '/v1/admin/users', $admin, ['email' => 'a2@vandamik.test', 'full_name' => 'Admin Palsu', 'role' => 'admin'])), 'Admin cannot create an Admin');
T::eq('module_not_grantable', code(http('POST', '/v1/admin/users', $admin, ['email' => 's2@vandamik.test', 'full_name' => 'Staff Dua', 'role' => 'staff', 'modules' => ['purchase']])), 'Admin cannot grant an app they lack');
T::eq(201, http('POST', '/v1/admin/users', $admin, ['email' => 's3@vandamik.test', 'full_name' => 'Staff Tiga', 'role' => 'staff', 'modules' => ['pos']])['status'], 'Admin can invite Staff with their own apps');
$ownerId = userId('owner@vandamik.test');
$adminId = userId('admin@vandamik.test');
$staffId = userId('staff@vandamik.test');
T::eq('user_not_manageable', code(http('PUT', "/v1/admin/users/$ownerId/role", $admin, ['role' => 'staff'])), 'Admin cannot demote the Owner');
T::eq('user_not_manageable', code(http('POST', "/v1/admin/users/$ownerId/deactivate", $admin)), 'Admin cannot deactivate the Owner');
T::eq('user_not_manageable', code(http('POST', "/v1/admin/users/$ownerId/password-reset", $admin)), 'Admin cannot create a reset link for the Owner');
T::eq('self_change_forbidden', code(http('PUT', "/v1/admin/users/$adminId/permissions", $admin, ['modules' => ['pos', 'cashflow', 'stock_input', 'purchase']])), 'Admin cannot change their own access');
T::eq('self_change_forbidden', code(http('PUT', "/v1/admin/users/$adminId/role", $admin, ['role' => 'owner'])), 'Admin cannot promote themself');
T::eq('module_not_grantable', code(http('PUT', "/v1/admin/users/$staffId/permissions", $admin, ['modules' => ['pos', 'stock_input', 'purchase']])), 'Admin cannot add an app they lack to Staff');
T::eq('owner_only', code(http('PUT', '/v1/admin/roles/admin', $admin, ['can_manage_modules' => true])), 'Admin cannot change role settings');
T::eq('not_module_manager', code(http('PATCH', '/v1/admin/modules/pos', $admin, ['notice' => 'x'])), 'Admin cannot edit modules until the Owner allows it');
T::eq(200, http('PUT', '/v1/admin/roles/admin', $owner, ['can_manage_modules' => true])['status'], 'Owner allows Admins to edit module settings');
T::eq(200, http('PATCH', '/v1/admin/modules/pos', $admin, ['notice' => 'Uji coba'])['status'], 'Admin can now edit module settings');
http('PUT', '/v1/admin/roles/admin', $owner, ['can_manage_modules' => false]);
T::eq('not_module_manager', code(http('PATCH', '/v1/admin/modules/pos', $admin, ['notice' => 'y'])), 'permission withdrawn again → next request refused');
T::eq('owner_role_locked', code(http('PUT', '/v1/admin/roles/owner', $owner, ['can_manage_users' => false])), 'Owner role can never be weakened');

// =============================================================================
T::section('Staff limits and request tampering');
T::eq('not_user_manager', code(http('GET', '/v1/admin/users', $staff)), 'Staff cannot open user management');
T::eq('not_user_manager', code(http('POST', '/v1/admin/users', $staff, ['email' => 'z@vandamik.test', 'full_name' => 'Zed', 'role' => 'owner'])), 'Staff cannot invite');
$tamper = http('PATCH', '/v1/me', $staff, ['full_name' => 'Budi Santoso', 'role' => 'owner', 'status' => 'active', 'modules' => ['cashflow'], 'full_access' => true]);
T::eq(200, $tamper['status'], 'profile update accepted');
T::eq('staff', $tamper['body']['data']['user']['role']['key'] ?? null, 'role in the request body is ignored');
T::eq(['pos', 'stock_input'], moduleKeys($tamper), 'apps in the request body are ignored');

// =============================================================================
T::section('Cross-site requests (cookie sent automatically by the browser)');
T::eq('origin_required', code(http('PATCH', '/v1/me', $staff, ['full_name' => 'Diretas'], ['origin' => false])), 'change without Origin refused');
T::eq('origin_not_allowed', code(http('PATCH', '/v1/me', $staff, ['full_name' => 'Diretas'], ['origin' => 'https://warung-lain.lnyk.my.id'])), 'change from another website refused');
T::eq('Budi Santoso', scalar('SELECT full_name FROM app_users WHERE id = ?', [$staffId]), 'nothing was changed');
$preflight = http('OPTIONS', '/v1/me', null, null, ['origin' => ORIGIN, 'headers' => ['Access-Control-Request-Method' => 'PATCH']]);
T::ok(!isset($preflight['headers']['access-control-allow-credentials']), 'other origins can never read the API with the cookie');

// =============================================================================
T::section('Opening apps — checked on the server every time');
T::eq('module_unavailable', code(http('GET', '/v1/me/modules/pos/launch', $staff)), 'app without URL cannot be opened');
T::eq('validation_failed', code(http('PATCH', '/v1/admin/modules/pos', $owner, ['status' => 'active'])), 'cannot activate an app without a URL');
T::eq('validation_failed', code(http('PATCH', '/v1/admin/modules/pos', $owner, ['url' => 'http://pos.vandamik.test'])), 'plain http link refused');
T::eq(200, http('PATCH', '/v1/admin/modules/pos', $owner, ['url' => 'https://pos.vandamik.test', 'status' => 'active'])['status'], 'Owner sets POS link and activates it');
T::eq('https://pos.vandamik.test', http('GET', '/v1/me/modules/pos/launch', $staff)['body']['data']['url'] ?? null, 'Staff with POS access gets the link');
T::eq('module_forbidden', code(http('GET', '/v1/me/modules/cashflow/launch', $staff)), 'Staff without Cashflow access is refused');
$check = http('GET', '/v1/access/check?module=pos', $staff, null, ['bearer' => true]);
T::eq(true, $check['body']['data']['allowed'] ?? null, 'POS server asks with the forwarded session token → allowed');
T::eq('staff@vandamik.test', $check['body']['data']['user']['email'] ?? null, 'answer names the user');
T::ok(!isset($check['body']['data']['user']['clerk_user_id']), 'no Clerk fields any more');
T::eq(200, http('PUT', "/v1/admin/users/$staffId/permissions", $owner, ['modules' => ['stock_input']])['status'], 'Owner revokes POS from Staff');
T::eq(false, http('GET', '/v1/access/check?module=pos', $staff, null, ['bearer' => true])['body']['data']['allowed'] ?? null, 'revocation applies on the very next check');
T::eq('module_unavailable', http('GET', '/v1/access/check?module=absence', $owner, null, ['bearer' => true])['body']['data']['reason'] ?? null, 'check reports apps that are not live');
http('PUT', "/v1/admin/users/$staffId/permissions", $owner, ['modules' => ['pos', 'stock_input']]);

// =============================================================================
T::section('Owner protection');
T::eq('self_change_forbidden', code(http('PUT', "/v1/admin/users/$ownerId/role", $owner, ['role' => 'staff'])), 'Owner cannot demote themself by accident');
$o2 = http('POST', '/v1/admin/users', $owner, ['email' => 'owner2@vandamik.test', 'full_name' => 'Owner Kedua', 'role' => 'owner']);
T::eq(201, $o2['status'], 'Owner can appoint a second Owner');
$owner2Id = userId('owner2@vandamik.test');
T::eq('full_access_role', code(http('PUT', "/v1/admin/users/$owner2Id/permissions", $owner, ['modules' => []])), 'per-app switches cannot remove an Owner\'s access');

// =============================================================================
T::section('Deactivating: every device is signed out at once');
$staffPhone = login('staff@vandamik.test', PW_STAFF);
$deact = http('POST', "/v1/admin/users/$staffId/deactivate", $owner);
T::eq(200, $deact['status'], 'Owner deactivates Staff');
T::eq(0, (int) scalar('SELECT COUNT(*) FROM auth_sessions WHERE user_id = ? AND revoked_at IS NULL', [$staffId]), 'all Staff sessions ended');
T::eq('session_invalid', code(http('GET', '/v1/me', $staff)), 'deactivated user is signed out of the portal');
T::eq('session_invalid', code(http('GET', '/v1/access/check?module=pos', $staffPhone, null, ['bearer' => true])), 'and out of POS / Inventory (other device too)');
T::eq('account_inactive', code(http('POST', '/v1/auth/login', null, ['email' => 'staff@vandamik.test', 'password' => PW_STAFF])), 'cannot sign in again while inactive');
T::eq(200, http('POST', "/v1/admin/users/$staffId/reactivate", $owner)['status'], 'Owner reactivates Staff');
$staff = login('staff@vandamik.test', PW_STAFF);
T::ok($staff !== null, 'reactivated user signs in with the same password');

// =============================================================================
T::section('Password reset link created by the Admin');
$reset = http('POST', "/v1/admin/users/$staffId/password-reset", $admin);
T::eq(200, $reset['status'], 'Admin creates a reset link for Staff', $reset['raw']);
$resetToken = tokenFromLink($reset['body']['data']['reset_link'] ?? '');
T::ok(str_contains((string) ($reset['body']['data']['reset_link'] ?? ''), '/reset-password?token=vdl_'), 'link to share with the user');
T::eq(true, $reset['body']['data']['email_sent'] ?? null, 'also sent by email');
T::eq('link_invalid', code(http('POST', '/v1/auth/activate', null, ['token' => $resetToken, 'password' => 'Bukan untuk ini 1'])), 'a reset link cannot be used as an activation link');
$done = http('POST', '/v1/auth/reset', null, ['token' => $resetToken, 'password' => 'Password baru staff 22']);
T::eq(200, $done['status'], 'Staff sets a new password', $done['raw']);
T::eq('session_invalid', code(http('GET', '/v1/me', $staff)), 'old sessions end after a reset');
T::eq('invalid_credentials', code(http('POST', '/v1/auth/login', null, ['email' => 'staff@vandamik.test', 'password' => PW_STAFF])), 'old password no longer works');
$staff = cookieToken($done);
T::eq(200, http('GET', '/v1/me', $staff)['status'], 'signed in with the new session');
T::eq('link_invalid', code(http('POST', '/v1/auth/reset', null, ['token' => $resetToken, 'password' => 'Sekali lagi ya 33'])), 'reset link works only once');

// =============================================================================
T::section('Forgot password (email)');
T::eq(200, http('POST', '/v1/auth/forgot', null, ['email' => 'tidakada@vandamik.test'])['status'], 'unknown email gets the same answer');
T::eq(null, lastMail('tidakada@vandamik.test'), 'and no email is sent');
T::eq(200, http('POST', '/v1/auth/forgot', null, ['email' => 'admin@vandamik.test'])['status'], 'Admin asks for a reset link');
$mail = lastMail('admin@vandamik.test');
T::ok($mail !== null && $mail[0] === 'Reset password Van Damik OS' && str_contains($mail[1], 'berlaku 1 jam'), 'reset email received');
$emailed = tokenFromLink($mail[1] ?? '');
T::eq(200, http('POST', '/v1/auth/reset', null, ['token' => $emailed, 'password' => 'Sari teh tarik 88'])['status'], 'new password set from the email link');
$admin = login('admin@vandamik.test', 'Sari teh tarik 88');
T::ok($admin !== null, 'Admin signs in with the new password');

// =============================================================================
T::section('Changing my own password');
$adminLaptop = login('admin@vandamik.test', 'Sari teh tarik 88');
T::eq('validation_failed', code(http('POST', '/v1/me/password', $admin, ['current_password' => 'salah', 'new_password' => 'Apa saja yang baru 1'])), 'wrong current password refused');
$change = http('POST', '/v1/me/password', $admin, ['current_password' => 'Sari teh tarik 88', 'new_password' => PW_ADMIN]);
// Other sessions: the one created by the email reset above, and the laptop.
T::eq(2, $change['body']['data']['other_sessions_ended'] ?? null, 'other devices are signed out');
T::eq(200, http('GET', '/v1/me', $admin)['status'], 'this device stays signed in');
T::eq('session_invalid', code(http('GET', '/v1/me', $adminLaptop)), 'the other device must sign in again');

// =============================================================================
T::section('Brute-force protection: account lock');
$s3 = http('POST', '/v1/admin/users', $owner, ['email' => 'lock@vandamik.test', 'full_name' => 'Uji Kunci', 'role' => 'staff']);
http('POST', '/v1/auth/activate', null, ['token' => tokenFromLink($s3['body']['data']['invite_link'] ?? ''), 'password' => 'Kunci aman sekali 5']);
$codes = [];
for ($i = 0; $i < 11; $i++) {
    $codes[] = code(http('POST', '/v1/auth/login', null, ['email' => 'lock@vandamik.test', 'password' => 'tebakan ' . $i]));
}
T::eq('account_locked', end($codes), 'after 10 wrong passwords the account is locked');
T::eq('account_locked', code(http('POST', '/v1/auth/login', null, ['email' => 'lock@vandamik.test', 'password' => 'Kunci aman sekali 5'])), 'even the right password waits until the lock ends');
T::eq(1, (int) scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'auth.account_locked'"), 'lock written to the audit log');
$lockId = userId('lock@vandamik.test');
T::ok((http('GET', "/v1/admin/users/$lockId", $owner)['body']['data']['login']['locked_until'] ?? null) !== null, 'Owner sees the lock');

// =============================================================================
T::section('Invitations: new link and cancel');
$pendingId = userId('pending@vandamik.test');
$oldLink = tokenFromLink($pending['body']['data']['invite_link'] ?? '');
$again = http('POST', "/v1/admin/users/$pendingId/resend-invitation", $owner);
T::eq(200, $again['status'], 'new activation link created');
T::eq('link_invalid', code(http('GET', '/v1/auth/link?purpose=activation&token=' . $oldLink)), 'the previous link stops working');
T::eq('activation', http('GET', '/v1/auth/link?purpose=activation&token=' . tokenFromLink($again['body']['data']['invite_link'] ?? ''))['body']['data']['purpose'] ?? null, 'the new link works');
T::eq(200, http('DELETE', "/v1/admin/users/$pendingId", $owner)['status'], 'pending invitation cancelled');
T::eq(0, (int) scalar('SELECT COUNT(*) FROM auth_tokens WHERE user_id = ?', [$pendingId]), 'its links are removed too');
// an active user can be deleted: the row stays, so old records keep the name
$goneId = userId('lock@vandamik.test');
T::eq(403, http('DELETE', "/v1/admin/users/$goneId", $staffTok = login('staff@vandamik.test', 'Password baru staff 22'))['status'], 'Staff cannot delete users');
http('POST', '/v1/auth/logout', $staffTok);
T::eq(200, http('DELETE', "/v1/admin/users/$goneId", $owner)['status'], 'Owner deletes an active user');
$gone = $pdo->query("SELECT * FROM app_users WHERE id = $goneId")->fetch(PDO::FETCH_ASSOC);
T::ok($gone !== false && $gone['deleted_at'] !== null && $gone['full_name'] === 'Uji Kunci' && $gone['password_hash'] === null && !str_contains($gone['email'], 'lock@'), 'the row is kept as a tombstone with the name, without password and e-mail');
T::eq(404, http('GET', "/v1/admin/users/$goneId", $owner)['status'], 'a deleted user is not found any more');
T::ok(!in_array($goneId, array_column(http('GET', '/v1/admin/users', $owner)['body']['data']['items'] ?? [], 'id'), true), 'a deleted user is not listed');
T::ok(code(http('POST', '/v1/auth/login', null, ['email' => 'lock@vandamik.test', 'password' => 'Kunci aman sekali 5'])) !== null, 'a deleted user cannot sign in');
T::eq(0, (int) scalar('SELECT COUNT(*) FROM auth_sessions WHERE user_id = ? AND revoked_at IS NULL', [$goneId]), 'all sessions of a deleted user are ended');
T::eq(404, http('DELETE', "/v1/admin/users/$goneId", $owner)['status'], 'deleting twice → not found');
$ownerId = userId('owner@vandamik.test');
T::ok(http('DELETE', "/v1/admin/users/$ownerId", $owner)['status'] >= 400, 'the Owner cannot delete their own account');

// =============================================================================
T::section('Outlets (cabang)');
$adminTok = login('admin@vandamik.test', PW_ADMIN);
$list = http('GET', '/v1/admin/outlets', $owner)['body']['data'] ?? [];
T::eq([1], array_column($list['items'] ?? [], 'id'), 'the existing store is the first outlet');
T::eq('owner_only', code(http('POST', '/v1/admin/outlets', $adminTok, ['name' => 'Cabang Baru'])), 'only the Owner adds outlets');
$new = http('POST', '/v1/admin/outlets', $owner, ['name' => 'Cabang Baru', 'timezone' => 'Asia/Jakarta', 'open_time' => '10:00', 'close_time' => '22:00', 'closing_start_time' => '21:50']);
$oid = (int) ($new['body']['data']['id'] ?? 0);
T::ok($new['status'] < 300 && $oid > 1 && $new['body']['data']['day_cutoff'] === '02:00', 'Owner adds an outlet; the business date changes at 02:00 by default', $new['raw']);
T::eq(422, http('POST', '/v1/admin/outlets', $owner, ['name' => 'cabang baru'])['status'], 'the same name is refused');
foreach (['https://maps.app.goo.gl/AbCdEf123' => 'maps_link', 'https://www.google.com/maps/place/Warung/@-8.6,115.1,17z' => 'maps_link', 'Jl. Raya Buduk No. 1, Mengwi, Badung' => 'address'] as $text => $kind) {
    $r = http('PATCH', "/v1/admin/outlets/$oid", $owner, ['location' => $text]);
    T::eq([$text, $kind], [$r['body']['data']['location'] ?? null, $r['body']['data']['location_kind'] ?? null], "location saved as $kind", $r['raw']);
}
T::eq(422, http('PATCH', "/v1/admin/outlets/$oid", $owner, ['location' => 'javascript:alert(1)'])['status'], 'a dangerous link is refused');
T::eq(422, http('PATCH', "/v1/admin/outlets/$oid", $owner, ['location' => 'https://jahat.example.com/maps'])['status'], 'a link that is not Google Maps is refused');
T::eq(422, http('PATCH', "/v1/admin/outlets/$oid", $owner, ['closing_start_time' => '12:00'])['status'], 'closing may not start more than 6 hours early');
T::eq('outlet_not_found', code(http('PATCH', "/v1/admin/outlets/$oid", $adminTok, ['location' => 'x jalan'])), 'an Admin cannot touch an outlet they were not given');
T::eq(200, http('PUT', "/v1/admin/users/$staffId/outlets", $owner, ['outlets' => [$oid]])['status'], 'Owner moves a user to the new outlet');
T::eq([$oid], array_map('intval', $pdo->query("SELECT outlet_id FROM user_outlets WHERE user_id = $staffId")->fetchAll(PDO::FETCH_COLUMN)), 'stored for that outlet only');
T::ok(in_array(http('GET', "/v1/admin/users/$staffId", $adminTok)['status'], [403, 404], true), 'an Admin of outlet 1 cannot open a user of another outlet');
http('PUT', "/v1/admin/users/$staffId/outlets", $owner, ['outlets' => [1]]);
T::eq(200, http('PATCH', '/v1/admin/outlets/1', $owner, ['status' => 'inactive'])['status'], 'an outlet can be closed while another one stays active');
http('PATCH', '/v1/admin/outlets/1', $owner, ['status' => 'active']);
http('PATCH', "/v1/admin/outlets/$oid", $owner, ['status' => 'inactive']);
T::eq('last_outlet', code(http('PATCH', '/v1/admin/outlets/1', $owner, ['status' => 'inactive'])), 'the last active outlet cannot be closed');
http('POST', '/v1/auth/logout', $adminTok);

// =============================================================================
T::section('Sign out everywhere (lost phone)');
$extra = login('staff@vandamik.test', 'Password baru staff 22');
$out = http('POST', "/v1/admin/users/$staffId/sign-out", $owner);
T::eq(2, $out['body']['data']['sessions_ended'] ?? null, 'both Staff devices signed out');
T::eq('session_invalid', code(http('GET', '/v1/me', $extra)), 'session no longer works');

// =============================================================================
T::section('Idle sessions expire');
$idle = login('admin@vandamik.test', PW_ADMIN);
$pdo->prepare('UPDATE auth_sessions SET last_seen_at = UTC_TIMESTAMP() - INTERVAL 8 DAY WHERE token_hash = ?')->execute([hash('sha256', (string) $idle)]);
T::eq('session_expired', code(http('GET', '/v1/me', $idle)), 'unused for 7 days → must sign in again');

// =============================================================================
T::section('Profile photo');
$img = imagecreatetruecolor(320, 320);
imagefill($img, 0, 0, (int) imagecolorallocate($img, 249, 57, 3));
ob_start();
imagejpeg($img, null, 80);
$jpeg = (string) ob_get_clean();
$photo = http('POST', '/v1/me/avatar', $owner, ['image' => 'data:image/jpeg;base64,' . base64_encode($jpeg)]);
$avatarUrl = $photo['body']['data']['user']['avatar_url'] ?? '';
T::eq(1, preg_match('#^/v1/avatars/\d+-[a-f0-9]{16}\.jpg$#', $avatarUrl), 'photo saved', $photo['raw']);
$file = http('GET', $avatarUrl);
T::ok($file['status'] === 200 && ($file['headers']['content-type'] ?? '') === 'image/jpeg' && str_starts_with($file['raw'], "\xFF\xD8"), 'photo served as JPEG');
T::eq(422, http('POST', '/v1/me/avatar', $owner, ['image' => 'data:image/jpeg;base64,' . base64_encode('<script>alert(1)</script>')])['status'], 'non-image refused');
T::eq(404, http('GET', '/v1/avatars/1-0000000000000000.jpg')['status'], 'unknown photo → 404');

// =============================================================================
T::section('Logout');
$bye = http('POST', '/v1/auth/logout', $owner2Device);
T::eq(200, $bye['status'], 'logout answered');
T::ok(str_contains($bye['headers']['set-cookie'] ?? '', 'Max-Age=0'), 'cookie removed');
T::eq('session_invalid', code(http('GET', '/v1/me', $owner2Device)), 'the session cannot be reused');
T::eq(200, http('GET', '/v1/me', $owner)['status'], 'the Owner\'s other device is still signed in');

// =============================================================================
T::section('Audit log');
$logs = http('GET', '/v1/admin/audit-logs?category=auth', $owner);
T::ok(($logs['body']['data']['total'] ?? 0) > 5, 'login history available');
T::eq('not_user_manager', code(http('GET', '/v1/admin/audit-logs', $staff = login('staff@vandamik.test', 'Password baru staff 22'))), 'Staff cannot read the audit log');
T::eq(0, (int) scalar("SELECT COUNT(*) FROM audit_logs WHERE CONCAT_WS(' ', context, user_agent, actor_label, target_label) REGEXP 'vds_|vdl_|argon2|Bearer|kopi susu|teh tarik'"), 'no tokens, links or passwords in the audit log');
T::ok(count(http('GET', "/v1/admin/users/$staffId", $owner)['body']['data']['activity'] ?? []) >= 3, 'user detail shows recent activity');

// =============================================================================
T::section('Modules');
T::eq(201, http('POST', '/v1/admin/modules', $owner, ['key' => 'delivery', 'name' => 'Van Damik Delivery', 'description' => 'Kelola pengantaran.', 'icon' => 'delivery', 'status' => 'coming_soon'])['status'], 'Owner adds a new module');
T::eq('owner_only', code(http('POST', '/v1/admin/modules', $admin, ['key' => 'hack', 'name' => 'Hack', 'icon' => 'app', 'status' => 'coming_soon'])), 'Admin cannot add modules');
T::eq('system_module', code(http('DELETE', '/v1/admin/modules/pos', $owner)), 'built-in modules cannot be deleted');
T::eq(200, http('DELETE', '/v1/admin/modules/delivery', $owner)['status'], 'custom module can be deleted');

// =============================================================================
T::section('Rate limiting (password guessing from one IP)');
$limited = false;
for ($i = 0; $i < 90 && !$limited; $i++) {
    $limited = code(http('POST', '/v1/auth/login', null, ['email' => "tebak$i@contoh.test", 'password' => 'tebak ' . $i])) === 'rate_limited';
}
T::ok($limited, 'many login attempts from one IP are blocked with 429');

T::finish();
