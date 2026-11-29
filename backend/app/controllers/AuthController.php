<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Config\Config;
use App\Config\Database;
use App\Middleware\AuthMiddleware;
use App\Models\EmailOtp;
use App\Models\User;
use App\Models\UserSession;
use App\Services\MailService;
use App\Services\RateLimiter;
use App\Services\Response;
use App\Services\Validator;
use PDO;
use RuntimeException;

/**
 * AuthController implementing Phase 2 Email OTP Authentication & User Registration.
 */
final class AuthController
{
    private RateLimiter $rateLimiter;
    private EmailOtp $otpModel;
    private User $userModel;
    private UserSession $sessionModel;
    private MailService $mailService;

    public function __construct()
    {
        $this->rateLimiter = new RateLimiter();
        $this->otpModel = new EmailOtp();
        $this->userModel = new User();
        $this->sessionModel = new UserSession();
        $this->mailService = new MailService();
    }

    /**
     * POST /api/auth/request-otp
     */
    public function requestOtp(): never
    {
        $this->handleOtpIssue(false);
    }

    /**
     * POST /api/auth/resend-otp
     */
    public function resendOtp(): never
    {
        $this->handleOtpIssue(true);
    }

    /**
     * Shared logic for issuing or resending a 6-digit Email OTP.
     */
    private function handleOtpIssue(bool $isResend): never
    {
        $body = Validator::getJsonBody();
        $rawEmail = isset($body['email']) && is_string($body['email']) ? trim($body['email']) : '';
        $email = strtolower($rawEmail);

        if ($email === '' || !Validator::validateEmail($email)) {
            Response::error('Please enter a valid email address.', 422, [
                'email' => 'A valid email address is required.',
            ]);
        }

        $clientIp = $this->getClientIp();
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? null;

        // 1. Check IP rate limit (max 15 OTP requests per IP per 15 minutes)
        if ($this->rateLimiter->isRateLimited('ip:' . $clientIp, 'otp_request', 15, 900)) {
            Response::error('Too many OTP requests from this network. Please wait 15 minutes and try again.', 429);
        }

        // 2. Check Email rate limit (max 5 OTP requests per email per 15 minutes)
        if ($this->rateLimiter->isRateLimited('email:' . $email, 'otp_request', 5, 900)) {
            Response::error('Too many OTP requests for this email address. Please wait 15 minutes before requesting another code.', 429);
        }

        // 3. Check 60-second resend cooldown per email
        $cooldownSeconds = (int) Config::get('auth', 'otp_resend_cooldown_seconds', 60);
        $remainingCooldown = $this->otpModel->getRemainingCooldownSeconds($email, $cooldownSeconds);
        if ($remainingCooldown > 0) {
            Response::json([
                'success' => false,
                'message' => sprintf('Please wait %d seconds before requesting another OTP.', $remainingCooldown),
                'retry_after_seconds' => $remainingCooldown,
            ], 429);
        }

        // 4. Generate cryptographically secure 6-digit OTP and store only its hash
        $plainOtp = EmailOtp::generateSixDigitCode();
        $otpId = $this->otpModel->createOtp($email, $plainOtp, 'login_or_register', $clientIp, $userAgent);

        // Record rate limit hit
        $this->rateLimiter->record('ip:' . $clientIp, 'otp_request');
        $this->rateLimiter->record('email:' . $email, 'otp_request');

        $expirySeconds = (int) Config::get('auth', 'otp_expiry_seconds', 300);
        $expiryMinutes = max(1, (int) round($expirySeconds / 60));

        // 5. Deliver OTP via configured SMTP (never pretend email was sent if SMTP is unconfigured)
        try {
            $this->mailService->sendOtpEmail($email, $plainOtp, $expiryMinutes);
        } catch (RuntimeException $e) {
            // Invalidate the OTP if email delivery failed so it isn't left dangling
            $this->otpModel->invalidateById($otpId);
            Response::error($e->getMessage(), 503);
        }

        // 6. Return generic success response without exposing the OTP
        Response::json([
            'success' => true,
            'message' => 'If the email can receive a code, an OTP has been sent.',
            'cooldown_seconds' => $cooldownSeconds,
            'expires_in_seconds' => $expirySeconds,
            'resent' => $isResend,
        ], 200);
    }

