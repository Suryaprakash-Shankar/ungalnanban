<?php
declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use PDO;
use Throwable;

/**
 * AuditLogger records admin actions in `audit_logs` while scrubbing any sensitive fields.
 */
final class AuditLogger
{
    private const FORBIDDEN_KEYS = [
        'password',
        'password_hash',
        'new_password',
        'confirm_password',
        'otp',
        'otp_hash',
        'token',
        'token_hash',
        'csrf_token',
        'secret',
        'api_key',
    ];

    /**
     * Record an admin action safely.
     *
     * @param array<string, mixed> $metadata
     */
    public static function logAdminAction(
        ?int $adminId,
        string $action,
        string $module,
        string|int|null $recordId = null,
        array $metadata = []
    ): void {
        try {
            $pdo = Database::getConnection();
            $safeMeta = self::scrubMetadata($metadata);

            $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
            $ua = isset($_SERVER['HTTP_USER_AGENT'])
                ? mb_substr((string) $_SERVER['HTTP_USER_AGENT'], 0, 255, 'UTF-8')
                : null;

            $sql = 'INSERT INTO audit_logs (
                        actor_type,
                        actor_admin_id,
                        action,
                        module,
                        entity_type,
                        entity_id,
                        ip_address,
                        user_agent,
                        details_json
                    ) VALUES (
                        :actor_type,
                        :actor_admin_id,
                        :action,
                        :module,
                        :entity_type,
                        :entity_id,
                        :ip_address,
                        :user_agent,
                        :details_json
                    )';

            $stmt = $pdo->prepare($sql);
            $stmt->bindValue(':actor_type', 'admin', PDO::PARAM_STR);
            if ($adminId !== null && $adminId > 0) {
                $stmt->bindValue(':actor_admin_id', $adminId, PDO::PARAM_INT);
            } else {
                $stmt->bindValue(':actor_admin_id', null, PDO::PARAM_NULL);
            }
            $stmt->bindValue(':action', $action, PDO::PARAM_STR);
            $stmt->bindValue(':module', $module, PDO::PARAM_STR);
            $stmt->bindValue(':entity_type', $module, PDO::PARAM_STR);
            $stmt->bindValue(':entity_id', $recordId !== null ? (string) $recordId : null, PDO::PARAM_STR);
            $stmt->bindValue(':ip_address', $ip, PDO::PARAM_STR);
            $stmt->bindValue(':user_agent', $ua, PDO::PARAM_STR);
            $stmt->bindValue(
                ':details_json',
                $safeMeta !== [] ? json_encode($safeMeta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                PDO::PARAM_STR
            );
            $stmt->execute();
        } catch (Throwable) {
            // Never leak database details if logging encounters an error
        }
    }

    /**
     * Record a user action safely.
     *
     * @param array<string, mixed> $metadata
     */
    public static function logUserAction(
        ?int $userId,
        string $action,
        string $module,
        string|int|null $recordId = null,
        array $metadata = []
    ): void {
        try {
            $pdo = Database::getConnection();
            $safeMeta = self::scrubMetadata($metadata);

            $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
            $ua = isset($_SERVER['HTTP_USER_AGENT'])
                ? mb_substr((string) $_SERVER['HTTP_USER_AGENT'], 0, 255, 'UTF-8')
                : null;

            $sql = 'INSERT INTO audit_logs (
                        actor_type,
                        actor_user_id,
                        action,
                        module,
                        entity_type,
                        entity_id,
                        ip_address,
                        user_agent,
                        details_json
                    ) VALUES (
                        :actor_type,
                        :actor_user_id,
                        :action,
                        :module,
                        :entity_type,
                        :entity_id,
                        :ip_address,
                        :user_agent,
                        :details_json
                    )';

            $stmt = $pdo->prepare($sql);
            $stmt->bindValue(':actor_type', 'user', PDO::PARAM_STR);
            if ($userId !== null && $userId > 0) {
                $stmt->bindValue(':actor_user_id', $userId, PDO::PARAM_INT);
            } else {
                $stmt->bindValue(':actor_user_id', null, PDO::PARAM_NULL);
            }
            $stmt->bindValue(':action', $action, PDO::PARAM_STR);
            $stmt->bindValue(':module', $module, PDO::PARAM_STR);
            $stmt->bindValue(':entity_type', $module, PDO::PARAM_STR);
            $stmt->bindValue(':entity_id', $recordId !== null ? (string) $recordId : null, PDO::PARAM_STR);
            $stmt->bindValue(':ip_address', $ip, PDO::PARAM_STR);
            $stmt->bindValue(':user_agent', $ua, PDO::PARAM_STR);
            $stmt->bindValue(
                ':details_json',
                $safeMeta !== [] ? json_encode($safeMeta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                PDO::PARAM_STR
            );
            $stmt->execute();
        } catch (Throwable) {
            // Never leak database details if logging encounters an error
        }
    }

    /**
     * Recursively remove any password, OTP, token, or secret keys from metadata.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function scrubMetadata(array $data): array
    {
        $cleaned = [];
        foreach ($data as $key => $value) {
            $lowerKey = strtolower((string) $key);
            if (in_array($lowerKey, self::FORBIDDEN_KEYS, true)) {
                continue;
            }
            if (is_array($value)) {
                $cleaned[$key] = self::scrubMetadata($value);
            } elseif (is_scalar($value) || $value === null) {
                $cleaned[$key] = $value;
            }
        }
        return $cleaned;
    }
}
