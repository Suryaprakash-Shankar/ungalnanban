<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Middleware\AdminAuthMiddleware;
use App\Models\AdminUser;
use App\Services\AuditLogger;
use App\Services\RateLimiter;
use App\Services\Response;
use App\Services\Validator;
use PDO;
use RuntimeException;

/**
 * AdminAuthController handles Admin login, logout, current profile, and real MySQL dashboard statistics.
 */
final class AdminAuthController
{
    private AdminUser $adminModel;
    private RateLimiter $rateLimiter;

    public function __construct()
    {
        $this->adminModel = new AdminUser();
        $this->rateLimiter = new RateLimiter();
    }

    /**
     * POST /api/admin/login
     */
    public function login(): never
    {
        $body = Validator::getJsonBody();
        $email = isset($body['email']) && is_string($body['email']) ? strtolower(trim($body['email'])) : '';
        $password = isset($body['password']) && is_string($body['password']) ? $body['password'] : '';

        if ($email === '' || !Validator::validateEmail($email) || $password === '') {
            Response::error('Please provide a valid admin email address and password.', 422);
        }

        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        if (
            $this->rateLimiter->isRateLimited('admin_login_ip:' . $ip, 'admin_login', 10, 900)
            || $this->rateLimiter->isRateLimited('admin_login_email:' . $email, 'admin_login', 6, 900)
        ) {
            Response::error('Too many failed admin login attempts. Please wait 15 minutes before trying again.', 429);
        }

        try {
            $admin = $this->adminModel->verifyCredentials($email, $password);
        } catch (RuntimeException $e) {
            $this->rateLimiter->record('admin_login_ip:' . $ip, 'admin_login');
            Response::error($e->getMessage(), 403);
        }

        if ($admin === null) {
            $this->rateLimiter->record('admin_login_ip:' . $ip, 'admin_login');
            $this->rateLimiter->record('admin_login_email:' . $email, 'admin_login');
            Response::error('Invalid admin email or password.', 401);
        }

        $ua = $_SERVER['HTTP_USER_AGENT'] ?? null;
        $rawToken = $this->adminModel->createAdminSession((int) $admin['id'], $ip, $ua);

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'login',
            'auth',
            (int) $admin['id'],
            ['email' => $admin['email'], 'role' => $admin['role']]
        );

        Response::json([
            'success' => true,
            'message' => 'Admin login successful.',
            'admin' => $admin,
            'token' => $rawToken,
        ], 200);
    }

    /**
     * POST /api/admin/logout
     */
    public function logout(): never
    {
        $admin = AdminAuthMiddleware::requireAdmin();
        if (!empty($admin['_raw_token'])) {
            $this->adminModel->revokeSessionByToken((string) $admin['_raw_token']);
        }

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'logout',
            'auth',
            (int) $admin['id'],
            ['email' => $admin['email']]
        );

        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            @session_destroy();
        }

        Response::success('Admin logged out successfully.');
    }

    /**
     * GET /api/admin/me
     */
    public function me(): never
    {
        $admin = AdminAuthMiddleware::requireAdmin();
        unset($admin['_raw_token']);

        Response::json([
            'success' => true,
            'admin' => $admin,
        ], 200);
    }

    /**
     * GET /api/admin/dashboard
     * Returns all 12 real MySQL dashboard statistics (never fabricated numbers; 0 if empty).
     */
    public function dashboard(): never
    {
        $admin = AdminAuthMiddleware::requirePermission('dashboard', 'view');
        $pdo = Database::getConnection();

        $stats = self::queryDashboardStats($pdo);

        // Fetch 10 most recent audit logs
        $auditStmt = $pdo->query(
            'SELECT l.id, l.actor_admin_id, a.full_name AS admin_name, l.action, l.module, l.entity_id, l.ip_address, l.created_at
             FROM audit_logs l
             LEFT JOIN admin_users a ON a.id = l.actor_admin_id
             ORDER BY l.id DESC
             LIMIT 10'
        );
        $recentLogs = $auditStmt !== false ? $auditStmt->fetchAll() : [];

        unset($admin['_raw_token']);

        Response::success('Admin dashboard statistics retrieved.', [
            'statistics' => $stats,
            'recent_audit_logs' => $recentLogs,
            'admin' => $admin,
        ]);
    }

    /**
     * Compute all 12 required dashboard statistics from MySQL.
     *
     * @return array<string, int>
     */
    public static function queryDashboardStats(PDO $pdo): array
    {
        $userRow = $pdo->query(
            "SELECT
                COUNT(*) AS total_users,
                COALESCE(SUM(CASE WHEN email_verified_at IS NOT NULL OR is_email_verified = 1 THEN 1 ELSE 0 END), 0) AS verified_users,
                COALESCE(SUM(CASE WHEN account_status = 'active' AND is_active = 1 THEN 1 ELSE 0 END), 0) AS active_users
             FROM users"
        )->fetch();

        $hazardRow = $pdo->query(
            "SELECT
                COUNT(*) AS total_hazards,
                COALESCE(SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END), 0) AS active_hazards
             FROM highway_hazards"
        )->fetch();

        $totalMarketPrices = (int) $pdo->query(
            'SELECT COUNT(*) FROM market_prices WHERE is_archived = 0'
        )->fetchColumn();

        $totalVetHospitals = (int) $pdo->query(
            'SELECT COUNT(*) FROM veterinary_hospitals'
        )->fetchColumn();

        $totalMechanics = (int) $pdo->query(
            'SELECT COUNT(*) FROM mechanics'
        )->fetchColumn();

        $totalSchemes = (int) $pdo->query(
            'SELECT COUNT(*) FROM government_schemes'
        )->fetchColumn();

        $totalVaccinationCamps = (int) $pdo->query(
            'SELECT COUNT(*) FROM vaccination_camps'
        )->fetchColumn();

        $pendingMarketplace = (int) $pdo->query(
            "SELECT COUNT(*) FROM marketplace_listings WHERE approval_status = 'pending'"
        )->fetchColumn();

        $pendingReports = (int) $pdo->query(
            "SELECT COUNT(*) FROM user_reports WHERE status = 'pending'"
        )->fetchColumn();

        return [
            'total_registered_users' => (int) ($userRow['total_users'] ?? 0),
            'verified_users' => (int) ($userRow['verified_users'] ?? 0),
            'active_users' => (int) ($userRow['active_users'] ?? 0),
            'total_highway_hazards' => (int) ($hazardRow['total_hazards'] ?? 0),
            'active_highway_hazards' => (int) ($hazardRow['active_hazards'] ?? 0),
            'total_market_price_records' => $totalMarketPrices,
            'total_veterinary_hospitals' => $totalVetHospitals,
            'total_mechanics' => $totalMechanics,
            'total_government_schemes' => $totalSchemes,
            'total_vaccination_camps' => $totalVaccinationCamps,
            'pending_marketplace_listings' => $pendingMarketplace,
            'pending_user_reports' => $pendingReports,
        ];
    }
}
