<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Core;

/**
 * Reads and validates one request body. Collects every problem first, then
 * done() throws a single 422 with a message per field (shown under each field).
 */
final class Input
{
    /** @var array<string, string> */
    private array $errors = [];

    /** @param array<string, mixed> $data */
    public function __construct(private readonly array $data)
    {
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data);
    }

    public function raw(string $key): mixed
    {
        return $this->data[$key] ?? null;
    }

    public function str(string $key, int $max, bool $required = false, string $label = 'Kolom ini'): ?string
    {
        $value = $this->data[$key] ?? null;
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }
        if ($value !== null && !is_string($value)) {
            $this->errors[$key] = $label . ' tidak valid.';

            return null;
        }
        $value = $value === null ? '' : trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value));
        if ($value === '') {
            if ($required) {
                $this->errors[$key] = $label . ' wajib diisi.';
            }

            return null;
        }
        if (mb_strlen($value) > $max) {
            $this->errors[$key] = $label . ' maksimal ' . $max . ' karakter.';

            return null;
        }

        return $value;
    }

    public function int(string $key, bool $required = false, int $min = 1, int $max = 2147483647, string $label = 'Kolom ini'): ?int
    {
        $value = $this->data[$key] ?? null;
        if ($value === null || $value === '') {
            if ($required) {
                $this->errors[$key] = $label . ' wajib diisi.';
            }

            return null;
        }
        if (is_string($value) && preg_match('/^-?\d{1,10}$/', trim($value)) === 1) {
            $value = (int) trim($value);
        }
        if (!is_int($value) || $value < $min || $value > $max) {
            $this->errors[$key] = $label . ' tidak valid.';

            return null;
        }

        return $value;
    }

    /**
     * Decimal as an exact string. $min is inclusive unless $minExclusive.
     */
    public function dec(string $key, int $scale, bool $required = false, ?string $min = '0', bool $minExclusive = false, ?string $max = null, string $label = 'Angka'): ?string
    {
        $value = $this->data[$key] ?? null;
        if ($value === null || $value === '') {
            if ($required) {
                $this->errors[$key] = $label . ' wajib diisi.';
            }

            return null;
        }
        $dec = Decimal::parse($value, $scale);
        if ($dec === null) {
            $this->errors[$key] = $label . ' harus berupa angka (contoh 0.25 atau 1.5).';

            return null;
        }
        if ($min !== null) {
            $cmp = Decimal::cmp($dec, $min);
            if ($minExclusive ? $cmp <= 0 : $cmp < 0) {
                $this->errors[$key] = $minExclusive ? $label . ' harus lebih dari ' . Decimal::trim($min) . '.' : $label . ' tidak boleh kurang dari ' . Decimal::trim($min) . '.';

                return null;
            }
        }
        if ($max !== null && Decimal::cmp($dec, $max) > 0) {
            $this->errors[$key] = $label . ' terlalu besar.';

            return null;
        }

        return $dec;
    }

    public function bool(string $key, bool $default = false): bool
    {
        $value = $this->data[$key] ?? null;
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }
        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
        }

        return $default;
    }

    /** @param list<string> $allowed */
    public function enum(string $key, array $allowed, ?string $default = null, string $label = 'Pilihan'): ?string
    {
        $value = $this->data[$key] ?? null;
        if ($value === null || $value === '') {
            if ($default === null) {
                $this->errors[$key] = $label . ' wajib dipilih.';
            }

            return $default;
        }
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            $this->errors[$key] = $label . ' tidak valid.';

            return $default;
        }

        return $value;
    }

    public function date(string $key, bool $required = false, string $label = 'Tanggal'): ?string
    {
        $value = $this->data[$key] ?? null;
        if ($value === null || $value === '') {
            if ($required) {
                $this->errors[$key] = $label . ' wajib diisi.';
            }

            return null;
        }
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            $this->errors[$key] = $label . ' tidak valid.';

            return null;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $value));
        if (!checkdate($m, $d, $y) || $y < 2000 || $y > 2100) {
            $this->errors[$key] = $label . ' tidak valid.';

            return null;
        }

        return $value;
    }

    /** @return list<mixed> */
    public function list(string $key, bool $required = false, int $max = 200, string $label = 'Daftar'): array
    {
        $value = $this->data[$key] ?? null;
        if ($value === null || $value === []) {
            if ($required) {
                $this->errors[$key] = $label . ' wajib diisi.';
            }

            return [];
        }
        if (!is_array($value) || !array_is_list($value)) {
            $this->errors[$key] = $label . ' tidak valid.';

            return [];
        }
        if (count($value) > $max) {
            $this->errors[$key] = $label . ' maksimal ' . $max . ' baris.';

            return [];
        }

        return $value;
    }

    public function error(string $key, string $message): void
    {
        $this->errors[$key] ??= $message;
    }

    public function ok(): bool
    {
        return $this->errors === [];
    }

    public function done(): void
    {
        if ($this->errors !== []) {
            throw ApiException::validation($this->errors);
        }
    }
}
