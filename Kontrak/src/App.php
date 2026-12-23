<?php

declare(strict_types=1);

namespace VanDamik\Kontrak;

use VanDamik\Kontrak\Auth\Authenticator;
use VanDamik\Kontrak\Auth\PortalAccess;
use VanDamik\Kontrak\Core\ApiException;
use VanDamik\Kontrak\Core\Audit;
use VanDamik\Kontrak\Core\ClientIp;
use VanDamik\Kontrak\Core\Crypto;
use VanDamik\Kontrak\Core\Db;
use VanDamik\Kontrak\Core\Env;
use VanDamik\Kontrak\Core\Outlet;
use VanDamik\Kontrak\Core\RateLimiter;
use VanDamik\Kontrak\Core\Request;
use VanDamik\Kontrak\Core\Response;
use VanDamik\Kontrak\Core\Router;
use VanDamik\Kontrak\Core\Schema;
use VanDamik\Kontrak\Core\Support;
use VanDamik\Kontrak\Domain\Activity;
use VanDamik\Kontrak\Domain\Candidate;
use VanDamik\Kontrak\Domain\Contracts;
use VanDamik\Kontrak\Domain\Document;
use VanDamik\Kontrak\Domain\Files;
use VanDamik\Kontrak\Domain\Flow;
use VanDamik\Kontrak\Domain\Links;
use VanDamik\Kontrak\Domain\Outlets;
use VanDamik\Kontrak\Domain\PortalOutlets;
use VanDamik\Kontrak\Domain\Settings;
use VanDamik\Kontrak\Domain\Templates;

/**
 * Wires configuration, services and routes for VAN DAMIK KONTRAK (everything under /api).
 *   /api/…         Owner and Admin, signed in through the Portal
 *   /api/public/…  one candidate, with the session that belongs to their own link
 */
final class App
{
    public const NAME = 'Van Damik Kontrak';
    private const ID = '{id:[1-9][0-9]{0,11}}';
    private const COOKIE = 'vdct_link';

    private readonly Router $router;
    private readonly Db $db;
    private readonly string $storage;
    private ?RateLimiter $limiter = null;

    public function __construct(?Db $db = null)
    {
        $this->storage = rtrim(Env::get('STORAGE_PATH', CT_ROOT . '/storage') ?? '', '/\\');
        $this->db = $db ?? self::database();
        $this->router = new Router();
        $this->routes();
    }

    public static function database(): Db
    {
        return new Db([
            'host' => Env::get('DB_HOST', 'localhost') ?? 'localhost',
            'port' => Env::int('DB_PORT', 3306),
            'database' => Env::get('DB_DATABASE', '') ?? '',
            'username' => Env::get('DB_USERNAME', '') ?? '',
            'password' => Env::get('DB_PASSWORD', '') ?? '',
            'ssl' => Env::bool('DB_SSL'),
            'ssl_ca' => Env::get('DB_SSL_CA'),
        ]);
    }

    public function run(): void
    {
        $this->handle(Request::fromGlobals())->send();
    }

