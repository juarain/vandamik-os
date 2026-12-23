<?php

declare(strict_types=1);

/**
 * Unit tests — run with:  php tests/unit.php
 * Needs only PHP 8.1+ with mbstring and json (gd for the photo tests). No database.
 */

putenv('VDOS_ENV_FILE=' . __DIR__ . '/does-not-exist.env');
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/TestCase.php';

use VanDamik\Api\Audit\AuditLogger;
use VanDamik\Api\Auth\Actor;
use VanDamik\Api\Auth\LinkTokens;
use VanDamik\Api\Auth\Passwords;
use VanDamik\Api\Auth\SessionStore;
use VanDamik\Api\Domain\Avatars;
use VanDamik\Api\Domain\Policy;
use VanDamik\Api\Domain\Presenter;
use VanDamik\Api\Domain\Validator;
use VanDamik\Api\Http\ApiException;
use VanDamik\Api\Http\ClientIp;
use VanDamik\Api\Http\Request;
use VanDamik\Api\Security\RateLimiter;
use VanDamik\Api\Support\Env;


$tmp = sys_get_temp_dir() . '/vdos-unit-' . bin2hex(random_bytes(4));
mkdir($tmp, 0777, true);

// ---------------------------------------------------------------------------
T::section('Env loader');
$envFile = $tmp . '/test.env';
file_put_contents($envFile, "\xEF\xBB\xBF# comment\nPLAIN=hello world # trailing comment\nQUOTED=\"a # not comment\"\nSINGLE='lit\\n'\nPEM=\"-----BEGIN PUBLIC KEY-----\nABC\n-----END PUBLIC KEY-----\"\nESCAPED=\"line1\\nline2\"\nexport EXPORTED=yes\nEMPTY=\nBAD KEY=x\n");
Env::load($envFile);
T::eq('hello world', Env::get('PLAIN'), 'unquoted value with inline comment');
T::eq('a # not comment', Env::get('QUOTED'), 'double-quoted keeps #');
T::eq('lit\\n', Env::get('SINGLE'), 'single-quoted is literal');
T::eq("-----BEGIN PUBLIC KEY-----\nABC\n-----END PUBLIC KEY-----", Env::get('PEM'), 'multi-line PEM value');
T::eq("line1\nline2", Env::get('ESCAPED'), 'escaped newline');
T::eq('yes', Env::get('EXPORTED'), 'export prefix');
T::eq(null, Env::get('EMPTY'), 'empty value is null');
T::eq('fallback', Env::get('EMPTY', 'fallback'), 'default for empty value');
T::eq(true, Env::bool('EXPORTED'), 'bool yes');
Env::replace(['LIST' => ' a, b ,,c ']);
T::eq(['a', 'b', 'c'], Env::list('LIST'), 'comma list trimmed');


// ---------------------------------------------------------------------------
T::section('Passwords (hash only, never stored as text)');
$hash = Passwords::hash('kopi-susu-2026');
T::ok(str_starts_with($hash, '$argon2id$') || str_starts_with($hash, '$2y$'), 'hashed with Argon2id (or bcrypt)');
T::ok(Passwords::verify('kopi-susu-2026', $hash), 'correct password verifies');
T::ok(!Passwords::verify('kopi-susu-2027', $hash), 'wrong password refused');
T::ok(!Passwords::verify('apa saja', null), 'account without password never verifies');
T::eq(null, Passwords::problem('roti bakar enak 9', 'budi@usaha.test', 'Budi'), 'normal password accepted');
T::ok(Passwords::problem('pendek', '', '') !== null, 'shorter than 8 characters refused');
T::ok(Passwords::problem('12345678', '', '') !== null, 'very common password refused');
T::ok(Passwords::problem('aaaaaaaaaa', '', '') !== null, 'one repeated character refused');
T::ok(Passwords::problem('budiutama', 'budiutama@usaha.test', '') !== null, 'password equal to the email name refused');
T::ok(Passwords::problem(str_repeat('x1', 37), '', '') !== null, 'longer than 72 bytes refused');
T::ok(Passwords::problem(['x'], '', '') !== null, 'non-text password refused');

