<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Core;

use VanDamik\StockInput\Auth\Actor;

final class Request
{
    /** JSON bodies (a purchase with many lines) stay far below this. */
    public const MAX_BODY_BYTES = 262144;

    /** Resolved by App (respects trusted proxies). */
    public string $clientIp;

    /** Set after authentication on protected routes. */
    public ?Actor $actor = null;

    /** @var array<string, mixed>|null */
    private ?array $json = null;

    /**
     * @param array<string, mixed>  $query
     * @param array<string, string> $headers lower-cased names
     * @param array<string, mixed>  $server
     * @param array<string, mixed>  $files   $_FILES (multipart uploads)
     * @param array<string, mixed>  $form    $_POST (multipart fields)
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        private readonly array $query,
        private readonly array $headers,
        private readonly string $rawBody,
        public readonly array $server = [],
        private readonly array $files = [],
        private readonly array $form = [],
    ) {
        $this->clientIp = (string) ($server['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public static function fromGlobals(): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : '/';

        // Everything below /api is ours; strip any folder the app lives in (e.g. /inventory/api/...).
        $apiPos = strpos($path, '/api/');
        if ($apiPos !== false) {
            $path = substr($path, $apiPos + 4);
        } elseif (str_ends_with($path, '/api')) {
            $path = '/';
        }
        $path = '/' . trim($path, '/');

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
        $isMultipart = str_starts_with(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'multipart/form-data');
        if (!$isMultipart && in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $body = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY_BYTES + 1);
        }

        return new self($method, $path, $_GET, $headers, $body, $_SERVER, $isMultipart ? $_FILES : [], $isMultipart ? $_POST : []);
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

    public function queryInt(string $key, int $default, int $min = 0, int $max = PHP_INT_MAX): int
    {
        $value = $this->query($key);
        if ($value === null || preg_match('/^-?\d{1,9}$/', $value) !== 1) {
            return $default;
        }

        return max($min, min($max, (int) $value));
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
        if ($this->form !== []) {
            return $this->json = $this->form;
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
            $data = json_decode($this->rawBody, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ApiException::badRequest('Format data tidak valid.', 'invalid_json');
        }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw ApiException::badRequest('Format data tidak valid.', 'invalid_json');
        }

        return $this->json = $data;
    }

    /** @return array{name: string, type: string, tmp_name: string, error: int, size: int}|null */
    public function file(string $field): ?array
    {
        $file = $this->files[$field] ?? null;
        if (!is_array($file) || !isset($file['tmp_name']) || is_array($file['tmp_name'])) {
            return null;
        }
        if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }

        return [
            'name' => (string) ($file['name'] ?? ''),
            'type' => (string) ($file['type'] ?? ''),
            'tmp_name' => (string) $file['tmp_name'],
            'error' => (int) ($file['error'] ?? 0),
            'size' => (int) ($file['size'] ?? 0),
        ];
    }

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
