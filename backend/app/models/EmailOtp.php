<?php
declare(strict_types=1);

namespace App\Models;

use App\Config\Config;
use App\Config\Database;
use PDO;

/**
 * EmailOtp Model for cryptographically secure 6-digit OTP generation,
 * hashed storage, single-use verification, attempt limiting, and temporary
 * registration verification references.
 */
final class EmailOtp
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    /**
     * Generate a cryptographically secure 6-digit numeric OTP.
     */
    public static function generateSixDigitCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    /**
     * Check remaining resend cooldown seconds for an email address.
     */
    public function getRemainingCooldownSeconds(string $email, ?int $cooldownSeconds = null): int
    {
        $normalizedEmail = strtolower(trim($email));
        $cooldown = $cooldownSeconds ?? (int) Config::get('auth', 'otp_resend_cooldown_seconds', 60);

        $sql = 'SELECT TIMESTAMPDIFF(SECOND, created_at, NOW()) AS elapsed
                FROM email_otps
                WHERE email = :email
                ORDER BY id DESC
                LIMIT 1';
        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(':email', $normalizedEmail, PDO::PARAM_STR);
        $stmt->execute();

        $elapsed = $stmt->fetchColumn();
        if ($elapsed === false || $elapsed === null) {
            return 0;
        }

        $elapsedInt = (int) $elapsed;
        if ($elapsedInt < $cooldown) {
            return max(1, $cooldown - $elapsedInt);
        }

        return 0;
    }

    /**
     * Invalidate all previous active OTPs for an email and store a new hashed OTP.
     *
     * @return int The created OTP row ID.
     */
    public function createOtp(
        string $email,
        string $plainOtp,
        string $purpose = 'login_or_register',
        ?string $requestIp = null,
        ?string $userAgent = null
    ): int {
        $normalizedEmail = strtolower(trim($email));
        $expirySeconds = (int) Config::get('auth', 'otp_expiry_seconds', 300);
        $maxAttempts = (int) Config::get('auth', 'otp_max_attempts', 5);

        $otpHash = password_hash($plainOtp, PASSWORD_DEFAULT);

        // Invalidate previous unverified OTPs for this email
        $invalidateSql = 'UPDATE email_otps
                          SET is_invalidated = 1
                          WHERE email = :email
                            AND verified_at IS NULL
                            AND is_invalidated = 0';
        $invStmt = $this->db->prepare($invalidateSql);
        $invStmt->bindValue(':email', $normalizedEmail, PDO::PARAM_STR);
        $invStmt->execute();

        $insertSql = 'INSERT INTO email_otps (
                          email,
                          otp_hash,
                          purpose,
                          expires_at,
                          attempts,
                          max_attempts,
                          is_invalidated,
                          request_ip,
                          user_agent
                      ) VALUES (
                          :email,
                          :otp_hash,
                          :purpose,
                          DATE_ADD(NOW(), INTERVAL :expiry SECOND),
                          0,
                          :max_attempts,
                          0,
                          :request_ip,
                          :user_agent
                      )';

        $stmt = $this->db->prepare($insertSql);
        $stmt->bindValue(':email', $normalizedEmail, PDO::PARAM_STR);
        $stmt->bindValue(':otp_hash', $otpHash, PDO::PARAM_STR);
        $stmt->bindValue(':purpose', $purpose, PDO::PARAM_STR);
        $stmt->bindValue(':expiry', $expirySeconds, PDO::PARAM_INT);
        $stmt->bindValue(':max_attempts', $maxAttempts, PDO::PARAM_INT);
        $stmt->bindValue(':request_ip', $requestIp, PDO::PARAM_STR);
        $stmt->bindValue(':user_agent', $userAgent !== null ? mb_substr($userAgent, 0, 255, 'UTF-8') : null, PDO::PARAM_STR);
        $stmt->execute();

        return (int) $this->db->lastInsertId();
    }

    /**
     * Verify a submitted 6-digit OTP against the latest active OTP for the email.
     *
     * @return array{
     *     valid: bool,
     *     reason: string,
     *     message: string,
     *     otp_id?: int,
     *     remaining_attempts?: int
     * }
     */
    public function verifyOtp(string $email, string $submittedOtp): array
    {
        $normalizedEmail = strtolower(trim($email));

        $sql = 'SELECT id,
                       email,
                       otp_hash,
                       attempts,
                       max_attempts,
                       is_invalidated,
                       verified_at,
                       (expires_at <= NOW()) AS is_expired
                FROM email_otps
                WHERE email = :email
                ORDER BY id DESC
                LIMIT 1';

        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(':email', $normalizedEmail, PDO::PARAM_STR);
        $stmt->execute();

        $row = $stmt->fetch();

        if ($row === false) {
            return [
                'valid' => false,
                'reason' => 'not_found',
                'message' => 'Invalid or expired OTP. Please request a new code.',
            ];
        }

        $otpId = (int) $row['id'];
        $attempts = (int) $row['attempts'];
        $maxAttempts = (int) $row['max_attempts'];

        if ($row['verified_at'] !== null || (int) $row['is_invalidated'] === 1) {
            return [
                'valid' => false,
                'reason' => 'already_used_or_invalidated',
                'message' => 'This OTP has already been used or invalidated. Please request a new OTP.',
            ];
        }

        if ((int) $row['is_expired'] === 1) {
            $this->invalidateById($otpId);
            return [
                'valid' => false,
                'reason' => 'expired',
                'message' => 'This OTP has expired (valid for 5 minutes). Please request a new OTP.',
            ];
        }

        if ($attempts >= $maxAttempts) {
            $this->invalidateById($otpId);
            return [
                'valid' => false,
                'reason' => 'max_attempts',
                'message' => 'Maximum verification attempts (5) exceeded. Please request a new OTP.',
            ];
        }

        if (!password_verify($submittedOtp, (string) $row['otp_hash'])) {
            $newAttempts = $attempts + 1;
            $shouldInvalidate = ($newAttempts >= $maxAttempts) ? 1 : 0;

            $upd = $this->db->prepare(
                'UPDATE email_otps SET attempts = :attempts, is_invalidated = :inv WHERE id = :id'
            );
            $upd->bindValue(':attempts', $newAttempts, PDO::PARAM_INT);
            $upd->bindValue(':inv', $shouldInvalidate, PDO::PARAM_INT);
            $upd->bindValue(':id', $otpId, PDO::PARAM_INT);
            $upd->execute();

            $remaining = max(0, $maxAttempts - $newAttempts);

            if ($remaining === 0) {
                return [
                    'valid' => false,
                    'reason' => 'max_attempts',
                    'message' => 'Maximum verification attempts (5) reached. This OTP is now locked. Please request a new OTP.',
                    'remaining_attempts' => 0,
                ];
            }

            return [
                'valid' => false,
                'reason' => 'invalid_code',
                'message' => sprintf('Incorrect OTP code. You have %d attempt(s) remaining.', $remaining),
                'remaining_attempts' => $remaining,
            ];
        }

        // Valid OTP: Mark verified and single-use invalidated
        $markSql = 'UPDATE email_otps
                    SET verified_at = NOW(),
                        is_invalidated = 1,
                        attempts = attempts + 1
                    WHERE id = :id AND verified_at IS NULL';
        $markStmt = $this->db->prepare($markSql);
        $markStmt->bindValue(':id', $otpId, PDO::PARAM_INT);
        $markStmt->execute();

        return [
            'valid' => true,
            'reason' => 'verified',
            'message' => 'OTP verified successfully.',
            'otp_id' => $otpId,
        ];
    }

    /**
     * Create a short-lived, single-use verification_reference for new user registration.
     * Stores only the SHA-256 hash of the reference in the database.
     */
    public function createRegistrationReference(string $email, int $otpId, ?string $requestIp = null): string
    {
        $normalizedEmail = strtolower(trim($email));
        $expirySeconds = (int) Config::get('auth', 'registration_ref_expiry_seconds', 900);

        $rawReference = bin2hex(random_bytes(32));
        $referenceHash = hash('sha256', $rawReference);

        // Invalidate any previous unconsumed references for this email
        $invStmt = $this->db->prepare(
            'UPDATE registration_verifications SET consumed_at = NOW() WHERE email = :email AND consumed_at IS NULL'
        );
        $invStmt->bindValue(':email', $normalizedEmail, PDO::PARAM_STR);
        $invStmt->execute();

        $sql = 'INSERT INTO registration_verifications (
                    email,
                    reference_hash,
                    otp_id,
                    expires_at,
                    request_ip
                ) VALUES (
                    :email,
                    :reference_hash,
                    :otp_id,
                    DATE_ADD(NOW(), INTERVAL :expiry SECOND),
                    :request_ip
                )';
        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(':email', $normalizedEmail, PDO::PARAM_STR);
        $stmt->bindValue(':reference_hash', $referenceHash, PDO::PARAM_STR);
        $stmt->bindValue(':otp_id', $otpId, PDO::PARAM_INT);
        $stmt->bindValue(':expiry', $expirySeconds, PDO::PARAM_INT);
        $stmt->bindValue(':request_ip', $requestIp, PDO::PARAM_STR);
        $stmt->execute();

        return $rawReference;
    }

    /**
     * Validate a temporary registration reference without consuming it yet.
     *
     * @return array{id: int, email: string}|null
     */
    public function findValidRegistrationReference(string $rawReference): ?array
    {
        $trimmed = trim($rawReference);
        if ($trimmed === '' || strlen($trimmed) < 32) {
            return null;
        }

        $referenceHash = hash('sha256', $trimmed);

        $sql = 'SELECT id, email
                FROM registration_verifications
                WHERE reference_hash = :reference_hash
                  AND consumed_at IS NULL
                  AND expires_at > NOW()
                LIMIT 1';
        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(':reference_hash', $referenceHash, PDO::PARAM_STR);
        $stmt->execute();

        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'email' => (string) $row['email'],
        ];
    }

    /**
     * Mark a registration verification reference as consumed so it cannot be reused.
     */
    public function consumeRegistrationReference(int $referenceId): bool
    {
        $sql = 'UPDATE registration_verifications
                SET consumed_at = NOW()
                WHERE id = :id AND consumed_at IS NULL';
        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(':id', $referenceId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount() > 0;
    }

    public function invalidateById(int $otpId): void
    {
        $stmt = $this->db->prepare('UPDATE email_otps SET is_invalidated = 1 WHERE id = :id');
        $stmt->bindValue(':id', $otpId, PDO::PARAM_INT);
        $stmt->execute();
    }
}