// ---------------------------------------------------------------------------
T::section('Session cookie and tokens');
Env::replace(['SESSION_COOKIE_DOMAIN' => 'vandamik.lnyk.my.id', 'SESSION_COOKIE_SECURE' => 'true', 'SESSION_MAX_DAYS' => '30']);
$cookie = SessionStore::cookie('vds_' . str_repeat('A', 43));
T::ok(str_starts_with($cookie, 'vdos_session=vds_'), 'cookie carries the session token');
foreach (['HttpOnly', 'Secure', 'SameSite=Lax', 'Path=/', 'Domain=vandamik.lnyk.my.id', 'Max-Age=2592000'] as $flag) {
    T::ok(str_contains($cookie, $flag), "cookie flag $flag");
}
T::ok(str_contains(SessionStore::cookie(null), 'Max-Age=0'), 'logout cookie removes the session');
Env::replace(['SESSION_COOKIE_DOMAIN' => '', 'SESSION_COOKIE_SECURE' => 'false']);
T::ok(!str_contains(SessionStore::cookie('x'), 'Domain=') && !str_contains(SessionStore::cookie('x'), 'Secure'), 'local testing: host-only cookie without Secure');
T::eq(1, preg_match(SessionStore::TOKEN_PATTERN, 'vds_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=')), 'session token format');
T::eq(0, preg_match(LinkTokens::PATTERN, 'vds_' . str_repeat('A', 43)), 'a session token is not accepted as a one-time link');

$req = new Request('GET', '/v1/me', [], ['cookie' => 'theme=dark; vdos_session=vds_abc%2D; other=1', 'authorization' => 'Bearer vds_' . str_repeat('b', 43)], '');
T::eq('vds_abc-', $req->cookie('vdos_session'), 'cookie header parsed');
T::eq('vds_' . str_repeat('b', 43), $req->bearerToken(), 'Bearer session token parsed');
T::eq(null, (new Request('GET', '/', [], ['authorization' => 'Bearer eyJhbGciOiJSUzI1NiJ9.e30.x'], ''))->bearerToken(), 'old Clerk-style JWT is not accepted');

// ---------------------------------------------------------------------------
T::section('Profile photos');
T::eq('/v1/avatars/12-0123456789abcdef.jpg', Presenter::avatar('/v1/avatars/12-0123456789abcdef.jpg'), 'stored photo path passed to the portal');
T::eq(null, Presenter::avatar('https://evil.example/x.jpg'), 'foreign image URL dropped');
T::eq(null, Presenter::avatar('/v1/avatars/../../.env'), 'path tricks dropped');
if (function_exists('imagecreatetruecolor')) {
    $avatars = new Avatars($tmp . '/avatars');
    $img = imagecreatetruecolor(400, 300);
    imagefill($img, 0, 0, (int) imagecolorallocate($img, 200, 60, 20));
    ob_start();
    imagepng($img);
    $png = (string) ob_get_clean();
    $url = $avatars->store(7, 'data:image/png;base64,' . base64_encode($png));
    T::eq(1, preg_match('#^/v1/avatars/7-[a-f0-9]{16}\.jpg$#', $url), 'photo stored under a random name');
    $stored = (string) $avatars->read(basename($url));
    $info = getimagesizefromstring($stored);
    T::ok($info !== false && $info[0] === 256 && $info[1] === 256 && $info[2] === IMAGETYPE_JPEG, 'photo re-drawn as a 256×256 JPEG');
    T::throws(fn () => $avatars->store(7, 'data:image/png;base64,' . base64_encode('<?php echo 1; ?>')), ApiException::class, 'a script disguised as an image is refused');
    T::throws(fn () => $avatars->store(7, 'data:text/html;base64,PGI+'), ApiException::class, 'non-image data URL refused');
    $avatars->delete($url);
    T::eq(null, $avatars->read(basename($url)), 'old photo deleted');
}

// ---------------------------------------------------------------------------
T::section('Rate limiter');
$limiter = new RateLimiter($tmp . '/ratelimit');
$blockedAt = null;
for ($i = 1; $i <= 6; $i++) {
    if ($limiter->hit('test-bucket', 5, 60) > 0) {
        $blockedAt = $i;
        break;
    }
}
T::eq(6, $blockedAt, '6th request in a 5/minute window is blocked');
T::ok($limiter->exceeded('test-bucket', 5, 60) > 0, 'exceeded() reports the block without counting');
T::eq(0, $limiter->hit('other-bucket', 5, 60), 'buckets are independent');
T::eq(0, (new RateLimiter($tmp . '/ratelimit', false))->hit('test-bucket', 5, 60), 'disabled limiter always allows');

