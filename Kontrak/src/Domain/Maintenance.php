<?php

declare(strict_types=1);

namespace VanDamik\Kontrak\Domain;

use VanDamik\Kontrak\Core\Audit;
use VanDamik\Kontrak\Core\Db;

/** Work that follows from time passing: links that expire, and personal data that may no longer be kept. */
final class Maintenance
{
    /** Contracts whose link has run out become "Kedaluwarsa" (checked whenever a list or contract is opened). */
    public static function expire(Db $db, ?int $only = null): int
    {
        $rows = $db->all(
            "SELECT c.id FROM ct_contracts c JOIN ct_links l ON l.id = (SELECT MAX(x.id) FROM ct_links x WHERE x.contract_id = c.id)
             WHERE c.status IN ('waiting_data', 'data_complete', 'waiting_signature') AND l.expires_at <= UTC_TIMESTAMP()" . ($only !== null ? ' AND c.id = ' . $only : '') . ' LIMIT 200'
        );
        foreach ($rows as $r) {
            $db->transaction(static function () use ($db, $r): void {
                $c = Flow::lock($db, (int) $r['id']);
                if (in_array($c['status'], ['waiting_data', 'data_complete', 'waiting_signature'], true)) {
                    Flow::move($db, Audit::system($db), $c, 'expired', 'contract.expired');
                }
            });
        }

        return count($rows);
    }

    /**
     * Daily (cli/cron.php): expired links, old sessions, and the personal data of contracts that never
     * became one (cancelled or expired) after the number of days the Owner chose.
     * @return array<string, int>
     */
    public static function daily(Db $db, Files $files, int $purgeDays): array
    {
        $expired = self::expire($db);
        $sessions = $db->run('DELETE FROM ct_sessions WHERE expires_at < UTC_TIMESTAMP()');
        $old = $db->all("SELECT id FROM ct_contracts WHERE status IN ('cancelled', 'expired') AND purged_at IS NULL AND updated_at < ? LIMIT 200", [gmdate('Y-m-d H:i:s', time() - $purgeDays * 86400)]);
        foreach ($old as $r) {
            $db->transaction(static function () use ($db, $files, $r): void {
                $c = Flow::lock($db, (int) $r['id']);
                if (in_array($c['status'], ['cancelled', 'expired'], true) && $c['purged_at'] === null) {
                    self::purgeContract($db, $files, Audit::system($db), $c);
                }
            });
        }

        return ['expired' => $expired, 'sessions' => $sessions, 'purged' => count($old)];
    }

    /**
     * Erases the identity photo and number. Of a contract that was never signed, also everything else the
     * candidate filled in and every text that contained it. A signed PDF is never touched.
     */
    public static function purgeContract(Db $db, Files $files, Audit $audit, array $c): void
    {
        $id = (int) $c['id'];
        $k = $db->one('SELECT id_file_id FROM ct_candidates WHERE contract_id = ?', [$id]);
        $db->run('UPDATE ct_candidates SET id_file_id = NULL, nik_enc = NULL, nik_last4 = NULL, original_enc = NULL, updated_at = UTC_TIMESTAMP() WHERE contract_id = ?', [$id]);
        if ($k !== null && $k['id_file_id'] !== null) {
            $files->erase((int) $k['id_file_id']);
        }
        if ($c['status'] !== 'completed') {
            $db->run('DELETE FROM ct_candidates WHERE contract_id = ?', [$id]);
            $db->run('DELETE FROM ct_documents WHERE contract_id = ?', [$id]);
            $db->run('UPDATE ct_contracts SET candidate_phone = NULL WHERE id = ?', [$id]);
            $db->run('DELETE s FROM ct_sessions s JOIN ct_links l ON l.id = s.link_id WHERE l.contract_id = ?', [$id]);
        }
        $db->run('UPDATE ct_contracts SET purged_at = UTC_TIMESTAMP() WHERE id = ?', [$id]);
        $audit->contract('identity.purged', $c);
    }
}
