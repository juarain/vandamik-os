<?php

declare(strict_types=1);

namespace VanDamik\StockInput\Core;

/**
 * Fixed-window rate limiter stored in small files under storage/ratelimit.
 *
 * The API runs on a single shared-hosting server, so a local file store is
 * both faster and simpler than a remote Redis here. (Redis is used on the
 * Vercel side, where many short-lived functions need one shared counter.)
 */
final class RateLimiter
{
    public function __construct(
        private readonly string $directory,
        private readonly bool $enabled = true,
    ) {
    }

    /** Counts one hit. Returns seconds until retry when the limit is exceeded, or 0 when allowed. */
    public function hit(string $bucket, int $limit, int $windowSeconds): int
    {
        return $this->update($bucket, $limit, $windowSeconds, true);
    }

    /** Checks a bucket without counting a hit. */
    public function exceeded(string $bucket, int $limit, int $windowSeconds): int
    {
        return $this->update($bucket, $limit, $windowSeconds, false);
    }

    private function update(string $bucket, int $limit, int $windowSeconds, bool $increment): int
    {
        if (!$this->enabled || $limit <= 0) {
            return 0;
        }
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0750, true)) {
            return 0; // fail open: never lock everyone out because of a disk problem
        }

        $now = time();
        $windowStart = $now - ($now % $windowSeconds);
        $file = $this->directory . '/' . hash('sha256', $bucket) . '.json';

        $handle = @fopen($file, 'c+');
        if ($handle === false) {
            return 0;
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                return 0;
            }
            $data = json_decode((string) stream_get_contents($handle), true);
            $count = (is_array($data) && ($data['w'] ?? null) === $windowStart) ? (int) ($data['c'] ?? 0) : 0;

            if ($increment) {
                $count++;
                ftruncate($handle, 0);
                rewind($handle);
                fwrite($handle, (string) json_encode(['w' => $windowStart, 'c' => $count]));
                fflush($handle);
            }
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }

        if (random_int(1, 500) === 1) {
            $this->collectGarbage($now);
        }

        $exceeded = $increment ? $count > $limit : $count >= $limit;

        return $exceeded ? max(1, $windowStart + $windowSeconds - $now) : 0;
    }

    private function collectGarbage(int $now): void
    {
        foreach (glob($this->directory . '/*.json') ?: [] as $file) {
            if (@filemtime($file) < $now - 86400) {
                @unlink($file);
            }
        }
    }
}
