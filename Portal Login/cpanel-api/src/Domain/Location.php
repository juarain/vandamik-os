<?php

declare(strict_types=1);

namespace VanDamik\Api\Domain;

/**
 * The single "Lokasi" field of an outlet: a Google Maps link, a Google Maps share link, or an address.
 *
 * Text that looks like a web address must be a Google Maps address (so "buka di Google Maps" never
 * leads to a broken or foreign page). Shared text such as "Kafe X https://maps.app.goo.gl/abc" is
 * accepted too: the link is taken out of it.
 */
final class Location
{
    public const MAX = 600;

    /** @return array{text: ?string, kind: ?string, error: ?string} */
    public static function parse(?string $input): array
    {
        $fail = static fn (string $m): array => ['text' => null, 'kind' => null, 'error' => $m];
        $value = trim((string) preg_replace('/\s+/u', ' ', (string) $input));
        if ($value === '') {
            return ['text' => null, 'kind' => null, 'error' => null];
        }
        if (mb_strlen($value) > self::MAX) {
            return $fail('Lokasi terlalu panjang (paling banyak ' . self::MAX . ' karakter).');
        }
        if (preg_match('/[\x00-\x1F\x7F<>]/u', $value) === 1) {
            return $fail('Lokasi mengandung karakter yang tidak diizinkan.');
        }
        if (preg_match('#https?://\S+#i', $value, $m) === 1) {
            $link = self::mapsLink($m[0]);

            return $link !== null ? ['text' => $link, 'kind' => 'maps_link', 'error' => null]
                : $fail('Link ini bukan link Google Maps. Di Google Maps tekan Bagikan, lalu Salin link. Atau tulis alamatnya saja.');
        }
        if (preg_match('#^(www\.|maps\.|goo\.gl/|google\.)\S+$#i', $value) === 1) {
            $link = self::mapsLink('https://' . $value);

            return $link !== null ? ['text' => $link, 'kind' => 'maps_link', 'error' => null]
                : $fail('Link ini bukan link Google Maps. Salin ulang link dari Google Maps, atau tulis alamatnya saja.');
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $value) === 1 && !str_contains($value, ' ')) {
            return $fail('Lokasi harus berupa link Google Maps atau alamat.');
        }
        if (mb_strlen($value) < 5 || preg_match('/\p{L}/u', $value) !== 1) {
            return $fail('Tulis alamat yang lebih lengkap, misalnya nama jalan dan kota.');
        }

        return ['text' => $value, 'kind' => 'address', 'error' => null];
    }

    /** The address to open in Google Maps. */
    public static function url(?string $text, ?string $kind): ?string
    {
        if ($text === null || $text === '') {
            return null;
        }

        return $kind === 'maps_link' ? self::mapsLink($text) : 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($text);
    }

    private static function mapsLink(string $url): ?string
    {
        $url = (string) preg_replace('#^http://#i', 'https://', rtrim($url, ".,;)\"'"));
        $p = parse_url($url);
        if (!is_array($p) || !isset($p['host']) || isset($p['user']) || isset($p['pass']) || isset($p['port'])
            || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        $host = strtolower($p['host']);
        $path = $p['path'] ?? '';
        $ok = match (true) {
            $host === 'maps.app.goo.gl' => strlen($path) > 2,
            $host === 'goo.gl' => str_starts_with($path, '/maps/') && strlen($path) > 7,
            preg_match('/^(www\.)?google\.(com|co\.id|co\.[a-z]{2}|com\.[a-z]{2}|[a-z]{2})$/', $host) === 1 => $path === '/maps' || str_starts_with($path, '/maps/'),
            preg_match('/^maps\.google\.(com|co\.id|co\.[a-z]{2}|com\.[a-z]{2}|[a-z]{2})$/', $host) === 1 => $path !== '' && $path !== '/' || isset($p['query']),
            default => false,
        };

        return $ok ? $url : null;
    }
}
