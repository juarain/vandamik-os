<?php

declare(strict_types=1);

namespace VanDamik\Karyawan\Core;

/**
 * Is this request made from a phone or a tablet? Only used for attendance.
 *
 * A browser can pretend to be another device, so this is a rule of use, not a security control: the place and
 * the selfie remain the proof. The kind of device is taken from the browser's own name. Tablets that call
 * themselves a computer (iPad, large Android tablets) are recognised by the app from their touch screen, which
 * then says so in the header X-Device.
 */
final class Device
{
    public const MESSAGE = 'Absensi hanya dapat diakses melalui HP atau tablet. Silakan buka halaman ini dari perangkat mobile.';

    public static function isMobile(Request $request): bool
    {
        $ua = (string) $request->header('user-agent');
        if (preg_match('/Android|iPhone|iPad|iPod|Mobile|Tablet|Silk\/|Kindle|HarmonyOS|Opera Mini/i', $ua) === 1 || $request->header('sec-ch-ua-mobile') === '?1') {
            return true;
        }

        return in_array($request->header('x-device'), ['phone', 'tablet'], true);
    }

    public static function requireMobile(Request $request): void
    {
        if (!self::isMobile($request)) {
            throw ApiException::forbidden(self::MESSAGE, 'mobile_only');
        }
    }
}
