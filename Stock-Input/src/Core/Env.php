<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Core;

/**
 * Minimal .env reader. Real environment variables (e.g. SetEnv in .htaccess)
 * always win over values from the file.
 *
 * Supports: KEY=value, KEY="value with spaces", multi-line double-quoted
 * values (for PEM keys), single-quoted literals, and "# comments".
 */
final class Env
{
    /** @var array<string, string> */
    private static array $values = [];

    public static function load(string $path): void
    {
        if (!is_file($path) || !is_readable($path)) {
            return;
        }

        $content = str_replace(["\r\n", "\r"], "\n", (string) file_get_contents($path));
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3); // strip UTF-8 BOM (Windows Notepad)
        }

        $lines = explode("\n", $content);
        $count = count($lines);

        for ($i = 0; $i < $count; $i++) {
            $line = trim($lines[$i]);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (str_starts_with($line, 'export ')) {
                $line = trim(substr($line, 7));
            }

            $eq = strpos($line, '=');
            if ($eq === false) {
                continue;
            }

            $key = trim(substr($line, 0, $eq));
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) !== 1) {
                continue;
            }

            $value = ltrim(substr($line, $eq + 1));

            if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
                $quote = $value[0];
                $buffer = substr($value, 1);
                $end = self::closingQuote($buffer, $quote);
                while ($end === null && $i + 1 < $count) {
                    $buffer .= "\n" . $lines[++$i];
                    $end = self::closingQuote($buffer, $quote);
                }
                $value = $end === null ? $buffer : substr($buffer, 0, $end);
                if ($quote === '"') {
                    $value = (string) preg_replace_callback(
                        '/\\\\(.)/s',
                        static fn (array $m): string => match ($m[1]) {
                            'n' => "\n",
                            'r' => "\r",
                            't' => "\t",
                            '"' => '"',
                            '\\' => '\\',
                            default => $m[0],
                        },
                        $value
                    );
                }
            } else {
                $hash = strpos($value, ' #');
                if ($hash !== false) {
                    $value = substr($value, 0, $hash);
                }
                $value = trim($value);
            }

            self::$values[$key] = $value;
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $real = getenv($key);
        if (is_string($real) && $real !== '') {
            return $real;
        }
        if (isset($_SERVER[$key]) && is_string($_SERVER[$key]) && $_SERVER[$key] !== '') {
            return $_SERVER[$key];
        }
        $value = self::$values[$key] ?? null;

        return ($value === null || $value === '') ? $default : $value;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $value = self::get($key);
        if ($value === null) {
            return $default;
        }

        return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
    }

    public static function int(string $key, int $default): int
    {
        $value = self::get($key);

        return ($value !== null && preg_match('/^-?\d+$/', trim($value)) === 1) ? (int) $value : $default;
    }

    /** @return list<string> */
    public static function list(string $key): array
    {
        $value = self::get($key);
        if ($value === null) {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $v): bool => $v !== ''));
    }

    /** Test helper: replace all file-based values. */
    public static function replace(array $values): void
    {
        self::$values = array_map('strval', $values);
    }

    private static function closingQuote(string $buffer, string $quote): ?int
    {
        $length = strlen($buffer);
        for ($i = 0; $i < $length; $i++) {
            if ($quote === '"' && $buffer[$i] === '\\') {
                $i++;
                continue;
            }
            if ($buffer[$i] === $quote) {
                return $i;
            }
        }

        return null;
    }
}
