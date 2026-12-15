<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Fixed-window rate limiter stored in MySQL (works on shared hosting, no Redis).
 */
final class RateLimiter
{
    /** Returns true if the request is allowed. */
    public static function hit(string $bucket, int $limit, int $windowSeconds): bool
    {
        $pdo = Database::pdo();
        $now = time();
        $windowStart = $now - ($now % $windowSeconds);
        $key = substr(hash('sha256', $bucket), 0, 64);

        $stmt = $pdo->prepare(
            'INSERT INTO rate_limits (bucket, window_start, hits) VALUES (?, ?, 1)
             ON DUPLICATE KEY UPDATE
                hits = IF(window_start = VALUES(window_start), hits + 1, 1),
                window_start = VALUES(window_start)'
        );
        $stmt->execute([$key, $windowStart]);

        $row = $pdo->prepare('SELECT hits FROM rate_limits WHERE bucket = ?');
        $row->execute([$key]);
        return (int) $row->fetchColumn() <= $limit;
    }

    /** Current hits in the active window, without counting a new hit. */
    public static function count(string $bucket, int $windowSeconds): int
    {
        $now = time();
        $windowStart = $now - ($now % $windowSeconds);
        $stmt = Database::pdo()->prepare('SELECT hits FROM rate_limits WHERE bucket = ? AND window_start = ?');
        $stmt->execute([substr(hash('sha256', $bucket), 0, 64), $windowStart]);
        return (int) $stmt->fetchColumn();
    }

    public static function clear(string $bucket): void
    {
        $key = substr(hash('sha256', $bucket), 0, 64);
        Database::pdo()->prepare('DELETE FROM rate_limits WHERE bucket = ?')->execute([$key]);
    }
}