    public function handle(Request $request): Response
    {
        $requestId = bin2hex(random_bytes(8));
        $headers = ['X-Request-Id' => $requestId, 'X-Robots-Tag' => 'noindex'];
        try {
            $request->clientIp = ClientIp::resolve($request->server, Env::bool('TRUST_CLOUDFLARE', false), Env::get('PROXY_SECRET'));
            $route = $this->router->match($request->method, $request->path);
            Schema::ensure($this->db, $this->storage, Env::get('DB_DATABASE', '') ?? '');
            $this->limit('ip:' . $request->clientIp, Env::int('RATE_LIMIT_IP_PER_MINUTE', 600));
            if ($route['options']['auth']) {
                $request->actor = (new Authenticator($this->portal(), $this->settings()->values()))->authenticate($request);
                $request->actor->require('contracts.manage', 'Aplikasi Kontrak khusus untuk Owner dan Admin.');
                Outlet::resolve($this->db, $request->actor->userId, $request->actor->roleKey, null);
                if ($request->isWrite()) {
                    $this->limit('write:' . $request->actor->userId, Env::int('RATE_LIMIT_WRITE_PER_MINUTE', 120));
                }
            } else {
                Outlet::boot($this->db);
                if ($request->isWrite()) {
                    Authenticator::requireSameOrigin($request);
                    $this->limit('public:' . $request->clientIp, Env::int('RATE_LIMIT_PUBLIC_PER_MINUTE', 40));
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

        $r->add('GET', '/', static fn (): array => ['service' => 'van-damik-kontrak', 'health' => '/api/health'], $public);
        $r->add('GET', '/health', fn (): array => $this->health(), $public);
        $r->add('GET', '/config', fn (Request $q): array => $this->config($q), $public);
        $r->add('GET', '/me', static fn (Request $q): array => ['user' => $q->actor->toArray(), 'outlet' => Outlet::toArray(), 'statuses' => Flow::LABELS, 'types' => Templates::TYPES,
            'variables' => array_map(static fn (string $k, array $v): array => ['key' => $k, 'label' => $v[0], 'group' => $v[1]], array_keys(Document::VARIABLES), Document::VARIABLES)]);

        $r->add('GET', '/dashboard', fn (Request $q): array => $this->contracts($q)->dashboard());
        $r->add('GET', '/contracts', function (Request $q): array {
            [$limit, $offset, $page] = Support::page($q, 20);

            return $this->contracts($q)->list(['search' => $q->query('search'), 'outlet_id' => $q->queryInt('outlet_id', 0), 'status' => $q->query('status'), 'from' => $this->date($q, 'from'), 'to' => $this->date($q, 'to')], $limit, $offset, $page);
        });
        $r->add('POST', '/contracts', fn (Request $q): array => $this->contracts($q)->save($q->json()), ['created' => true]);
        $r->add('GET', "/contracts/$id", fn (Request $q, array $p): array => $this->contracts($q)->get($p['id']));
        $r->add('PUT', "/contracts/$id", fn (Request $q, array $p): array => $this->contracts($q)->save($q->json(), $p['id']));
        $r->add('GET', "/contracts/$id/preview", fn (Request $q, array $p): array => $this->contracts($q)->preview($p['id']));
        // Read-only preview of a template or draft in its own tab ("Lihat Preview"); nothing is stored.
        $r->add('POST', '/preview', fn (Request $q): array => $this->contracts($q)->previewText($q->json()));
        $r->add('POST', '/preview/pdf', fn (Request $q): Response => $this->contracts($q)->previewPdf($q->json()));
        $r->add('GET', "/contracts/$id/pdf", fn (Request $q, array $p): Response => $this->contracts($q)->pdf($p['id']));
        $r->add('GET', "/contracts/$id/identity", fn (Request $q, array $p): Response => $this->contracts($q)->identityPhoto($p['id']));
        $r->add('POST', "/contracts/$id/identity-number", fn (Request $q, array $p): array => $this->contracts($q)->identityNumber($p['id']));
        $r->add('GET', "/contracts/$id/history", function (Request $q, array $p): array {
            $this->contracts($q)->get($p['id']);

            return Activity::list($this->db, $q->actor, ['contract_id' => $p['id']], 200, 0, 1);
        });
        foreach (['issue' => 'issue', 'renew-link' => 'renewLink', 'disable-link' => 'disableLink', 'link-copied' => 'linkCopied', 'withdraw' => 'withdraw', 'approve-data' => 'approveData', 'revise' => 'revise', 'purge' => 'purge'] as $path => $method) {
            $r->add('POST', "/contracts/$id/$path", fn (Request $q, array $p): array => $this->contracts($q)->$method($p['id']));
        }
        $r->add('POST', "/contracts/$id/cancel", fn (Request $q, array $p): array => $this->contracts($q)->cancel($p['id'], $q->json()));
        $r->add('POST', "/contracts/$id/ask-correction", fn (Request $q, array $p): array => $this->contracts($q)->askCorrection($p['id'], $q->json()));

        $r->add('GET', '/outlets', fn (Request $q): array => $this->outlets($q)->list());
        $r->add('POST', '/outlets', fn (Request $q): array => $this->outlets($q)->create($q->json(), Authenticator::token($q)[0], $q->clientIp), ['created' => true]);
        $r->add('GET', "/outlets/$id", fn (Request $q, array $p): array => $this->outlets($q)->get($p['id']));
        $r->add('PUT', "/outlets/$id", fn (Request $q, array $p): array => $this->outlets($q)->save($p['id'], $q->json()));
        $r->add('PATCH', "/outlets/$id", fn (Request $q, array $p): array => $this->outlets($q)->update($p['id'], $q->json(), Authenticator::token($q)[0], $q->clientIp));

        $r->add('GET', '/templates', fn (Request $q): array => $this->templates($q)->list());
        $r->add('POST', '/templates', fn (Request $q): array => $this->templates($q)->save($q->json()), ['created' => true]);
        $r->add('GET', "/templates/$id", fn (Request $q, array $p): array => $this->templates($q)->get($p['id']));
        $r->add('PUT', "/templates/$id", fn (Request $q, array $p): array => $this->templates($q)->save($q->json(), $p['id']));
        $r->add('PUT', "/templates/$id/active", fn (Request $q, array $p): array => $this->templates($q)->setActive($p['id'], ($q->json()['active'] ?? false) === true));
        $r->add('GET', "/templates/$id/versions/{version:[1-9][0-9]{0,6}}", fn (Request $q, array $p): array => $this->templates($q)->version($p['id'], $p['version']));

        $r->add('GET', '/settings', fn (Request $q): array => $this->settings($q)->show());
        $r->add('PUT', '/settings/company', fn (Request $q): array => $this->settings($q)->saveCompany($q->json()));
        $r->add('PUT', '/settings/rules', fn (Request $q): array => $this->settings($q)->saveRules($q->json()));
        $r->add('GET', '/settings/logo', fn (Request $q): Response => $this->settings($q)->logo());
        $r->add('POST', '/settings/logo', fn (Request $q): array => $this->settings($q)->saveLogo($q->file('file')));
        $r->add('DELETE', '/settings/logo', fn (Request $q): array => $this->settings($q)->removeLogo());
        $r->add('POST', '/signatures', fn (Request $q): array => $this->settings($q)->addSignature($q->file('file')));
        $r->add('GET', "/signatures/$id", fn (Request $q, array $p): Response => $this->settings($q)->signatureImage($p['id']));
        $r->add('PUT', "/signatures/$id/default", fn (Request $q, array $p): array => $this->settings($q)->chooseSignature($p['id']));

        $r->add('GET', '/activity', function (Request $q): array {
            [$limit, $offset, $page] = Support::page($q, 40);

            return Activity::list($this->db, $q->actor, ['group' => $q->query('group'), 'from' => $this->date($q, 'from'), 'to' => $this->date($q, 'to')], $limit, $offset, $page);
        });

        // ----- the candidate
        $r->add('POST', '/public/open', fn (Request $q): Response => $this->openLink($q), $public);
        $r->add('GET', '/public/state', fn (Request $q): array => $this->candidate($q)->state(), $public);
        $r->add('POST', '/public/check', fn (Request $q): array => $this->candidate($q)->check($q->json()), $public);
        $r->add('PUT', '/public/data', fn (Request $q): array => $this->candidate($q)->submit($q->json()), $public);
        $r->add('POST', '/public/reopen', fn (Request $q): array => $this->candidate($q)->reopen(), $public);
        $r->add('POST', '/public/photo', fn (Request $q): array => $this->candidate($q)->photo($q->file('file')), $public);
        $r->add('GET', '/public/photo', fn (Request $q): Response => $this->candidate($q)->photoFile(), $public);
        $r->add('GET', '/public/logo', fn (Request $q): Response => $this->candidate($q)->logo(), $public);
        $r->add('POST', '/public/document', fn (Request $q): array => $this->candidate($q)->document(), $public);
        $r->add('POST', '/public/sign', fn (Request $q): array => $this->candidate($q)->sign($q->json()), $public);
        $r->add('GET', '/public/pdf', fn (Request $q): Response => $this->candidate($q)->finalPdf(), $public);
    }

    // ----- candidate link

    private function openLink(Request $q): Response
    {
        $d = $q->json();
        $slug = is_string($d['slug'] ?? null) ? $d['slug'] : '';
        // Guessing is hopeless (60 random bits), and this keeps it from being tried at all.
        $this->limit('open-ip:' . $q->clientIp, 20, 600);
        $this->limit('open-slug:' . $slug, 60, 3600);
        $opened = $this->links()->open($slug, is_string($d['key'] ?? null) ? $d['key'] : '');
        $c = $this->db->one('SELECT * FROM ct_contracts WHERE id = ?', [$opened['contract_id']]);
        Audit::candidate($this->db, (string) $c['candidate_name'], $q->clientIp, (string) $q->header('user-agent'))->contract('link.opened', $c);
        $secure = Env::get('APP_ENV', 'production') === 'local' ? '' : '; Secure';
        $candidate = new Candidate($this->db, $this->files(), $this->settings(), $opened['contract_id'], (int) $opened['link']['id'], $q->clientIp, (string) $q->header('user-agent'));

        return Response::ok($candidate->state())->withHeaders(['Set-Cookie' => self::COOKIE . '=' . $opened['token'] . '; Path=/api/public; HttpOnly; SameSite=Strict; Max-Age=43200' . $secure]);
    }

    private function candidate(Request $q): Candidate
    {
        $s = $this->links()->session($q->cookie(self::COOKIE));

        return new Candidate($this->db, $this->files(), $this->settings(), $s['contract_id'], $s['link_id'], $q->clientIp, (string) $q->header('user-agent'));
    }

    // ----- services

    private function portal(): PortalAccess
    {
        return new PortalAccess(
            Env::get('PORTAL_API_URL', '') ?? '',
            Env::get('PORTAL_MODULE_KEY', 'contract') ?? 'contract',
            $this->storage . '/cache/access',
            Env::int('PORTAL_ACCESS_CACHE_SECONDS', 15),
            Env::get('CA_BUNDLE_PATH'),
        );
    }

    private function audit(Request $q): Audit
    {
        return Audit::user($this->db, $q->actor, $q->clientIp, (string) $q->header('user-agent'));
    }

    private function files(): Files
    {
        return new Files($this->db, $this->storage . '/uploads/kontrak');
    }

    private function links(): Links
    {
        return new Links($this->db, Env::get('PUBLIC_URL', '') ?? '');
    }

    private function settings(?Request $q = null): Settings
    {
        return new Settings($this->db, $this->files(), $q?->actor, $q !== null ? $this->audit($q) : null);
    }

    private function outlets(Request $q): Outlets
    {
        return new Outlets($this->db, $q->actor, $this->audit($q), new PortalOutlets(Env::get('PORTAL_API_URL', '') ?? '', Env::get('CA_BUNDLE_PATH')));
    }

    private function templates(Request $q): Templates
    {
        return new Templates($this->db, $q->actor, $this->audit($q));
    }

    private function contracts(Request $q): Contracts
    {
        return new Contracts($this->db, $q->actor, $this->audit($q), $this->files(), $this->settings($q), $this->outlets($q), $this->links());
    }

    private function date(Request $q, string $key): ?string
    {
        $v = $q->query($key);

        return $v !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)) ? $v : null;
    }

    private function limit(string $bucket, int $max, int $seconds = 60): void
    {
        $this->limiter ??= new RateLimiter($this->storage . '/ratelimit', Env::bool('RATE_LIMIT_ENABLED', true));
        $retry = $this->limiter->hit($bucket, $max, $seconds);
        if ($retry > 0) {
            throw ApiException::tooManyRequests($retry);
        }
    }

    private function config(Request $q): array
    {
        return [
            'app' => 'kontrak',
            'name' => self::NAME,
            'module_key' => Env::get('PORTAL_MODULE_KEY', 'contract'),
            'portal_url' => rtrim(Env::get('PORTAL_URL', '') ?? '', '/'),
            'timezone' => Env::get('APP_TIMEZONE', 'Asia/Makassar'),
            'server_time' => Support::nowUtc(),
            'dev_auth' => Authenticator::devAuthEnabled($q->server),
        ];
    }

    private function health(): array
    {
        $database = 'not_configured';
        $schema = 'unknown';
        $templates = null;
        if ($this->db->isConfigured()) {
            try {
                $this->db->scalar('SELECT 1');
                $database = 'ok';
                $schema = $this->db->scalar('SELECT COUNT(*) FROM ct_migrations WHERE version = ?', [Schema::VERSION]) ? 'ok' : 'missing';
            } catch (\PDOException $e) {
                $database = str_contains($e->getMessage(), 'ct_migrations') ? 'ok' : 'error';
                $schema = 'missing';
            }
            if ($schema === 'ok') {
                $templates = (int) $this->db->scalar('SELECT COUNT(*) FROM ct_templates WHERE is_active = 1');
            }
        }
        $uploads = $this->storage . '/uploads/kontrak';
        if (!is_dir($uploads)) {
            @mkdir($uploads, 0700, true);
        }
        $storageOk = is_writable($this->storage . '/cache') && is_writable($this->storage . '/logs') && is_writable($uploads);
        $ready = ['pdo_mysql' => extension_loaded('pdo_mysql'), 'curl' => extension_loaded('curl'), 'gd' => extension_loaded('gd'), 'openssl' => extension_loaded('openssl')];
        $ok = ($templates ?? 0) > 0 && $database === 'ok' && $schema === 'ok' && $storageOk && Crypto::ready() && Env::get('PORTAL_API_URL') !== null && Env::get('PUBLIC_URL') !== null && !in_array(false, $ready, true);

        return [
            'status' => $ok ? 'ok' : 'degraded',
            'database' => $database,
            'schema' => $schema,
            'schema_version' => Schema::VERSION,
            'templates' => $templates,
            'portal_api' => Env::get('PORTAL_API_URL') !== null ? 'configured' : 'missing',
            'public_url' => Env::get('PUBLIC_URL') !== null ? 'configured' : 'missing',
            'encryption' => Crypto::ready() ? 'ok' : 'missing',
            'storage' => $storageOk ? 'ok' : 'not_writable',
            'upload_max' => ini_get('upload_max_filesize'),
            'extensions' => $ready,
            'last_backup' => is_file($this->storage . '/cache/last-backup') ? trim((string) file_get_contents($this->storage . '/cache/last-backup')) : null,
            'dev_auth_warning' => Env::bool('DEV_AUTH') && Env::get('APP_ENV') === 'local' ? 'DEV_AUTH aktif — hanya untuk komputer developer.' : null,
        ];
    }

    private function logError(string $requestId, Request $request, \Throwable $e): void
    {
        // Never the request body: it can hold personal data.
        $line = sprintf("[%s] %s %s %s — %s: %s (%s:%d)\n", gmdate('Y-m-d H:i:s'), $requestId, $request->method, $request->path, $e::class, $e->getMessage(), basename($e->getFile()), $e->getLine());
        $dir = $this->storage . '/logs';
        if (is_dir($dir) || @mkdir($dir, 0750, true)) {
            @file_put_contents($dir . '/app-' . gmdate('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX);
        }
        error_log('VanDamik Kontrak ' . trim($line));
    }
}
