<?php

declare(strict_types=1);

namespace VanDamik\Api\Domain;

use VanDamik\Api\Http\ApiException;

/**
 * Collects validation errors per field (messages in Indonesian) so the portal
 * can show them next to the right input.
 */
final class Validator
{
    /** @var array<string, string> */
    private array $errors = [];

    /** @param array<string, mixed> $input */
    public function __construct(private readonly array $input)
    {
    }

    public function has(string $field): bool
    {
        return array_key_exists($field, $this->input);
    }

    public function text(string $field, string $label, int $min, int $max, bool $required = true): ?string
    {
        $value = $this->input[$field] ?? null;
        if ($value === null || (is_string($value) && trim($value) === '')) {
            if ($required) {
                $this->errors[$field] = $label . ' wajib diisi.';
            }

            return null;
        }
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            $this->errors[$field] = $label . ' tidak valid.';

            return null;
        }
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));
        if (preg_match('/[\x00-\x1F\x7F]/u', $value) === 1) {
            $this->errors[$field] = $label . ' mengandung karakter yang tidak diizinkan.';

            return null;
        }
        $length = mb_strlen($value);
        if ($length < $min) {
            $this->errors[$field] = $label . ' minimal ' . $min . ' karakter.';

            return null;
        }
        if ($length > $max) {
            $this->errors[$field] = $label . ' maksimal ' . $max . ' karakter.';

            return null;
        }

        return $value;
    }

    public function email(string $field): ?string
    {
        $value = $this->text($field, 'Email', 3, 191);
        if ($value === null) {
            return null;
        }
        $value = strtolower($value);
        if (filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            $this->errors[$field] = 'Format email tidak valid.';

            return null;
        }

        return $value;
    }

    public function key(string $field, string $label): ?string
    {
        $value = $this->input[$field] ?? null;
        if (!is_string($value) || preg_match('/^[a-z][a-z0-9_]{1,31}$/', $value) !== 1) {
            $this->errors[$field] = $label . ' tidak valid.';

            return null;
        }

        return $value;
    }

    /** @param list<string> $allowed */
    public function enum(string $field, string $label, array $allowed): ?string
    {
        $value = $this->input[$field] ?? null;
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            $this->errors[$field] = $label . ' tidak valid.';

            return null;
        }

        return $value;
    }

    public function bool(string $field, string $label): ?bool
    {
        $value = $this->input[$field] ?? null;
        if (!is_bool($value)) {
            $this->errors[$field] = $label . ' harus ya/tidak.';

            return null;
        }

        return $value;
    }

    public function int(string $field, string $label, int $min, int $max): ?int
    {
        $value = $this->input[$field] ?? null;
        if (!is_int($value) || $value < $min || $value > $max) {
            $this->errors[$field] = $label . ' harus angka ' . $min . '–' . $max . '.';

            return null;
        }

        return $value;
    }

    /** @return list<string>|null unique module/role keys */
    public function keyList(string $field, string $label, int $maxItems = 50): ?array
    {
        $value = $this->input[$field] ?? null;
        if (!is_array($value) || !array_is_list($value) || count($value) > $maxItems) {
            $this->errors[$field] = $label . ' tidak valid.';

            return null;
        }
        foreach ($value as $item) {
            if (!is_string($item) || preg_match('/^[a-z][a-z0-9_]{1,31}$/', $item) !== 1) {
                $this->errors[$field] = $label . ' tidak valid.';

                return null;
            }
        }

        return array_values(array_unique($value));
    }

    /**
     * Module links must be https (http only for localhost during development),
     * and — when MODULE_URL_ALLOWED_HOSTS is set — on an approved domain.
     *
     * @param list<string> $allowedHosts
     */
    public function url(string $field, string $label, bool $allowLocalHttp, array $allowedHosts): ?string
    {
        $value = $this->text($field, $label, 8, 500, false);
        if ($value === null) {
            return null;
        }
        $parts = parse_url($value);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $isLocal = in_array($host, ['localhost', '127.0.0.1'], true);

        if (filter_var($value, FILTER_VALIDATE_URL) === false || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            $this->errors[$field] = $label . ' harus berupa alamat web lengkap, misalnya https://pos.vandamik.com';

            return null;
        }
        if (!($scheme === 'https' || ($scheme === 'http' && $allowLocalHttp && $isLocal))) {
            $this->errors[$field] = $label . ' wajib diawali https:// agar aman.';

            return null;
        }
        if ($allowedHosts !== [] && !$isLocal && !self::hostAllowed($host, $allowedHosts)) {
            $this->errors[$field] = $label . ' harus memakai domain yang diizinkan: ' . implode(', ', $allowedHosts) . '.';

            return null;
        }

        return $value;
    }

    public function fail(string $field, string $message): void
    {
        $this->errors[$field] = $message;
    }

    public function validate(): void
    {
        if ($this->errors !== []) {
            throw ApiException::validation($this->errors);
        }
    }

    /** @param list<string> $allowedHosts */
    private static function hostAllowed(string $host, array $allowedHosts): bool
    {
        foreach ($allowedHosts as $allowed) {
            $allowed = strtolower(ltrim(trim($allowed), '.'));
            if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
                return true;
            }
        }

        return false;
    }
}
