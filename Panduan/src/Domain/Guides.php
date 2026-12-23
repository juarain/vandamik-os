<?php

declare(strict_types=1);

namespace VanDamik\Panduan\Domain;

use VanDamik\Panduan\Auth\Actor;
use VanDamik\Panduan\Core\ApiException;
use VanDamik\Panduan\Core\Audit;
use VanDamik\Panduan\Core\Db;
use VanDamik\Panduan\Core\Input;

/**
 * The library: short guides in numbered steps, each step with one picture.
 * Built-in guides come from database/guides.json; what an Admin changed is never overwritten by an update.
 */
final class Guides
{
    /** topic => [label, icon, hint] in the order shown */
    public const TOPICS = [
        'masuk' => ['Masuk & akun', 'user', 'Login, ganti password, foto profil'],
        'absen' => ['Absen & tugas', 'clock', 'Absen masuk, laporan toko, gaji'],
        'kasir' => ['Kasir (POS)', 'cart', 'Buka shift, jual, tutup shift'],
        'stok' => ['Stok barang', 'box', 'Barang datang, hitung, lapor'],
        'beli' => ['Belanja bahan', 'truck', 'Catat pembelian dan nota'],
        'kas' => ['Uang & laporan', 'wallet', 'Cashflow dan laporan usaha'],
        'kelola' => ['Untuk Admin', 'settings', 'Atur aplikasi dan karyawan'],
        'lain' => ['Lainnya', 'book', 'Aturan toko, resep, dan lain-lain'],
    ];
    public const MAX_STEPS = 30;
    private const PHOTO = '/^(b:[a-z0-9][a-z0-9-]{1,60}|p:[1-9][0-9]{0,11})$/';

    /** @var array<string, mixed>|null */
    private static ?array $library = null;

    public function __construct(private readonly Db $db, private readonly Actor $actor, private readonly Audit $audit)
    {
    }

    // ------------------------------------------------------------------ built-in content

    /** @return array{version: string, guides: list<array<string, mixed>>} */
    public static function library(): array
    {
        if (self::$library === null) {
            $raw = (string) @file_get_contents(KB_ROOT . '/database/guides.json');
            $data = json_decode($raw, true);
            self::$library = ['version' => substr(md5($raw), 0, 10), 'guides' => is_array($data['guides'] ?? null) ? $data['guides'] : []];
        }

        return self::$library;
    }

    /** Puts new or improved built-in guides in the database, once per version of the file. */
    public static function sync(Db $db, string $storage, string $databaseName): void
    {
        $lib = self::library();
        $flag = rtrim($storage, '/\\') . '/cache/guides-' . $lib['version'] . '-' . substr(md5($databaseName), 0, 8) . '.ok';
        if ($lib['guides'] === [] || !$db->isConfigured() || is_file($flag)) {
            return;
        }
        try {
            $sort = 0;
            foreach ($lib['guides'] as $g) {
                $sort += 10;
                $db->run(
                    'INSERT INTO kb_articles (builtin_key, topic, audience, title, summary, steps, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE sort_order = VALUES(sort_order),
                       topic = IF(is_edited = 1, topic, VALUES(topic)), audience = IF(is_edited = 1, audience, VALUES(audience)),
                       title = IF(is_edited = 1, title, VALUES(title)), summary = IF(is_edited = 1, summary, VALUES(summary)),
                       steps = IF(is_edited = 1, steps, VALUES(steps))',
                    [$g['key'], $g['topic'], $g['audience'] ?? 'all', $g['title'], $g['summary'] ?? null, self::encode($g['steps']), $sort]
                );
            }
            $keys = array_column($lib['guides'], 'key');
            $in = implode(',', array_fill(0, count($keys), '?'));
            $db->run("DELETE FROM kb_articles WHERE builtin_key IS NOT NULL AND is_edited = 0 AND builtin_key NOT IN ($in)", $keys);
            @file_put_contents($flag, gmdate('c') . "\n");
        } catch (\PDOException $e) {
            error_log('VanDamik Panduan: built-in guides could not be stored: ' . $e->getMessage());
        }
    }

