<?php

declare(strict_types=1);

/**
 * Tiny assertion helpers so the tests run with plain `php` (no Composer/PHPUnit
 * needed on a developer laptop or on shared hosting).
 */
final class T
{
    public static int $passed = 0;
    /** @var list<string> */
    public static array $failures = [];

    public static function ok(bool $condition, string $name, string $detail = ''): void
    {
        if ($condition) {
            self::$passed++;
            echo "  PASS  $name\n";
        } else {
            self::$failures[] = $name . ($detail !== '' ? " — $detail" : '');
            echo "  FAIL  $name" . ($detail !== '' ? " — $detail" : '') . "\n";
        }
    }

    public static function eq(mixed $expected, mixed $actual, string $name): void
    {
        self::ok($expected === $actual, $name, $expected === $actual ? '' : 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }

    /** @param callable(): mixed $fn */
    public static function throws(callable $fn, string $exceptionClass, string $name, ?callable $check = null): void
    {
        try {
            $fn();
            self::ok(false, $name, 'no exception thrown');
        } catch (\Throwable $e) {
            $matches = $e instanceof $exceptionClass && ($check === null || $check($e));
            self::ok($matches, $name, $matches ? '' : get_class($e) . ': ' . $e->getMessage());
        }
    }

    public static function section(string $title): void
    {
        echo "\n== $title ==\n";
    }

    public static function finish(): never
    {
        $failed = count(self::$failures);
        echo "\n" . str_repeat('-', 60) . "\n";
        echo 'Result: ' . self::$passed . ' passed, ' . $failed . " failed\n";
        foreach (self::$failures as $failure) {
            echo "  ✗ $failure\n";
        }
        exit($failed === 0 ? 0 : 1);
    }
}
