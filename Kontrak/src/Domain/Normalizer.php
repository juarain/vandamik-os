<?php

declare(strict_types=1);

namespace VanDamik\Kontrak\Domain;

/**
 * Tidies what the candidate typed. Spaces and capital letters of addresses are corrected on the spot.
 * Anything that could change the meaning (a region name that looks misspelled, the capitals of a
 * person's name) only becomes a suggestion that the candidate accepts or refuses.
 */
final class Normalizer
{
    private const UPPER = ['rt', 'rw', 'btn', 'km', 'blk', 'bri', 'bca', 'bni', 'pt', 'cv', 'ud', 'smp', 'sma', 'smk', 'sd', 'tk', 'tni', 'polri', 'dki', 'diy', 'ntb', 'ntt', 'br',
        'i', 'ii', 'iii', 'iv', 'v', 'vi', 'vii', 'viii', 'ix', 'x', 'xi', 'xii', 'xiii', 'xiv', 'xv', 'xvi'];
    private const LOWER = ['dan', 'di', 'ke', 'dari', 'yang', 'dekat', 'depan', 'belakang', 'samping', 'sebelah'];
    private const SHORT = ['jl' => 'Jl.', 'jln' => 'Jl.', 'jalan' => 'Jalan', 'gg' => 'Gg.', 'gang' => 'Gang', 'no' => 'No.', 'nomor' => 'No.', 'kel' => 'Kel.', 'kec' => 'Kec.', 'kab' => 'Kab.',
        'prov' => 'Prov.', 'perum' => 'Perum', 'blok' => 'Blok', 'ds' => 'Desa', 'dsn' => 'Dusun', 'lt' => 'Lt.', 'br' => 'Br.', 'banjar' => 'Banjar'];

    public static function spaces(string $s): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}\x{200B}]+/u', ' ', $s));
    }

    /**
     * Street part of an address.
     * @return array{value: string, suggestions: list<array{from: string, to: string}>}
     */
    public static function address(string $text, ?string $province = null, ?string $regency = null, ?string $district = null): array
    {
        $t = self::spaces($text);
        $t = (string) preg_replace('/\s*,\s*/u', ', ', $t);
        $t = (string) preg_replace('/(,\s*){2,}/u', ', ', $t);
        $t = (string) preg_replace('/\b(rt|rw)\s*[.:]?\s*(\d+)/iu', '$1 $2', $t);
        $t = (string) preg_replace('/\b(no|nomor)\s*[.:]?\s*(\d)/iu', '$1 $2', $t);
        $t = trim($t, " ,.\t");
        $words = explode(' ', $t);
        foreach ($words as $i => $w) {
            $words[$i] = self::addressWord($w, $i === 0);
        }
        $t = implode(' ', $words);
        // The region that was already picked from the lists is not repeated at the end.
        $chosen = array_filter(array_map([self::class, 'plain'], [Regions::province($province), Regions::regency($regency), $district]));
        $parts = explode(', ', $t);
        while (count($parts) > 1 && in_array(self::plain((string) end($parts)), $chosen, true)) {
            array_pop($parts);
        }
        $t = implode(', ', $parts);

        return ['value' => $t, 'suggestions' => self::misspelled($t, Regions::nearby($province, $regency))];
    }

    /** One line of master data such as "senin sampai sabtu" is left alone; region and place names are not. */
    public static function place(string $text): string
    {
        return self::address($text)['value'];
    }

    /**
     * A person's name: only spaces are corrected. Capitals are a suggestion, never a silent change.
     * @return array{value: string, suggestion: ?string}
     */
    public static function name(string $text): array
    {
        $t = self::spaces($text);
        $lower = mb_strtolower($t) === $t;
        $upper = mb_strtoupper($t) === $t && mb_strlen($t) > 3;
        $words = explode(' ', $t);
        // "sANTOSO", "BUdi", "budi" next to a capitalised name, "SANTOSO" next to "Budi"; not "bin", "I", "DR."
        $odd = array_filter($words, static fn (string $w): bool => preg_match('/^\p{Ll}*\p{Ll}\p{Lu}|^\p{Lu}{2,}\p{Ll}|^\p{Lu}{4,}$/u', $w) === 1
            || (preg_match('/^\p{Ll}{3,}$/u', $w) === 1 && !in_array($w, ['bin', 'binti', 'van', 'von', 'der', 'den', 'dan'], true)));
        $title = mb_convert_case($t, MB_CASE_TITLE);

        return ['value' => $t, 'suggestion' => ($lower || $upper || $odd !== []) && $title !== $t ? $title : null];
    }

    /** 0812…, 62812…, +62 812-… → +62812…; null when it is not an Indonesian mobile number. */
    public static function whatsapp(string $text): ?string
    {
        $d = (string) preg_replace('/\D/', '', $text);
        $d = str_starts_with($d, '62') ? substr($d, 2) : $d;
        $d = ltrim($d, '0');

        return preg_match('/^8[1-9]\d{7,10}$/', $d) === 1 ? '+62' . $d : null;
    }

    // ------------------------------------------------------------------ internals

    private static function addressWord(string $w, bool $first): string
    {
        if (preg_match('/^([("]*)(.*?)([.,;:)"]*)$/u', $w, $m) !== 1 || $m[2] === '') {
            return $w;
        }
        [, $pre, $core, $post] = $m;
        if (str_contains($core, '/') && preg_match('/\d\/\d/', $core) !== 1) {
            return $pre . implode('/', array_map(static fn (string $p): string => self::addressWord($p, true), explode('/', $core))) . $post;
        }
        $l = mb_strtolower($core);
        if (isset(self::SHORT[$l])) {
            return $pre . self::SHORT[$l] . ltrim($post, '.');
        }
        if (in_array($l, self::UPPER, true) || preg_match('/^\d+[a-z]?(\/\d+[a-z]?)?$/i', $core) === 1) {
            return $pre . mb_strtoupper($core) . $post;
        }
        if (!$first && in_array($l, self::LOWER, true)) {
            return $pre . $l . $post;
        }
        $title = implode('-', array_map(static fn (string $p): string => mb_strtoupper(mb_substr($p, 0, 1)) . mb_substr($p, 1), explode('-', $l)));

        return $pre . $title . $post;
    }

    private static function plain(?string $s): string
    {
        return trim((string) preg_replace('/^(kabupaten|kab\.?|kota administrasi|kota|kecamatan|kec\.?|provinsi|prov\.?)\s+/u', '', mb_strtolower(trim((string) $s, ' .,'))));
    }

    /**
     * Words that are one or two letters away from a region name in the chosen area.
     * @param list<string> $names
     * @return list<array{from: string, to: string}>
     */
    private static function misspelled(string $text, array $names): array
    {
        $out = [];
        $known = array_map('mb_strtolower', $names);
        $words = preg_split('/[\s,]+/u', $text) ?: [];
        foreach ($names as $name) {
            $n = substr_count($name, ' ') + 1;
            if (strlen($name) < 5 || $n > 3) {
                continue;
            }
            for ($i = 0; $i + $n <= count($words); $i++) {
                $phrase = implode(' ', array_slice($words, $i, $n));
                $p = mb_strtolower(rtrim($phrase, '.'));
                if (strlen($p) < 5 || in_array($p, $known, true) || isset($out[$phrase])) {
                    continue;
                }
                $d = levenshtein($p, mb_strtolower($name));
                if ($d >= 1 && $d <= (strlen($name) >= 8 ? 2 : 1) && $p[0] === mb_strtolower($name)[0]) {
                    $out[$phrase] = ['from' => $phrase, 'to' => $name];
                }
            }
        }

        return array_values($out);
    }
}