    // ------------------------------------------------------------------ reading

    /** Everything this person may read, without the steps. Managers also get hidden guides and how many people read each one. */
    public function list(): array
    {
        $this->actor->require('guides.read', 'Anda tidak memiliki izin membaca panduan.');
        $manage = $this->actor->can('guides.manage');
        $rows = $this->db->all(
            'SELECT a.*, (SELECT r.read_at FROM kb_reads r WHERE r.article_id = a.id AND r.user_id = ?) AS my_read,
                    (SELECT COUNT(*) FROM kb_reads r WHERE r.article_id = a.id) AS readers
             FROM kb_articles a ' . ($manage ? '' : "WHERE a.status = 'published' AND a.audience = 'all' ") . 'ORDER BY a.sort_order, a.id',
            [$this->actor->userId]
        );
        $topics = [];
        foreach (self::TOPICS as $key => [$label, $icon, $hint]) {
            $topics[] = ['key' => $key, 'label' => $label, 'icon' => $icon, 'hint' => $hint];
        }

        return ['topics' => $topics, 'guides' => array_map(function (array $a) use ($manage): array {
            $steps = self::decode((string) $a['steps']);

            return self::head($a) + ['step_count' => count($steps), 'readers' => $manage ? (int) $a['readers'] : null,
                // plain words of the steps, so the search also finds a guide by what it explains
                'words' => mb_strtolower(implode(' ', array_column($steps, 'text')))];
        }, $rows)];
    }

    public function get(int $id): array
    {
        $this->actor->require('guides.read', 'Anda tidak memiliki izin membaca panduan.');
        $a = $this->db->one('SELECT a.*, (SELECT r.read_at FROM kb_reads r WHERE r.article_id = a.id AND r.user_id = ?) AS my_read FROM kb_articles a WHERE a.id = ?', [$this->actor->userId, $id]);
        if ($a === null || (!$this->actor->can('guides.manage') && ($a['status'] !== 'published' || $a['audience'] !== 'all'))) {
            throw ApiException::notFound('Panduan tidak ditemukan.');
        }

        return self::head($a) + ['steps' => array_map(static fn (array $s): array => $s + ['src' => self::src($s['photo'])], self::decode((string) $a['steps']))];
    }

    /** "Saya sudah paham". */
    public function markRead(int $id): array
    {
        $this->get($id);
        $this->db->run('INSERT INTO kb_reads (article_id, user_id, user_name) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE user_name = VALUES(user_name)', [$id, $this->actor->userId, $this->actor->name]);

        return ['read' => true];
    }

    /** Who understood this guide, and which employees with access have not opened it yet. */
    public function readers(int $id, string $moduleKey): array
    {
        $this->actor->require('guides.manage', 'Hanya Owner/Admin yang dapat melihat ini.');
        $this->get($id);
        $read = $this->db->all('SELECT user_id, user_name, read_at FROM kb_reads WHERE article_id = ? ORDER BY read_at DESC', [$id]);
        $missing = [];
        try {
            $missing = $this->db->all(
                "SELECT u.full_name AS name FROM app_users u JOIN roles ro ON ro.id = u.role_id JOIN user_module_permissions p ON p.user_id = u.id JOIN modules m ON m.id = p.module_id AND m.module_key = ?
                 WHERE u.status = 'active' AND ro.role_key = 'staff' AND NOT EXISTS (SELECT 1 FROM kb_reads r WHERE r.article_id = ? AND r.user_id = u.id) ORDER BY u.full_name",
                [$moduleKey, $id]
            );
        } catch (\PDOException) {
            // Portal tables not readable: only show who did read it.
        }

        return ['read' => array_map(static fn (array $r): array => ['name' => $r['user_name'], 'read_at' => $r['read_at']], $read), 'not_yet' => array_column($missing, 'name')];
    }

