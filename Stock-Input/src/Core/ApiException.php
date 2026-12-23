<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Core;

/**
 * An error that is safe to show to the caller. The message is written for
 * end users (Indonesian); errorCode is stable for programmatic handling.
 */
final class ApiException extends \RuntimeException
{
    /**
     * @param array<string, mixed>  $details
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }

    public static function badRequest(string $message, string $code = 'bad_request'): self
    {
        return new self(400, $code, $message);
    }

    public static function unauthorized(string $code, string $message): self
    {
        return new self(401, $code, $message);
    }

    public static function forbidden(string $message, string $code = 'forbidden'): self
    {
        return new self(403, $code, $message);
    }

    public static function notFound(string $message, string $code = 'not_found'): self
    {
        return new self(404, $code, $message);
    }

    public static function conflict(string $message, string $code = 'conflict'): self
    {
        return new self(409, $code, $message);
    }

    /** @param array<string, string> $fields field => message */
    public static function validation(array $fields): self
    {
        return new self(422, 'validation_failed', 'Periksa kembali data yang diisi.', ['fields' => $fields]);
    }

    public static function tooManyRequests(int $retryAfter): self
    {
        return new self(
            429,
            'rate_limited',
            'Terlalu banyak permintaan. Coba lagi dalam beberapa saat.',
            ['retry_after' => $retryAfter],
            ['Retry-After' => (string) max(1, $retryAfter)]
        );
    }

    public static function upstream(string $message, string $code = 'upstream_error'): self
    {
        return new self(502, $code, $message);
    }

    public static function unavailable(string $message, string $code = 'service_unavailable'): self
    {
        return new self(503, $code, $message);
    }
}