// ---------------------------------------------------------------------------
T::section('Client IP (Cloudflare)');
T::eq('203.0.113.9', ClientIp::resolve(['REMOTE_ADDR' => '172.70.1.1', 'HTTP_CF_CONNECTING_IP' => '203.0.113.9'], true), 'trusts CF-Connecting-IP from Cloudflare');
T::eq('198.51.100.7', ClientIp::resolve(['REMOTE_ADDR' => '198.51.100.7', 'HTTP_CF_CONNECTING_IP' => '203.0.113.9'], true), 'ignores spoofed CF header from non-Cloudflare IP');
T::eq('172.70.1.1', ClientIp::resolve(['REMOTE_ADDR' => '172.70.1.1', 'HTTP_CF_CONNECTING_IP' => '203.0.113.9'], false), 'ignores CF header when disabled');
T::ok(ClientIp::inRanges('2606:4700::1111', ['2606:4700::/32']), 'IPv6 range match');
$sec = str_repeat('a1B2_c3D4-', 3);
T::eq('203.0.113.50', ClientIp::resolve(['REMOTE_ADDR' => '76.76.21.9', 'REQUEST_URI' => '/_vp/' . $sec . '/v1/me', 'HTTP_X_FORWARDED_FOR' => '203.0.113.50, 10.0.0.1'], false, $sec), 'trusts X-Forwarded-For through the Vercel proxy path with the right secret');
T::eq('76.76.21.9', ClientIp::resolve(['REMOTE_ADDR' => '76.76.21.9', 'REQUEST_URI' => '/_vp/' . strrev($sec) . '/v1/me', 'HTTP_X_FORWARDED_FOR' => '203.0.113.50'], false, $sec), 'wrong proxy secret → X-Forwarded-For ignored');
T::eq('76.76.21.9', ClientIp::resolve(['REMOTE_ADDR' => '76.76.21.9', 'REQUEST_URI' => '/v1/me', 'HTTP_X_FORWARDED_FOR' => '203.0.113.50'], false, $sec), 'direct request → X-Forwarded-For ignored');
T::eq('76.76.21.9', ClientIp::resolve(['REMOTE_ADDR' => '76.76.21.9', 'REQUEST_URI' => '/_vp/short/v1/me', 'HTTP_X_FORWARDED_FOR' => '203.0.113.50'], false, 'short'), 'secret shorter than 24 chars is never trusted');
putenv('PROXY_SECRET=' . $sec);
$savedServer = $_SERVER;
$_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/_vp/' . $sec . '/v1/me/modules?x=1', 'SCRIPT_NAME' => '/index.php', 'REMOTE_ADDR' => '76.76.21.9'];
T::eq('/v1/me/modules', Request::fromGlobals()->path, 'proxy prefix is removed from the API path when the secret matches');
$_SERVER['REQUEST_URI'] = '/_vp/' . strrev($sec) . '/v1/me/modules';
T::eq('/_vp/' . strrev($sec) . '/v1/me/modules', Request::fromGlobals()->path, 'wrong secret keeps the prefix (→ 404)');
$_SERVER = $savedServer;
putenv('PROXY_SECRET');

// ---------------------------------------------------------------------------
T::section('Router');
$router = new VanDamik\Api\Http\Router();
$router->add('PUT', '/v1/admin/users/{id:[1-9][0-9]{0,9}}/role', static fn (): string => 'role');
$router->add('GET', '/v1/me/modules/{key:[a-z][a-z0-9_]{1,31}}/launch', static fn (): string => 'launch');
$match = $router->match('PUT', '/v1/admin/users/42/role');
T::eq('42', $match['params']['id'] ?? null, 'parameter patterns may contain {n,m} quantifiers');
T::eq('stock_input', $router->match('GET', '/v1/me/modules/stock_input/launch')['params']['key'] ?? null, 'module key parameter');
T::throws(fn () => $router->match('PUT', '/v1/admin/users/0/role'), ApiException::class, 'id 0 does not match', static fn (ApiException $e): bool => $e->status === 404);
T::throws(fn () => $router->match('GET', '/v1/me/modules/POS/launch'), ApiException::class, 'uppercase module key does not match');
T::throws(fn () => $router->match('POST', '/v1/admin/users/42/role'), ApiException::class, 'wrong method → 405', static fn (ApiException $e): bool => $e->status === 405);

// ---------------------------------------------------------------------------
T::section('Validation');
$v = new Validator(['email' => ' Budi@Example.COM ', 'name' => "  Budi   Santoso ", 'bad' => "x\x07y", 'url' => 'https://pos.vandamik.com/app', 'http' => 'http://pos.vandamik.com', 'local' => 'http://localhost:3001', 'other' => 'https://evil.example', 'cred' => 'https://user:pass@pos.vandamik.com']);
T::eq('budi@example.com', $v->email('email'), 'email trimmed and lower-cased');
T::eq('Budi Santoso', $v->text('name', 'Nama', 2, 120), 'whitespace normalised');
T::eq(null, $v->text('bad', 'Nama', 1, 10), 'control characters rejected');
T::eq('https://pos.vandamik.com/app', $v->url('url', 'URL', false, ['vandamik.com']), 'https URL on allowed domain accepted');
T::eq(null, $v->url('http', 'URL', false, []), 'plain http rejected in production');
T::eq('http://localhost:3001', $v->url('local', 'URL', true, []), 'http://localhost allowed in development');
T::eq(null, $v->url('other', 'URL', false, ['vandamik.com']), 'URL outside allowed domains rejected');
T::eq(null, $v->url('cred', 'URL', false, []), 'URL with embedded credentials rejected');
T::throws(fn () => $v->validate(), ApiException::class, 'validation errors become HTTP 422', static fn (ApiException $e): bool => $e->status === 422 && isset($e->details['fields']['bad']));