    // ------------------------------------------------------------------ writing (Owner/Admin)

    public function save(array $data, ?int $id = null): array
    {
        $this->actor->require('guides.manage', 'Hanya Owner/Admin yang dapat menulis panduan.');
        $old = $id !== null ? $this->row($id) : null;
        $in = new Input($data);
        $title = $in->str('title', 120, true, 'Judul');
        $summary = $in->str('summary', 255, false, 'Penjelasan singkat');
        $topic = $in->enum('topic', array_keys(self::TOPICS), null, 'Topik');
        $audience = $in->enum('audience', ['all', 'admin'], 'all', 'Untuk siapa');
        $again = $in->bool('read_again');
        $steps = [];
        $raw = is_array($data['steps'] ?? null) ? array_values($data['steps']) : [];
        if ($raw === [] || count($raw) > self::MAX_STEPS) {
            $in->error('steps', $raw === [] ? 'Tulis minimal satu langkah.' : 'Maksimal ' . self::MAX_STEPS . ' langkah.');
        } else {
            foreach ($raw as $i => $s) {
                $one = new Input(is_array($s) ? $s : []);
                $text = $one->str('text', 500, false, 'Langkah');
                $tip = $one->str('tip', 300, false, 'Catatan');
                $photo = is_array($s) && is_string($s['photo'] ?? null) && $s['photo'] !== '' ? $s['photo'] : null;
                if (!$one->ok()) {
                    $in->error("steps.$i", 'Tulisan terlalu panjang (langkah paling banyak 500 huruf, catatan 300).');
                } elseif ($text === null) {
                    $in->error("steps.$i", 'Tulis apa yang harus dilakukan.');
                } elseif ($photo !== null && !$this->photoExists($photo)) {
                    $in->error("steps.$i", 'Gambar tidak ditemukan. Pilih ulang gambarnya.');
                }
                $steps[] = ['text' => $text, 'tip' => $tip, 'photo' => $photo];
            }
        }
        $in->done();
        $id = $this->db->transaction(function () use ($id, $old, $title, $summary, $topic, $audience, $steps, $again): int {
            if ($old === null) {
                $sort = (int) $this->db->scalar('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM kb_articles');
                $id = $this->db->insert(
                    'INSERT INTO kb_articles (topic, audience, title, summary, steps, sort_order, created_by_name, updated_by_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [$topic, $audience, $title, $summary, self::encode($steps), max(1000, $sort), $this->actor->name, $this->actor->name]
                );
                $this->audit->record('guide.created', 'guide', $id, $title);

                return $id;
            }
            $this->db->run(
                'UPDATE kb_articles SET topic = ?, audience = ?, title = ?, summary = ?, steps = ?, is_edited = ?, updated_by_name = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?',
                [$topic, $audience, $title, $summary, self::encode($steps), $old['builtin_key'] !== null ? 1 : 0, $this->actor->name, $id]
            );
            if ($again) {
                $this->db->run('DELETE FROM kb_reads WHERE article_id = ?', [$id]);
            }
            $this->audit->record('guide.updated', 'guide', $id, $title, $again ? ['read_again' => true] : []);

            return (int) $id;
        });

        return $this->get($id);
    }

    public function setStatus(int $id, array $data): array
    {
        $this->actor->require('guides.manage', 'Hanya Owner/Admin yang dapat menyembunyikan panduan.');
        $a = $this->row($id);
        $in = new Input($data);
        $status = $in->enum('status', ['published', 'hidden'], null, 'Status');
        $in->done();
        if ($a['status'] !== $status) {
            $this->db->run('UPDATE kb_articles SET status = ? WHERE id = ?', [$status, $id]);
            $this->audit->record($status === 'hidden' ? 'guide.hidden' : 'guide.shown', 'guide', $id, (string) $a['title']);
        }

        return $this->get($id);
    }

