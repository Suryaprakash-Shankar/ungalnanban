<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Models\AdminUser;
use App\Services\Response;

/**
 * Admin Authentication, Role, and Module Permission Middleware.
 * Protects all `/api/admin/*` endpoints.
 */
final class AdminAuthMiddleware
{
    /**
     * Require a valid authenticated Admin user (via Bearer token or active PHP session).
     *
     * @return array<string, mixed> The authenticated admin user profile with `permissions`.
     */
    public static function requireAdmin(): array
    {
        $adminModel = new AdminUser();

        // 1. Check Authorization: Bearer <token>
        $rawToken = AuthMiddleware::extractBearerToken();
        if ($rawToken !== null) {
            $admin = $adminModel->findAdminByToken($rawToken);
            if ($admin !== null) {
                $admin['_raw_token'] = $rawToken;
                return $admin;
            }
        }

        // 2. Fallback to secure PHP Admin session if active
        if (session_status() === PHP_SESSION_NONE) {
            session_name('UNGALIN_NANBAN_ADMIN_SID');
            @session_start();
        }

        if (!empty($_SESSION['admin_authenticated']) && !empty($_SESSION['admin_user']['id'])) {
            $adminId = (int) $_SESSION['admin_user']['id'];
            if ($adminId > 0) {
                // Verify CSRF token for state-changing cookie-authenticated requests
                $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
                if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                    $csrfHeader = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
                    if (
                        empty($_SESSION['csrf_token'])
                        || !is_string($csrfHeader)
                        || !hash_equals((string) $_SESSION['csrf_token'], $csrfHeader)
                    ) {
                        Response::error('Invalid or missing CSRF security token.', 403);
                    }
                }

                $admin = $adminModel->findById($adminId);
                if ($admin !== null && !empty($admin['is_active'])) {
                    return $admin;
                }
            }
        }

        Response::error('Admin authentication required. Please log in to the Admin portal.', 401);
    }

    /**
     * Require Super Admin role.
     *
     * @return array<string, mixed>
     */
    public static function requireSuperAdmin(): array
    {
        $admin = self::requireAdmin();
        if (($admin['role'] ?? '') !== AdminUser::ROLE_SUPER_ADMIN) {
            Response::error('Forbidden: Super Admin privileges are required for this action.', 403);
        }
        return $admin;
    }

    /**
     * Require specific module permission ('view', 'create', 'edit', 'delete').
     *
     * @return array<string, mixed>
     */
    public static function requirePermission(string $moduleKey, string $action = 'view'): array
    {
        $admin = self::requireAdmin();
        if (!AdminUser::hasPermission($admin, $moduleKey, $action)) {
            Response::error(
                sprintf('Forbidden: You do not have "%s" permission for the "%s" module.', $action, $moduleKey),
                403
            );
        }
        return $admin;
    }
}
