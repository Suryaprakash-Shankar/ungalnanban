<?php
declare(strict_types=1);

namespace App\Models;

use App\Config\Config;
use App\Config\Database;
use PDO;

/**
 * UserSession Model for managing hashed bearer authentication tokens.
 * Only SHA-256 hashes of tokens are stored in the database.
 */
final class UserSession
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    /**
     * Issue a new cryptographically secure session token for a user.
     * Returns the raw token ONCE; stores only its SHA-256 hash.
     */
    public function createSession(int $userId, ?string $ipAddress = null, ?string $userAgent = null): string
    {
        $ttlDays = (int) Config::get('auth', 'session_token_ttl_days', 30);
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);

        $sql = 'INSERT INTO user_sessions (
                    user_id,
                    token_hash,
                    ip_address,
                    user_agent,
                    expires_at,
                    last_used_at
                ) VALUES (
                    :user_id,
                    :token_hash,
                    :ip_address,
                    :user_agent,
                    DATE_ADD(NOW(), INTERVAL :ttl_days DAY),
                    NOW()
                )';

        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':token_hash', $tokenHash, PDO::PARAM_STR);
        $stmt->bindValue(':ip_address', $ipAddress, PDO::PARAM_STR);
        $stmt->bindValue(':user_agent', $userAgent !== null ? mb_substr($userAgent, 0, 255, 'UTF-8') : null, PDO::PARAM_STR);
        $stmt->bindValue(':ttl_days', $ttlDays, PDO::PARAM_INT);
        $stmt->execute();

        return $rawToken;
    }

    /**
     * Validate a raw bearer token and return the associated user ID if active.
     *
     * @return array{session_id: int, user_id: int}|null
     */
    public function findActiveSessionByToken(string $rawToken): ?array
    {
        $trimmed = trim($rawToken);
        if ($trimmed === '' || strlen($trimmed) < 32) {
            return null;
        }

        $tokenHash = hash('sha256', $trimmed);

        $sql = 'SELECT s.id AS session_id,
                       s.user_id,
                       u.account_status,
                       u.is_active
                FROM user_sessions s
                INNER JOIN users u ON u.id = s.user_id
                WHERE s.token_hash = :token_hash
                  AND s.revoked_at IS NULL
                  AND s.expires_at > NOW()
                LIMIT 1';

        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(':token_hash', $tokenHash, PDO::PARAM_STR);
        $stmt->execute();

        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        if ((string) $row['account_status'] !== 'active' || (int) $row['is_active'] !== 1) {
            return null;
        }

        $touchStmt = $this->db->prepare('UPDATE user_sessions SET last_used_at = NOW() WHERE id = :id');
        $touchStmt->bindValue(':id', (int) $row['session_id'], PDO::PARAM_INT);
        $touchStmt->execute();

        return [
            'session_id' => (int) $row['session_id'],
            'user_id' => (int) $row['user_id'],
        ];
    }

    /**
     * Revoke a session by raw token.
     */
    public function revokeByToken(string $rawToken): bool
    {
        $trimmed = trim($rawToken);
        if ($trimmed === '') {
            return false;
        }

        $tokenHash = hash('sha256', $trimmed);

        $sql = 'UPDATE user_sessions
                SET revoked_at = NOW()
                WHERE token_hash = :token_hash
                  AND revoked_at IS NULL';
        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(':token_hash', $tokenHash, PDO::PARAM_STR);
        $stmt->execute();

        return $stmt->rowCount() > 0;
    }
}