    /** A changed built-in guide goes back to the original text and pictures. */
    public function restore(int $id): array
    {
        $this->actor->require('guides.manage', 'Hanya Owner/Admin yang dapat mengembalikan panduan.');
        $a = $this->row($id);
        $g = null;
        foreach (self::library()['guides'] as $x) {
            $g = $x['key'] === $a['builtin_key'] ? $x : $g;
        }
        if ($g === null) {
            throw ApiException::conflict('Panduan ini bukan panduan bawaan.', 'not_builtin');
        }
        $this->db->run(
            'UPDATE kb_articles SET topic = ?, audience = ?, title = ?, summary = ?, steps = ?, is_edited = 0, updated_by_name = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?',
            [$g['topic'], $g['audience'] ?? 'all', $g['title'], $g['summary'] ?? null, self::encode($g['steps']), $id]
        );
        $this->audit->record('guide.restored', 'guide', $id, (string) $g['title']);

        return $this->get($id);
    }

    public function delete(int $id): array
    {
        $this->actor->require('guides.manage', 'Hanya Owner/Admin yang dapat menghapus panduan.');
        $a = $this->row($id);
        if ($a['builtin_key'] !== null) {
            throw ApiException::conflict('Panduan bawaan tidak bisa dihapus. Sembunyikan saja.', 'builtin');
        }
        $this->db->run('DELETE FROM kb_articles WHERE id = ?', [$id]);
        $this->audit->record('guide.deleted', 'guide', $id, (string) $a['title']);

        return ['deleted' => true];
    }

    // ------------------------------------------------------------------ helpers

    private function row(int $id): array
    {
        return $this->db->one('SELECT * FROM kb_articles WHERE id = ?', [$id]) ?? throw ApiException::notFound('Panduan tidak ditemukan.');
    }

    private function photoExists(string $ref): bool
    {
        if (preg_match(self::PHOTO, $ref) !== 1) {
            return false;
        }
        if ($ref[0] === 'p') {
            return (int) $this->db->scalar('SELECT COUNT(*) FROM kb_photos WHERE id = ?', [(int) substr($ref, 2)]) === 1;
        }
        foreach (self::library()['guides'] as $g) {
            if (in_array($ref, array_column($g['steps'], 'photo'), true)) {
                return true;
            }
        }

        return false;
    }

    /** Where the browser finds the picture: a static file of the app, or the API. */
    private static function src(?string $ref): ?array
    {
        return match (true) {
            $ref === null => null,
            $ref[0] === 'b' => ['file' => 'assets/guides/' . substr($ref, 2) . '.webp?v=' . self::library()['version'], 'focus' => self::focus($ref)],
            default => ['api' => 'photos/' . substr($ref, 2)],
        };
    }

    /** Height (0–100 %) of the button to press in a built-in picture: small screens show that part. */
    private static function focus(string $ref): int
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            foreach (self::library()['guides'] as $g) {
                foreach ($g['steps'] as $s) {
                    if (($s['photo'] ?? null) !== null) {
                        $map[$s['photo']] = (int) ($s['focus'] ?? 0);
                    }
                }
            }
        }

        return $map[$ref] ?? 0;
    }

    private static function head(array $a): array
    {
        return [
            'id' => (int) $a['id'], 'topic' => $a['topic'], 'audience' => $a['audience'], 'title' => $a['title'], 'summary' => $a['summary'],
            'status' => $a['status'], 'builtin' => $a['builtin_key'] !== null, 'edited' => (bool) $a['is_edited'], 'read' => $a['my_read'] !== null,
            'updated_at' => $a['updated_at'], 'updated_by_name' => $a['updated_by_name'],
        ];
    }

    private static function encode(array $steps): string
    {
        return json_encode(array_map(static fn (array $s): array => ['text' => $s['text'], 'tip' => $s['tip'] ?? null, 'photo' => $s['photo'] ?? null], $steps), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @return list<array{text: string, tip: ?string, photo: ?string}> */
    private static function decode(string $json): array
    {
        $v = json_decode($json, true);

        return is_array($v) ? $v : [];
    }
}