    /**
     * POST /api/auth/verify-otp
     */
    public function verifyOtp(): never
    {
        $body = Validator::getJsonBody();
        $rawEmail = isset($body['email']) && is_string($body['email']) ? trim($body['email']) : '';
        $email = strtolower($rawEmail);
        $otp = isset($body['otp']) && is_string($body['otp']) ? trim($body['otp']) : '';

        if ($email === '' || !Validator::validateEmail($email)) {
            Response::error('Please provide a valid email address.', 422, [
                'email' => 'A valid email address is required.',
            ]);
        }

        if (!preg_match('/^\d{6}$/', $otp)) {
            Response::error('OTP must be exactly 6 numeric digits.', 422, [
                'otp' => 'Enter a valid 6-digit numeric OTP code.',
            ]);
        }

        $clientIp = $this->getClientIp();
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? null;

        // Per-IP rate limit on verification attempts (max 20 per 15 minutes)
        if ($this->rateLimiter->isRateLimited('ip:' . $clientIp, 'otp_verify', 20, 900)) {
            Response::error('Too many verification attempts. Please wait 15 minutes and try again.', 429);
        }

        $this->rateLimiter->record('ip:' . $clientIp, 'otp_verify');

        $verification = $this->otpModel->verifyOtp($email, $otp);
        if (!$verification['valid']) {
            $statusCode = ($verification['reason'] === 'max_attempts') ? 429 : 400;
            $payload = [
                'success' => false,
                'message' => $verification['message'],
                'error_code' => $verification['reason'],
            ];
            if (isset($verification['remaining_attempts'])) {
                $payload['remaining_attempts'] = $verification['remaining_attempts'];
            }
            Response::json($payload, $statusCode);
        }

        $otpId = (int) $verification['otp_id'];

        // Check if an active user account already exists for this email
        $existingUser = $this->userModel->findByEmail($email);

        if ($existingUser !== null) {
            if ($existingUser['account_status'] !== 'active') {
                Response::error('This user account is currently suspended or inactive.', 403);
            }

            $this->userModel->recordSuccessfulLogin((int) $existingUser['id']);
            $updatedUser = $this->userModel->findById((int) $existingUser['id']) ?? $existingUser;

            // Issue bearer session token (raw token returned once; SHA-256 hash stored in DB)
            $rawToken = $this->sessionModel->createSession((int) $updatedUser['id'], $clientIp, $userAgent);

            Response::json([
                'success' => true,
                'requires_registration' => false,
                'user' => $updatedUser,
                'token' => $rawToken,
            ], 200);
        }

        // New user: issue a short-lived, single-use verification_reference
        $verificationRef = $this->otpModel->createRegistrationReference($email, $otpId, $clientIp);

        Response::json([
            'success' => true,
            'requires_registration' => true,
            'verification_reference' => $verificationRef,
            'email' => $email,
        ], 200);
    }

    /**
     * POST /api/auth/register
     */
    public function register(): never
    {
        $body = Validator::getJsonBody();

        $verificationReference = isset($body['verification_reference']) && is_string($body['verification_reference'])
            ? trim($body['verification_reference'])
            : '';
        $fullName = isset($body['full_name']) && is_string($body['full_name'])
            ? Validator::sanitizeString($body['full_name'], 120)
            : '';
        $mobileNumber = isset($body['mobile_number']) && is_string($body['mobile_number'])
            ? trim($body['mobile_number'])
            : '';
        $districtId = isset($body['district_id']) ? (int) $body['district_id'] : 0;
        $preferredLanguage = isset($body['preferred_language']) && is_string($body['preferred_language'])
            ? strtolower(trim($body['preferred_language']))
            : 'ta';
        $acceptedTerms = isset($body['accepted_terms']) && ($body['accepted_terms'] === true || $body['accepted_terms'] === 1 || $body['accepted_terms'] === 'true');

        $errors = [];

        if ($verificationReference === '' || strlen($verificationReference) < 32) {
            $errors['verification_reference'] = 'A valid email verification reference is required.';
        }

        if ($fullName === '' || mb_strlen($fullName, 'UTF-8') < 2) {
            $errors['full_name'] = 'Please enter your full name (at least 2 characters).';
        }

        if ($mobileNumber !== '' && !Validator::validatePhone($mobileNumber)) {
            $errors['mobile_number'] = 'Please enter a valid 10-digit Indian mobile number or leave it blank.';
        }

        if ($districtId <= 0 || !$this->districtExists($districtId)) {
            $errors['district_id'] = 'Please select a valid Tamil Nadu district.';
        }

        if (!in_array($preferredLanguage, ['ta', 'en'], true)) {
            $errors['preferred_language'] = 'Preferred language must be either "ta" (Tamil) or "en" (English).';
        }

        if (!$acceptedTerms) {
            $errors['accepted_terms'] = 'You must accept the Privacy Policy and Terms & Conditions to complete registration.';
        }

        if ($errors !== []) {
            Response::error('Please correct the highlighted registration fields.', 422, $errors);
        }

        // Verify the temporary registration reference
        $refRecord = $this->otpModel->findValidRegistrationReference($verificationReference);
        if ($refRecord === null) {
            Response::error('Your email verification session has expired or was already used. Please verify your email again.', 400);
        }

        $verifiedEmail = $refRecord['email'];

        // Prevent duplicate email registration
        if ($this->userModel->findByEmail($verifiedEmail) !== null) {
            $this->otpModel->consumeRegistrationReference($refRecord['id']);
            Response::error('An account with this email address is already registered. Please log in instead.', 409);
        }

        // Prevent duplicate phone number if provided
        if ($mobileNumber !== '' && $this->mobileNumberExists($mobileNumber)) {
            Response::error('This mobile number is already linked to another account.', 409, [
                'mobile_number' => 'Mobile number is already registered.',
            ]);
        }

        // Atomically consume the registration reference
        if (!$this->otpModel->consumeRegistrationReference($refRecord['id'])) {
            Response::error('This verification reference has already been consumed.', 400);
        }

        // Create the user account and user_settings
        $user = $this->userModel->createVerifiedUser([
            'full_name' => $fullName,
            'email' => $verifiedEmail,
            'mobile_number' => $mobileNumber !== '' ? $mobileNumber : null,
            'district_id' => $districtId,
            'preferred_language' => $preferredLanguage,
        ]);

        $clientIp = $this->getClientIp();
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? null;
        $rawToken = $this->sessionModel->createSession((int) $user['id'], $clientIp, $userAgent);

        Response::json([
            'success' => true,
            'message' => 'Registration completed successfully.',
            'user' => $user,
            'token' => $rawToken,
        ], 201);
    }

