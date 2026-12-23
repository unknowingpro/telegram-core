<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * Token-bucket rate limiter (GCRA) backed by the rate_limits table.
 *
 * A bucket allows a burst of $limit hits and then refills one hit every
 * ($windowSeconds / $limit) seconds. The bucket state is one "theoretical
 * arrival time" in milliseconds (rate_limits.next_at_ms) updated atomically in
 * a short transaction, so the limit holds across PHP workers and second
 * boundaries (no double burst at a fixed-window edge).
 */
class RateLimiter
{
    /**
     * Record a hit. Returns retry_after seconds when the bucket is over limit,
     * or null when the hit is allowed. Fails open when the storage is unavailable.
     */
    public static function hit(string $bucket, int $limit, int $windowSeconds, ?Database $db = null): ?int
    {
        if ($bucket === '' || $limit <= 0 || $windowSeconds <= 0) {
            return null;
        }
        $intervalMs = (int) ceil($windowSeconds * 1000 / $limit);
        $toleranceMs = $intervalMs * ($limit - 1);

        try {
            $db ??= Database::getInstance();
            return $db->transaction(static function (Database $db) use ($bucket, $intervalMs, $toleranceMs): ?int {
                $nowMs = (int) floor(microtime(true) * 1000);
                $row = $db->rawFetch('SELECT next_at_ms FROM rate_limits WHERE bucket = ? FOR UPDATE', [$bucket]);
                if (!$row) {
                    $db->raw(
                        'INSERT INTO rate_limits (bucket, hits, window_start, next_at_ms) VALUES (?, 1, ?, ?)',
                        [$bucket, intdiv($nowMs, 1000), $nowMs + $intervalMs]
                    );
                    return null;
                }
                // Theoretical arrival time of the next hit; idle buckets never fall behind "now".
                $tat = max((int) $row['next_at_ms'], $nowMs);
                $allowAt = $tat - $toleranceMs;
                if ($nowMs < $allowAt) {
                    return max(1, (int) ceil(($allowAt - $nowMs) / 1000));
                }
                $db->raw(
                    'UPDATE rate_limits SET next_at_ms = ?, hits = hits + 1, window_start = ? WHERE bucket = ?',
                    [$tat + $intervalMs, intdiv($nowMs, 1000), $bucket]
                );
                return null;
            });
        } catch (\Throwable) {
            return null; // never take the API down because the limiter storage failed
        }
    }
}
