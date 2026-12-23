<?php

declare(strict_types=1);

namespace VanDamik\Api\Http;

use VanDamik\Api\Auth\Actor;

final class Request
{
    public const MAX_BODY_BYTES = 65536;

    /** Resolved by App (respects trusted proxies). */
    public string $clientIp;

    /** Set after authentication on protected routes. */
    public ?Actor $actor = null;

    /** @var array<string, string> Extra response headers set by handlers (e.g. Set-Cookie). */
    public array $responseHeaders = [];

    /** @var array<string, mixed>|null */
    private ?array $json = null;

    /**
     * @param array<string, mixed>  $query
     * @param array<string, string> $headers lower-cased names
     * @param array<string, mixed>  $server
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        private readonly array $query,
        private readonly array $headers,
        private readonly string $rawBody,
        public readonly array $server = [],
    ) {
        $this->clientIp = (string) ($server['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public static function fromGlobals(): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : '/';

        // Strip the folder the API lives in (e.g. public_html/api → "/api").
        // Only a real PHP script name tells the folder (PHP's built-in server reports the asked path for "x.jpg").
        $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '/');
        $scriptDir = str_ends_with($script, '.php') ? rtrim(str_replace('\\', '/', dirname($script)), '/.') : '';
        if ($scriptDir !== '' && str_starts_with($path, $scriptDir . '/')) {
            $path = substr($path, strlen($scriptDir));
        }
        if (str_starts_with($path, '/index.php')) {
            $path = substr($path, strlen('/index.php'));
        }
        $path = '/' . trim($path, '/');
        // Requests forwarded by the Vercel frontend arrive as /_vp/<PROXY_SECRET>/v1/... — drop the
        // prefix only when the secret matches; anything else keeps it and ends in 404.
        if (str_starts_with($path, '/_vp/') && ClientIp::viaFrontendProxy($_SERVER, \VanDamik\Api\Support\Env::get('PROXY_SECRET'))) {
            $path = '/' . trim((string) preg_replace('#^/_vp/[A-Za-z0-9_-]+#', '', $path), '/');
        }

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (is_string($key) && str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = (string) $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        }
        // Some Apache/CGI setups hide the Authorization header; look in the usual fallbacks.
        if (!isset($headers['authorization'])) {
            $auth = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
            if ($auth === null && function_exists('getallheaders')) {
                foreach ((array) getallheaders() as $name => $value) {
                    if (strcasecmp((string) $name, 'Authorization') === 0) {
                        $auth = $value;
                    }
                }
            }
            if (is_string($auth) && $auth !== '') {
                $headers['authorization'] = $auth;
            }
        }

        $body = '';
        if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $body = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY_BYTES + 1);
        }

        return new self($method, $path, $_GET, $headers, $body, $_SERVER);
    }

    public function header(string $name): ?string
    {
        $value = $this->headers[strtolower($name)] ?? null;

        return ($value === null || $value === '') ? null : $value;
    }

    public function query(string $key): ?string
    {
        $value = $this->query[$key] ?? null;
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    public function rawBody(): string
    {
        return $this->rawBody;
    }

    /** @return array<string, mixed> */
    public function json(): array
    {
        if ($this->json !== null) {
            return $this->json;
        }
        if (strlen($this->rawBody) > self::MAX_BODY_BYTES) {
            throw new ApiException(413, 'payload_too_large', 'Data yang dikirim terlalu besar.');
        }
        if (trim($this->rawBody) === '') {
            return $this->json = [];
        }
        $contentType = strtolower($this->header('content-type') ?? '');
        if (!str_starts_with($contentType, 'application/json')) {
            throw new ApiException(415, 'unsupported_media_type', 'Format data harus JSON.');
        }
        try {
            $data = json_decode($this->rawBody, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ApiException::badRequest('Format data tidak valid.', 'invalid_json');
        }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw ApiException::badRequest('Format data tidak valid.', 'invalid_json');
        }

        return $this->json = $data;
    }

    /** Session token sent by POS / Inventory on behalf of the visitor ("Bearer vds_..."). */
    public function bearerToken(): ?string
    {
        $header = $this->header('authorization');
        if ($header === null || preg_match('/^Bearer\s+(vds_[A-Za-z0-9_-]{43})$/', trim($header), $m) !== 1) {
            return null;
        }

        return $m[1];
    }

    public function cookie(string $name): ?string
    {
        foreach (explode(';', $this->header('cookie') ?? '') as $pair) {
            $parts = explode('=', trim($pair), 2);
            if (count($parts) === 2 && $parts[0] === $name) {
                return urldecode($parts[1]);
            }
        }

        return null;
    }

    public function isWrite(): bool
    {
        return in_array($this->method, ['POST', 'PUT', 'PATCH', 'DELETE'], true);
    }
}
