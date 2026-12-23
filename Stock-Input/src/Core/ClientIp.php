<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Core;

/**
 * Works out the real visitor IP.
 *
 * - CF-Connecting-IP is only trusted when the request actually arrived from a Cloudflare server.
 * - X-Forwarded-For is only trusted when the request came through the Vercel frontend proxy,
 *   recognised by the secret path prefix "/_vp/<PROXY_SECRET>/" that only the frontend's
 *   rewrite rules know (vercel.json is never served to browsers). Someone calling the hosting
 *   server directly cannot fake their IP this way.
 */
final class ClientIp
{
    /** Published at https://www.cloudflare.com/ips/ */
    private const CLOUDFLARE_RANGES = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
        '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
        '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    /** @param array<string, mixed> $server */
    public static function resolve(array $server, bool $trustCloudflare, ?string $proxySecret = null): string
    {
        $remote = (string) ($server['REMOTE_ADDR'] ?? '0.0.0.0');

        if (self::viaFrontendProxy($server, $proxySecret)) {
            $forwarded = trim(explode(',', (string) ($server['HTTP_X_FORWARDED_FOR'] ?? ''))[0]);
            if ($forwarded === '') {
                $forwarded = trim((string) ($server['HTTP_X_REAL_IP'] ?? ''));
            }
            if ($forwarded !== '' && filter_var($forwarded, FILTER_VALIDATE_IP) !== false) {
                return $forwarded;
            }
        }

        if ($trustCloudflare) {
            $cfIp = (string) ($server['HTTP_CF_CONNECTING_IP'] ?? '');
            if ($cfIp !== '' && filter_var($cfIp, FILTER_VALIDATE_IP) !== false && self::inRanges($remote, self::CLOUDFLARE_RANGES)) {
                return $cfIp;
            }
        }

        return filter_var($remote, FILTER_VALIDATE_IP) !== false ? $remote : '0.0.0.0';
    }

    /** True when the request path starts with /_vp/<secret>/ and the secret matches (constant-time). */
    public static function viaFrontendProxy(array $server, ?string $proxySecret): bool
    {
        if ($proxySecret === null || strlen($proxySecret) < 24) {
            return false;
        }
        $uri = (string) ($server['REQUEST_URI'] ?? '');
        if (preg_match('#^/_vp/([A-Za-z0-9_-]{24,128})/#', $uri, $m) !== 1) {
            return false;
        }

        return hash_equals($proxySecret, $m[1]);
    }

    /** @param list<string> $ranges */
    public static function inRanges(string $ip, array $ranges): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        foreach ($ranges as $cidr) {
            [$subnet, $bits] = explode('/', $cidr) + [1 => null];
            $subnetPacked = @inet_pton($subnet);
            if ($subnetPacked === false || strlen($subnetPacked) !== strlen($packed)) {
                continue;
            }
            $bits = $bits === null ? strlen($packed) * 8 : (int) $bits;
            $bytes = intdiv($bits, 8);
            $remainder = $bits % 8;
            if (strncmp($packed, $subnetPacked, $bytes) !== 0) {
                continue;
            }
            if ($remainder === 0) {
                return true;
            }
            $mask = (0xFF << (8 - $remainder)) & 0xFF;
            if ((ord($packed[$bytes]) & $mask) === (ord($subnetPacked[$bytes]) & $mask)) {
                return true;
            }
        }

        return false;
    }
}
