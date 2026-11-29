<?php
declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use PDO;

/**
 * Database-backed rate limiter for protecting OTP and authentication endpoints.
 */
final class RateLimiter
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    /**
     * Check if a given key + action has exceeded maxAttempts within windowSeconds.
     */
    public function isRateLimited(string $key, string $action, int $maxAttempts, int $windowSeconds): bool
    {
        $normalizedKey = hash('sha256', strtolower(trim($key)));

        $sql = 'SELECT COUNT(*) AS cnt
                FROM auth_rate_limits
                WHERE rate_key = :rate_key
                  AND action = :action
                  AND created_at >= DATE_SUB(NOW(), INTERVAL :window SECOND)';
        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(':rate_key', $normalizedKey, PDO::PARAM_STR);
        $stmt->bindValue(':action', $action, PDO::PARAM_STR);
        $stmt->bindValue(':window', $windowSeconds, PDO::PARAM_INT);
        $stmt->execute();

        $count = (int) ($stmt->fetchColumn() ?: 0);
        return $count >= $maxAttempts;
    }

    /**
     * Record a rate-limited event.
     */
    public function record(string $key, string $action): void
    {
        $normalizedKey = hash('sha256', strtolower(trim($key)));

        $sql = 'INSERT INTO auth_rate_limits (rate_key, action, created_at)
                VALUES (:rate_key, :action, NOW())';
        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(':rate_key', $normalizedKey, PDO::PARAM_STR);
        $stmt->bindValue(':action', $action, PDO::PARAM_STR);
        $stmt->execute();
    }
}
