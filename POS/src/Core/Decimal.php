<?php

declare(strict_types=1);

namespace VanDamik\Pos\Core;

/**
 * Exact decimal arithmetic on strings, for stock quantities, BOM amounts and money.
 * Never uses float. Results are rounded half away from zero to the requested scale.
 *
 * Uses bcmath when the hosting has it; otherwise a pure-PHP big-integer fallback
 * (some cPanel PHP builds ship without bcmath). Both paths are covered by tests.
 */
final class Decimal
{
    /** Test hook: force the pure-PHP path. */
    public static bool $forceFallback = false;

    /** Parses user/database input. Returns null when it is not a plain decimal number. */
    public static function parse(mixed $value, int $scale = 4): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        } elseif (is_float($value)) {
            if (!is_finite($value)) {
                return null;
            }
            // JSON numbers arrive as float; 15 significant digits round-trips any value a person types.
            $value = rtrim(rtrim(sprintf('%.10F', round($value, 10)), '0'), '.');
        } elseif (!is_string($value)) {
            return null;
        }
        $value = str_replace([' ', "\u{00A0}"], '', trim($value));
        // Accept an Indonesian decimal comma ("0,25") when there is no dot.
        if (!str_contains($value, '.') && substr_count($value, ',') === 1) {
            $value = str_replace(',', '.', $value);
        }
        if (preg_match('/^[+-]?(\d{1,24})(\.\d{1,12})?$/', $value) !== 1 && preg_match('/^[+-]?\.\d{1,12}$/', $value) !== 1) {
            return null;
        }

        return self::round($value, $scale);
    }

    public static function add(string $a, string $b, int $scale = 4): string
    {
        if (self::bc()) {
            return self::round(bcadd($a, $b, $scale + 2), $scale);
        }
        [$x, $y, $s] = self::align(self::split($a), self::split($b));

        return self::fromScaled(self::addSigned($x, $y), $s, $scale);
    }

    public static function sub(string $a, string $b, int $scale = 4): string
    {
        return self::add($a, self::negate($b), $scale);
    }

    public static function mul(string $a, string $b, int $scale = 4): string
    {
        if (self::bc()) {
            return self::round(bcmul($a, $b, $scale + 2), $scale);
        }
        $x = self::split($a);
        $y = self::split($b);
        $mag = self::mulMag($x[1], $y[1]);
        $sign = ($x[0] * $y[0] < 0 && $mag !== '0') ? -1 : 1;

        return self::fromScaled([$sign, $mag], $x[2] + $y[2], $scale);
    }

    public static function div(string $a, string $b, int $scale = 4): string
    {
        if (self::isZero($b)) {
            throw new \DivisionByZeroError('Division by zero');
        }
        if (self::bc()) {
            return self::round(bcdiv($a, $b, $scale + 2), $scale);
        }
        $x = self::split($a);
        $y = self::split($b);
        // a/b = (xa / 10^sa) / (xb / 10^sb). Scale the dividend so the quotient has scale+2 digits.
        $shift = $scale + 2 + $y[2] - $x[2];
        $dividend = $x[1];
        $divisor = $y[1];
        if ($shift >= 0) {
            $dividend = self::shiftMag($dividend, $shift);
        } else {
            $divisor = self::shiftMag($divisor, -$shift);
        }
        $q = self::divMag($dividend, $divisor);
        $sign = ($x[0] * $y[0] < 0 && $q !== '0') ? -1 : 1;

        return self::fromScaled([$sign, $q], $scale + 2, $scale);
    }

    /**
     * How many WHOLE times $b fits into $a (a ≥ 0, b > 0) — exact truncation, never rounded up.
     * Used for "how many portions can the stock make": 5.9999 g ÷ 3 g = 1, not 2.
     */
    public static function floorDiv(string $a, string $b): int
    {
        if (!self::isPositive($b)) {
            throw new \DivisionByZeroError('Division by zero or negative divisor');
        }
        if (!self::isPositive($a)) {
            return 0;
        }
        if (self::bc()) {
            return (int) bcdiv($a, $b, 0); // bcdiv truncates
        }
        [$x, $y] = self::align(self::split($a), self::split($b));

        return (int) self::divMag($x[1], $y[1]);
    }

    public static function cmp(string $a, string $b): int
    {
        if (self::bc()) {
            return bccomp($a, $b, 12);
        }
        [$x, $y] = self::align(self::split($a), self::split($b));
        if ($x[0] !== $y[0]) {
            return ($x[1] === '0' && $y[1] === '0') ? 0 : ($x[0] < $y[0] ? -1 : 1);
        }
        $c = self::cmpMag($x[1], $y[1]);

        return $x[0] < 0 ? -$c : $c;
    }

    public static function isZero(string $a): bool
    {
        return self::cmp($a, '0') === 0;
    }

    public static function isPositive(string $a): bool
    {
        return self::cmp($a, '0') > 0;
    }

    public static function isNegative(string $a): bool
    {
        return self::cmp($a, '0') < 0;
    }

    public static function negate(string $a): string
    {
        $a = trim($a);
        if ($a === '' || self::isZero($a)) {
            return '0';
        }

        if ($a[0] === '-') {
            return substr($a, 1);
        }

        return '-' . ltrim($a, '+');
    }

    public static function max(string $a, string $b): string
    {
        return self::cmp($a, $b) >= 0 ? $a : $b;
    }

    public static function min(string $a, string $b): string
    {
        return self::cmp($a, $b) <= 0 ? $a : $b;
    }

    /** Rounds half away from zero to $scale digits (always returns exactly $scale decimals). */
    public static function round(string $value, int $scale): string
    {
        [$sign, $mag, $s] = self::split($value);

        return self::fromScaled([$sign, $mag], $s, $scale);
    }

    /** "12.5000" → "12.5", "3.0000" → "3" (for display and JSON). */
    public static function trim(string $value): string
    {
        if (!str_contains($value, '.')) {
            return $value;
        }
        $value = rtrim(rtrim($value, '0'), '.');

        return ($value === '-0' || $value === '') ? '0' : $value;
    }

    // ------------------------------------------------------------------ internals

    private static function bc(): bool
    {
        return !self::$forceFallback && function_exists('bcadd');
    }

    /** @return array{0: int, 1: string, 2: int} [sign, magnitude digits, scale] */
    private static function split(string $value): array
    {
        $value = trim($value);
        $sign = 1;
        if ($value !== '' && ($value[0] === '-' || $value[0] === '+')) {
            $sign = $value[0] === '-' ? -1 : 1;
            $value = substr($value, 1);
        }
        if (preg_match('/^(\d*)(?:\.(\d*))?$/', $value, $m) !== 1) {
            throw new \InvalidArgumentException('Not a decimal: ' . $value);
        }
        $int = $m[1];
        $frac = $m[2] ?? '';
        $mag = ltrim($int . $frac, '0');
        $mag = $mag === '' ? '0' : $mag;

        return [$mag === '0' ? 1 : $sign, $mag, strlen($frac)];
    }

    /**
     * @param array{0: int, 1: string, 2: int} $x
     * @param array{0: int, 1: string, 2: int} $y
     * @return array{0: array{0: int, 1: string}, 1: array{0: int, 1: string}, 2: int}
     */
    private static function align(array $x, array $y): array
    {
        $s = max($x[2], $y[2]);

        return [[$x[0], self::shiftMag($x[1], $s - $x[2])], [$y[0], self::shiftMag($y[1], $s - $y[2])], $s];
    }

    /**
     * @param array{0: int, 1: string} $scaled sign + magnitude at scale $from
     */
    private static function fromScaled(array $scaled, int $from, int $to): string
    {
        [$sign, $mag] = $scaled;
        if ($from > $to) {
            $drop = $from - $to;
            $mag = str_pad($mag, $drop + 1, '0', STR_PAD_LEFT);
            $kept = substr($mag, 0, -$drop);
            $firstDropped = (int) $mag[strlen($mag) - $drop];
            if ($firstDropped >= 5) {
                $kept = self::addMag($kept, '1');
            }
            $mag = ltrim($kept, '0') === '' ? '0' : ltrim($kept, '0');
        } elseif ($from < $to) {
            $mag = self::shiftMag($mag, $to - $from);
        }
        if ($mag === '0') {
            $sign = 1;
        }
        $mag = str_pad($mag, $to + 1, '0', STR_PAD_LEFT);
        $int = $to > 0 ? substr($mag, 0, -$to) : $mag;
        $frac = $to > 0 ? substr($mag, -$to) : '';

        return ($sign < 0 ? '-' : '') . $int . ($to > 0 ? '.' . $frac : '');
    }

    /**
     * @param array{0: int, 1: string} $x
     * @param array{0: int, 1: string} $y
     * @return array{0: int, 1: string}
     */
    private static function addSigned(array $x, array $y): array
    {
        if ($x[0] === $y[0]) {
            return [$x[0], self::addMag($x[1], $y[1])];
        }
        $c = self::cmpMag($x[1], $y[1]);
        if ($c === 0) {
            return [1, '0'];
        }

        return $c > 0 ? [$x[0], self::subMag($x[1], $y[1])] : [$y[0], self::subMag($y[1], $x[1])];
    }

    private static function shiftMag(string $mag, int $digits): string
    {
        return ($mag === '0' || $digits <= 0) ? $mag : $mag . str_repeat('0', $digits);
    }

    private static function cmpMag(string $a, string $b): int
    {
        $a = ltrim($a, '0');
        $b = ltrim($b, '0');
        if (strlen($a) !== strlen($b)) {
            return strlen($a) <=> strlen($b);
        }

        return strcmp($a, $b) <=> 0;
    }

    private static function addMag(string $a, string $b): string
    {
        $result = '';
        $carry = 0;
        $i = strlen($a) - 1;
        $j = strlen($b) - 1;
        while ($i >= 0 || $j >= 0 || $carry > 0) {
            $sum = $carry + ($i >= 0 ? (int) $a[$i--] : 0) + ($j >= 0 ? (int) $b[$j--] : 0);
            $result = ($sum % 10) . $result;
            $carry = intdiv($sum, 10);
        }
        $result = ltrim($result, '0');

        return $result === '' ? '0' : $result;
    }

    /** a - b for a >= b. */
    private static function subMag(string $a, string $b): string
    {
        $result = '';
        $borrow = 0;
        $i = strlen($a) - 1;
        $j = strlen($b) - 1;
        while ($i >= 0) {
            $diff = (int) $a[$i--] - $borrow - ($j >= 0 ? (int) $b[$j--] : 0);
            $borrow = $diff < 0 ? 1 : 0;
            $result = ($diff + ($borrow * 10)) . $result;
        }
        $result = ltrim($result, '0');

        return $result === '' ? '0' : $result;
    }

    private static function mulMag(string $a, string $b): string
    {
        if ($a === '0' || $b === '0') {
            return '0';
        }
        // 4-digit limbs, little-endian: products stay far below PHP_INT_MAX.
        $la = array_map('intval', array_reverse(str_split(str_pad($a, (int) ceil(strlen($a) / 4) * 4, '0', STR_PAD_LEFT), 4)));
        $lb = array_map('intval', array_reverse(str_split(str_pad($b, (int) ceil(strlen($b) / 4) * 4, '0', STR_PAD_LEFT), 4)));
        $res = array_fill(0, count($la) + count($lb), 0);
        foreach ($la as $i => $x) {
            $carry = 0;
            foreach ($lb as $j => $y) {
                $cur = $res[$i + $j] + $x * $y + $carry;
                $res[$i + $j] = $cur % 10000;
                $carry = intdiv($cur, 10000);
            }
            $k = $i + count($lb);
            while ($carry > 0) {
                $cur = $res[$k] + $carry;
                $res[$k] = $cur % 10000;
                $carry = intdiv($cur, 10000);
                $k++;
            }
        }
        $out = '';
        for ($i = count($res) - 1; $i >= 0; $i--) {
            $out .= str_pad((string) $res[$i], 4, '0', STR_PAD_LEFT);
        }
        $out = ltrim($out, '0');

        return $out === '' ? '0' : $out;
    }

    /** Integer quotient of magnitudes (long division). */
    private static function divMag(string $a, string $b): string
    {
        $q = '';
        $rem = '0';
        $len = strlen($a);
        for ($i = 0; $i < $len; $i++) {
            $rem = ltrim($rem . $a[$i], '0');
            $rem = $rem === '' ? '0' : $rem;
            $digit = 0;
            while (self::cmpMag($rem, $b) >= 0) {
                $rem = self::subMag($rem, $b);
                $digit++;
            }
            $q .= $digit;
        }
        $q = ltrim($q, '0');

        return $q === '' ? '0' : $q;
    }
}