    /**
     * GET /api/auth/me
     */
    public function me(): never
    {
        $authContext = AuthMiddleware::requireAuth();

        Response::json([
            'success' => true,
            'user' => $authContext['user'],
        ], 200);
    }

    /**
     * POST /api/auth/logout
     */
    public function logout(): never
    {
        $authContext = AuthMiddleware::requireAuth();
        $this->sessionModel->revokeByToken($authContext['raw_token']);

        Response::json([
            'success' => true,
            'message' => 'Logged out successfully. Your session has been revoked.',
        ], 200);
    }

    /**
     * Phase 9: Self-service Account Deletion Request.
     * Revokes all active sessions for the user and soft-deletes/anonymizes the user record.
     * Meets Google Play Store Account Deletion Requirement.
     */
    public function requestAccountDeletion(): never
    {
        $authContext = AuthMiddleware::requireAuth();
        $userId = (int) $authContext['user']['id'];
        $pdo = Database::getConnection();

        // 1. Revoke all active sessions for this user
        $revokeStmt = $pdo->prepare('UPDATE user_sessions SET is_revoked = 1, revoked_at = NOW() WHERE user_id = :uid');
        $revokeStmt->bindValue(':uid', $userId, PDO::PARAM_INT);
        $revokeStmt->execute();

        // 2. Anonymize user profile & mark inactive
        $anonEmail = 'deleted_user_' . $userId . '_' . time() . '@ungalin-nanban.invalid';
        $updateStmt = $pdo->prepare("UPDATE users SET 
            full_name = 'Deleted User',
            email = :anon_email,
            mobile_number = NULL,
            phone = NULL,
            is_active = 0,
            date_of_birth = NULL,
            updated_at = NOW()
            WHERE id = :uid");
        $updateStmt->bindValue(':anon_email', $anonEmail, PDO::PARAM_STR);
        $updateStmt->bindValue(':uid', $userId, PDO::PARAM_INT);
        $updateStmt->execute();

        // 3. Mark active marketplace listings as inactive/cancelled
        $mpStmt = $pdo->prepare("UPDATE marketplace_listings SET status = 'cancelled' WHERE user_id = :uid");
        $mpStmt->bindValue(':uid', $userId, PDO::PARAM_INT);
        $mpStmt->execute();

        Response::json([
            'success' => true,
            'message' => 'உங்கள் கணக்கு மற்றும் தனிப்பட்ட தரவு வெற்றிகரமாக நீக்கப்பட்டது. (Your account and personal data have been deleted successfully.)',
        ], 200);
    }

    private function districtExists(int $districtId): bool
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT id FROM districts WHERE id = :id AND is_active = 1 LIMIT 1');
        $stmt->bindValue(':id', $districtId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchColumn() !== false;
    }

    private function mobileNumberExists(string $mobile): bool
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT id FROM users WHERE mobile_number = :m OR phone = :p LIMIT 1');
        $stmt->bindValue(':m', $mobile, PDO::PARAM_STR);
        $stmt->bindValue(':p', $mobile, PDO::PARAM_STR);
        $stmt->execute();
        return $stmt->fetchColumn() !== false;
    }

    private function getClientIp(): string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '127.0.0.1';
    }
}
