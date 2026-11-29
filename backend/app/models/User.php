<?php
declare(strict_types=1);

namespace App\Models;

use App\Config\Database;
use PDO;
use Throwable;

/**
 * User Model for OTP authentication, registration, profile retrieval, and Admin statistics.
 */
final class User
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    /**
     * Find user by email address.
     *
     * @return array<string, mixed>|null
     */
    public function findByEmail(string $email): ?array
    {
        $normalizedEmail = strtolower(trim($email));

        $sql = 'SELECT u.id,
                       u.full_name,
                       u.email,
                       u.email_verified_at,
                       u.mobile_number,
                       u.district_id,
                       u.preferred_language,
                       u.account_status,
                       u.is_email_verified,
                       u.is_active,
                       u.last_login_at,
                       u.created_at,
                       u.updated_at,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta
                FROM users u
                LEFT JOIN districts d ON d.id = u.district_id
                WHERE LOWER(u.email) = :email
                LIMIT 1';

        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(':email', $normalizedEmail, PDO::PARAM_STR);
        $stmt->execute();

        $row = $stmt->fetch();
        return $row !== false ? $this->formatUserProfile($row) : null;
    }

    /**
     * Find user by ID.
     *
     * @return array<string, mixed>|null
     */
    public function findById(int $userId): ?array
    {
        $sql = 'SELECT u.id,
                       u.full_name,
                       u.email,
                       u.email_verified_at,
                       u.mobile_number,
                       u.district_id,
                       u.preferred_language,
                       u.account_status,
                       u.is_email_verified,
                       u.is_active,
                       u.last_login_at,
                       u.created_at,
                       u.updated_at,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta
                FROM users u
                LEFT JOIN districts d ON d.id = u.district_id
                WHERE u.id = :id
                LIMIT 1';

        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
        $stmt->execute();

        $row = $stmt->fetch();
        return $row !== false ? $this->formatUserProfile($row) : null;
    }

    /**
     * Create a new verified user and initialize user_settings atomically.
     *
     * @param array{
     *     full_name: string,
     *     email: string,
     *     mobile_number: ?string,
     *     district_id: int,
     *     preferred_language: string
     * } $data
     * @return array<string, mixed>
     */
    public function createVerifiedUser(array $data): array
    {
        $normalizedEmail = strtolower(trim($data['email']));
        $mobile = ($data['mobile_number'] !== null && trim($data['mobile_number']) !== '')
            ? trim($data['mobile_number'])
            : null;
        $lang = ($data['preferred_language'] === 'en') ? 'en' : 'ta';
        $districtId = (int) $data['district_id'];

        $this->db->beginTransaction();

        try {
            $sql = 'INSERT INTO users (
                        full_name,
                        email,
                        email_verified_at,
                        mobile_number,
                        phone,
                        district_id,
                        preferred_language,
                        account_status,
                        is_email_verified,
                        is_active,
                        last_login_at
                    ) VALUES (
                        :full_name,
                        :email,
                        NOW(),
                        :mobile_number,
                        :phone,
                        :district_id,
                        :preferred_language,
                        :account_status,
                        1,
                        1,
                        NOW()
                    )';

            $stmt = $this->db->prepare($sql);
            $stmt->bindValue(':full_name', trim($data['full_name']), PDO::PARAM_STR);
            $stmt->bindValue(':email', $normalizedEmail, PDO::PARAM_STR);
            if ($mobile !== null) {
                $stmt->bindValue(':mobile_number', $mobile, PDO::PARAM_STR);
                $stmt->bindValue(':phone', $mobile, PDO::PARAM_STR);
            } else {
                $stmt->bindValue(':mobile_number', null, PDO::PARAM_NULL);
                $stmt->bindValue(':phone', null, PDO::PARAM_NULL);
            }
            $stmt->bindValue(':district_id', $districtId, PDO::PARAM_INT);
            $stmt->bindValue(':preferred_language', $lang, PDO::PARAM_STR);
            $stmt->bindValue(':account_status', 'active', PDO::PARAM_STR);
            $stmt->execute();

            $userId = (int) $this->db->lastInsertId();

            $settingsSql = 'INSERT INTO user_settings (
                                user_id,
                                preferred_language,
                                theme_preference,
                                voice_alerts_enabled,
                                drowsiness_alerts_enabled,
                                weather_notifications,
                                market_notifications
                            ) VALUES (
                                :user_id,
                                :preferred_language,
                                :theme,
                                1,
                                1,
                                1,
                                1
                            )';
            $settingsStmt = $this->db->prepare($settingsSql);
            $settingsStmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $settingsStmt->bindValue(':preferred_language', $lang, PDO::PARAM_STR);
            $settingsStmt->bindValue(':theme', 'dark', PDO::PARAM_STR);
            $settingsStmt->execute();

            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        $created = $this->findById($userId);
        if ($created === null) {
            throw new \RuntimeException('Failed to load newly created user record.', 500);
        }

        return $created;
    }

    /**
     * Update login timestamp and ensure email_verified_at is populated.
     */
    public function recordSuccessfulLogin(int $userId): void
    {
        $sql = 'UPDATE users
                SET last_login_at = NOW(),
                    is_email_verified = 1,
                    email_verified_at = COALESCE(email_verified_at, NOW())
                WHERE id = :id';
        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
        $stmt->execute();
    }

    /**
     * Get summary statistics for the Admin Dashboard.
     *
     * @return array{total_users: int, verified_users: int, new_registrations: int, active_users: int}
     */
    public function getAdminStats(): array
    {
        $sql = "SELECT
                    COUNT(*) AS total_users,
                    SUM(CASE WHEN email_verified_at IS NOT NULL OR is_email_verified = 1 THEN 1 ELSE 0 END) AS verified_users,
                    SUM(CASE WHEN created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) THEN 1 ELSE 0 END) AS new_registrations,
                    SUM(CASE WHEN account_status = 'active' AND is_active = 1 THEN 1 ELSE 0 END) AS active_users
                FROM users";
        $stmt = $this->db->query($sql);
        $row = $stmt !== false ? $stmt->fetch() : false;

        return [
            'total_users' => (int) ($row['total_users'] ?? 0),
            'verified_users' => (int) ($row['verified_users'] ?? 0),
            'new_registrations' => (int) ($row['new_registrations'] ?? 0),
            'active_users' => (int) ($row['active_users'] ?? 0),
        ];
    }

    /**
     * Fetch user list for Admin User Management (never exposes OTPs or tokens).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAdminUserList(int $limit = 100): array
    {
        $sql = 'SELECT u.id,
                       u.full_name,
                       u.email,
                       u.email_verified_at,
                       u.is_email_verified,
                       u.mobile_number,
                       u.preferred_language,
                       u.account_status,
                       u.created_at,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta
                FROM users u
                LEFT JOIN districts d ON d.id = u.district_id
                ORDER BY u.created_at DESC
                LIMIT :limit';
        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /**
     * Format database row into clean API user profile object.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatUserProfile(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'full_name' => (string) $row['full_name'],
            'email' => (string) $row['email'],
            'email_verified_at' => $row['email_verified_at'] !== null ? (string) $row['email_verified_at'] : null,
            'mobile_number' => $row['mobile_number'] !== null ? (string) $row['mobile_number'] : '',
            'district_id' => $row['district_id'] !== null ? (int) $row['district_id'] : null,
            'district_name_en' => $row['district_name_en'] !== null ? (string) $row['district_name_en'] : null,
            'district_name_ta' => $row['district_name_ta'] !== null ? (string) $row['district_name_ta'] : null,
            'preferred_language' => (string) ($row['preferred_language'] ?? 'ta'),
            'account_status' => (string) ($row['account_status'] ?? 'active'),
            'created_at' => (string) $row['created_at'],
        ];
    }
}
