<?php

/**
 * Creates the one-time link for setting up the FIRST Owner account (valid 48 hours, works once).
 * Only works while no Owner exists. A new link cancels the previous one.
 *
 *   php cli/owner-setup-link.php
 *
 * On hosting without SSH: cPanel → Cron Jobs, run it once with the output sent to a file outside
 * public_html, then remove the cron job. (Or define VDOS_SETUP_LIB and call vdosOwnerSetupLink().)
 */

declare(strict_types=1);

use VanDamik\Api\Auth\LinkTokens;
use VanDamik\Api\Database\Db;
use VanDamik\Api\Domain\UserRepository;
use VanDamik\Api\Support\Env;

require_once dirname(__DIR__) . '/src/bootstrap.php';

/** @return array{link?: string, expires_hours?: int, error?: string} */
function vdosOwnerSetupLink(): array
{
    $db = new Db([
        'host' => Env::get('DB_HOST', 'localhost') ?? 'localhost',
        'port' => Env::int('DB_PORT', 3306),
        'database' => Env::get('DB_DATABASE', '') ?? '',
        'username' => Env::get('DB_USERNAME', '') ?? '',
        'password' => Env::get('DB_PASSWORD', '') ?? '',
        'ssl' => Env::bool('DB_SSL'),
        'ssl_ca' => Env::get('DB_SSL_CA'),
    ]);
    if ((new UserRepository($db))->anyOwnerExists()) {
        return ['error' => 'Owner sudah ada. Owner berikutnya dibuat lewat menu Manajemen Pengguna.'];
    }
    $portal = rtrim(Env::get('PORTAL_URL') ?? '', '/');
    if ($portal === '') {
        return ['error' => 'PORTAL_URL belum diisi di .env.'];
    }
    $token = (new LinkTokens($db))->issue('owner_setup', null, LinkTokens::OWNER_SETUP_TTL, null);

    return ['link' => $portal . '/siapkan-owner?token=' . $token, 'expires_hours' => intdiv(LinkTokens::OWNER_SETUP_TTL, 3600)];
}

if (!defined('VDOS_SETUP_LIB') && PHP_SAPI === 'cli') {
    $result = vdosOwnerSetupLink();
    if (isset($result['error'])) {
        fwrite(STDERR, $result['error'] . "\n");
        exit(1);
    }
    echo "Link penyiapan Owner (berlaku {$result['expires_hours']} jam, sekali pakai):\n{$result['link']}\n";
}
