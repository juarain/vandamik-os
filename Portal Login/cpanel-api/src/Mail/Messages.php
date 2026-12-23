<?php

declare(strict_types=1);

namespace VanDamik\Api\Mail;

/** Email texts (Indonesian, plain text so they read well on any phone). */
final class Messages
{
    /** @return array{0: string, 1: string} subject, body */
    public static function invitation(string $name, string $inviter, string $role, string $link): array
    {
        return [
            'Undangan ke Van Damik OS',
            "Halo $name,\n\n$inviter mengundang Anda ke Van Damik OS sebagai $role.\n\n"
            . "Buka link berikut untuk membuat password Anda (berlaku 7 hari, hanya bisa dipakai sekali):\n$link\n\n"
            . "Jika Anda tidak merasa diundang, abaikan email ini.\n\n— Van Damik OS",
        ];
    }

    /** @return array{0: string, 1: string} */
    public static function passwordReset(string $name, string $link, string $validity): array
    {
        return [
            'Reset password Van Damik OS',
            "Halo $name,\n\nAda permintaan untuk membuat password baru akun Van Damik OS Anda.\n\n"
            . "Buka link berikut untuk membuat password baru (berlaku $validity, hanya bisa dipakai sekali):\n$link\n\n"
            . "Jika Anda tidak meminta ini, abaikan email ini. Password Anda tetap sama.\n\n— Van Damik OS",
        ];
    }
}
