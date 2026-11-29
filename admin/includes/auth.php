<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

use App\Models\AdminUser;
use App\Services\AuditLogger;
use App\Services\RateLimiter;
use App\Services\Validator;

/**
 * Return the currently logged-in admin from MySQL, or null if not authenticated.
 *
 * @return array<string, mixed>|null
 */
function get_current_admin(): ?array
{
    if (empty($_SESSION['admin_authenticated']) || empty($_SESSION['admin_user']['id'])) {
        return null;
    }

    $adminId = (int) $_SESSION['admin_user']['id'];
    if ($adminId <= 0) {
        return null;
    }

    try {
        $adminModel = new AdminUser();
        $admin = $adminModel->findById($adminId);
        if ($admin === null || empty($admin['is_active'])) {
            $_SESSION = [];
            return null;
        }
        $_SESSION['admin_user'] = $admin;
        return $admin;
    } catch (Throwable) {
        return null;
    }
}

/**
 * Enforce that a valid database-authenticated admin session exists.
 *
 * @return array<string, mixed>
 */
function require_admin_auth(): array
{
    $admin = get_current_admin();
    if ($admin === null) {
        header('Location: login.php');
        exit;
    }
    return $admin;
}

/**
 * Check if admin is currently logged in.
 */
function is_admin_logged_in(): bool
{
    return get_current_admin() !== null;
}

/**
 * Check if the logged-in admin has view permission for a navigation section.
 *
 * @param array<string, mixed> $admin
 */
function can_access_admin_section(array $admin, string $sectionSlug): bool
{
    $sections = get_admin_sections();
    if (!isset($sections[$sectionSlug])) {
        return false;
    }

    $meta = $sections[$sectionSlug];
    if (!empty($meta['super_admin_only']) && ($admin['role'] ?? '') !== AdminUser::ROLE_SUPER_ADMIN) {
        return false;
    }

    return AdminUser::hasPermission($admin, $meta['module_key'], 'view');
}

/**
 * Attempt database authentication using Admin Email + Password (`password_verify()`).
 *
 * @return array{success: bool, message: string}
 */
function attempt_admin_login(string $email, string $password): array
{
    $email = strtolower(trim($email));
    if ($email === '' || !Validator::validateEmail($email) || $password === '') {
        return [
            'success' => false,
            'message' => 'Please enter a valid admin email address and password.',
        ];
    }

    try {
        $rateLimiter = new RateLimiter();
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

        if (
            $rateLimiter->isRateLimited('admin_login_ip:' . $ip, 'admin_login', 10, 900)
            || $rateLimiter->isRateLimited('admin_login_email:' . $email, 'admin_login', 6, 900)
        ) {
            return [
                'success' => false,
                'message' => 'Too many failed login attempts. Please wait 15 minutes before trying again.',
            ];
        }

        $adminModel = new AdminUser();
        $admin = $adminModel->verifyCredentials($email, $password);

        if ($admin === null) {
            $rateLimiter->record('admin_login_ip:' . $ip, 'admin_login');
            $rateLimiter->record('admin_login_email:' . $email, 'admin_login');
            return [
                'success' => false,
                'message' => 'Invalid admin email or password.',
            ];
        }

        // Prevent session fixation
        session_regenerate_id(true);
        $_SESSION['admin_authenticated'] = true;
        $_SESSION['admin_user'] = $admin;
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'login',
            'auth',
            (int) $admin['id'],
            ['email' => $admin['email'], 'role' => $admin['role']]
        );

        return [
            'success' => true,
            'message' => 'Login successful.',
        ];
    } catch (RuntimeException $e) {
        return [
            'success' => false,
            'message' => $e->getMessage(),
        ];
    } catch (Throwable) {
        return [
            'success' => false,
            'message' => 'Database connection error. Please ensure MySQL is running.',
        ];
    }
}
