<?php
namespace App\Core;

// Counts hits per bucket in a sliding window, in the database (so it works across PHP processes and servers).
// Buckets include the firm id wherever the limit is per firm, so one firm's traffic never uses up another's allowance.
class RateLimit {
    // Records one hit and throws a 429 when the bucket has more than $max hits in the last $seconds.
    public static function hit(string $bucket, int $max, int $seconds): void {
        $pdo = Db::pdo();
        $now = Clock::instant()->getTimestamp();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM rate_hit WHERE bucket = ? AND at > ?');
        $stmt->execute([$bucket, $now - $seconds]);
        if ((int) $stmt->fetchColumn() >= $max) {
            throw new ApiException(429, 'Too many requests. Wait a little and try again.');
        }
        $pdo->prepare('INSERT INTO rate_hit (bucket, at) VALUES (?, ?)')->execute([$bucket, $now]);
        if (random_int(1, 200) === 1) {
            $pdo->prepare('DELETE FROM rate_hit WHERE at < ?')->execute([$now - 7200]);
        }
    }
}
