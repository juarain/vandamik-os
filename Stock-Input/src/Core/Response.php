<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Core;

/**
 * JSON envelope used by every endpoint:
 *   success → {"ok": true,  "data": ...}
 *   failure → {"ok": false, "error": {"code": "...", "message": "...", ...}}
 * File downloads (Excel, images) use Response::file().
 */
final class Response
{
    /** @param array<string, string> $headers */
    private function __construct(
        public readonly int $status,
        public readonly ?array $body,
        private array $headers = [],
        private readonly ?string $raw = null,
    ) {
    }

    public static function ok(mixed $data, int $status = 200): self
    {
        return new self($status, ['ok' => true, 'data' => $data]);
    }

    public static function noContent(): self
    {
        return new self(204, null);
    }

    /** Binary/text download. $filename null = shown inline (images). */
    public static function file(string $content, string $contentType, ?string $filename = null): self
    {
        $headers = ['Content-Type' => $contentType, 'Content-Length' => (string) strlen($content)];
        if ($filename !== null) {
            $safe = preg_replace('/[^A-Za-z0-9._-]+/', '-', $filename) ?? 'download';
            $headers['Content-Disposition'] = 'attachment; filename="' . $safe . '"';
        }

        return new self(200, null, $headers, $content);
    }

    public static function fromException(ApiException $e): self
    {
        $error = ['code' => $e->errorCode, 'message' => $e->getMessage()] + $e->details;

        return new self($e->status, ['ok' => false, 'error' => $error], $e->headers);
    }

    public static function serverError(string $requestId): self
    {
        return new self(500, ['ok' => false, 'error' => [
            'code' => 'server_error',
            'message' => 'Terjadi kesalahan pada server. Coba lagi beberapa saat.',
            'request_id' => $requestId,
        ]]);
    }

    /** @param array<string, string> $headers */
    public function withHeaders(array $headers): self
    {
        $clone = clone $this;
        $clone->headers = $headers + $this->headers;

        return $clone;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->headers;
    }

    public function rawContent(): ?string
    {
        return $this->raw;
    }

    public function send(): void
    {
        http_response_code($this->status);
        header_remove('X-Powered-By');

        $defaults = [
            // Private data: never cache in browsers, Cloudflare, or any proxy.
            'Cache-Control' => 'no-store, private, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'",
        ];
        foreach ($this->headers + $defaults as $name => $value) {
            header($name . ': ' . $value);
        }

        if ($this->raw !== null) {
            echo $this->raw;

            return;
        }
        if ($this->body !== null) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($this->body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        }
    }
}