$list = new Validator(['modules' => ['pos', 'pos', 'stock_input'], 'bad' => ['POS'], 'notlist' => ['a' => 'pos']]);
T::eq(['pos', 'stock_input'], $list->keyList('modules', 'Aplikasi'), 'module list de-duplicated');
T::eq(null, $list->keyList('bad', 'Aplikasi'), 'invalid module key rejected');
T::eq(null, $list->keyList('notlist', 'Aplikasi'), 'object instead of list rejected');

// ---------------------------------------------------------------------------
T::section('Audit log scrubbing');
$scrubbed = AuditLogger::scrub(['role' => 'staff', 'password' => 'x', 'session_token' => 'y', 'nested' => ['Authorization' => 'Bearer z', 'module' => 'pos'], 'apiKey' => 'k', 'ticket' => 't']);
T::eq(['role' => 'staff', 'nested' => ['module' => 'pos']], $scrubbed, 'passwords, tokens, keys and tickets are removed');

// ---------------------------------------------------------------------------
T::section('Authorization rules');
$actor = static fn (string $role, int $level, array $modules = [], int $id = 1): Actor => new Actor(
    $id, $role . '@x.test', ucfirst($role), $role, ucfirst($role), $level,
    $role === 'owner', $role !== 'staff', $role === 'owner', $role === 'owner', $modules
);
$owner = $actor('owner', 100, [], 1);
$admin = $actor('admin', 50, ['pos', 'cashflow'], 2);
$staff = $actor('staff', 10, ['pos'], 3);
$row = static fn (int $id, string $role, int $level): array => ['id' => $id, 'role_key' => $role, 'role_level' => $level];
$roleRow = static fn (string $key, int $level): array => ['role_key' => $key, 'hierarchy_level' => $level];

T::ok(Policy::canManageUser($owner, $row(9, 'owner', 100)), 'Owner can manage another Owner');
T::ok(!Policy::canManageUser($owner, $row(1, 'owner', 100)), 'nobody manages their own account');
T::ok(Policy::canManageUser($admin, $row(9, 'staff', 10)), 'Admin can manage Staff');
T::ok(!Policy::canManageUser($admin, $row(9, 'admin', 50)), 'Admin cannot manage another Admin');
T::ok(!Policy::canManageUser($admin, $row(9, 'owner', 100)), 'Admin cannot manage the Owner');
T::ok(!Policy::canManageUser($staff, $row(9, 'staff', 10)), 'Staff cannot manage anyone');
T::ok(Policy::canAssignRole($owner, $roleRow('owner', 100)), 'Owner may appoint another Owner');
T::ok(!Policy::canAssignRole($admin, $roleRow('owner', 100)), 'Admin cannot create an Owner');
T::ok(!Policy::canAssignRole($admin, $roleRow('admin', 50)), 'Admin cannot create an Admin');
T::ok(Policy::canAssignRole($admin, $roleRow('staff', 10)), 'Admin can create Staff');
T::ok(Policy::canGrantModule($owner, 'absence'), 'Owner can grant any app');
T::ok(Policy::canGrantModule($admin, 'pos'), 'Admin can grant an app they have');
T::ok(!Policy::canGrantModule($admin, 'purchase'), 'Admin cannot grant an app they do not have');
T::ok(!Policy::canGrantModule($staff, 'pos'), 'Staff cannot grant apps');
T::ok($owner->hasModule('absence') && !$staff->hasModule('cashflow'), 'Owner opens everything; Staff only what was granted');
T::ok(!Policy::canManageModules($admin) && Policy::canManageModules($owner), 'module settings: Owner yes, Admin only when allowed');
T::ok(!Policy::canManageRoles($admin) && Policy::canManageRoles($owner), 'only the Owner manages roles');

// ---------------------------------------------------------------------------
array_map('unlink', array_merge(glob($tmp . '/*/*') ?: [], glob($tmp . '/*.*') ?: []));
T::finish();
