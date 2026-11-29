<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Middleware\AdminAuthMiddleware;
use App\Models\AdminUser;
use App\Services\AuditLogger;
use App\Services\Response;
use App\Services\Validator;
use PDO;

/**
 * AdminStaffController handles Staff Management (Super Admin only),
 * Audit Log retrieval, and Registered Users inspection.
 */
final class AdminStaffController
{
    private PDO $db;
    private AdminUser $adminModel;

    public function __construct()
    {
        $this->db = Database::getConnection();
        $this->adminModel = new AdminUser($this->db);
    }

    /**
     * GET /api/admin/staff
     */
    public function index(): never
    {
        AdminAuthMiddleware::requireSuperAdmin();
        $staffList = $this->adminModel->listStaff();

        Response::success('Staff accounts retrieved.', [
            'items' => $staffList,
            'assignable_modules' => AdminUser::DATA_ENTRY_ASSIGNABLE_MODULES,
        ]);
    }

    /**
     * GET /api/admin/staff/{id}
     */
    public function show(int $id): never
    {
        AdminAuthMiddleware::requireSuperAdmin();
        $staff = $this->adminModel->findById($id);
        if ($staff === null) {
            Response::error('Staff account not found.', 404);
        }

        $actStmt = $this->db->prepare(
            'SELECT id, action, module, entity_id, ip_address, details_json, created_at
             FROM audit_logs
             WHERE actor_admin_id = :id
             ORDER BY id DESC
             LIMIT 25'
        );
        $actStmt->execute([':id' => $id]);

        Response::success('Staff account retrieved.', [
            'staff' => $staff,
            'recent_activity' => $actStmt->fetchAll(),
        ]);
    }

    /**
     * POST /api/admin/staff
     */
    public function store(): never
    {
        $superAdmin = AdminAuthMiddleware::requireSuperAdmin();
        $body = Validator::getJsonBody();

        $email = isset($body['email']) ? strtolower(trim((string) $body['email'])) : '';
        $username = isset($body['username']) && trim((string) $body['username']) !== ''
            ? strtolower(trim((string) $body['username']))
            : preg_replace('/[^a-z0-9_]/', '_', strtolower(explode('@', $email)[0] ?? ''));
        $fullName = isset($body['full_name']) ? Validator::sanitizeString((string) $body['full_name'], 120) : '';
        $phone = isset($body['phone']) ? trim((string) $body['phone']) : '';
        $role = isset($body['role']) ? strtolower(trim((string) $body['role'])) : AdminUser::ROLE_DATA_ENTRY_STAFF;
        $password = isset($body['password']) && is_string($body['password']) ? $body['password'] : '';
        $assignedDistrictId = !empty($body['assigned_district_id']) && is_numeric($body['assigned_district_id'])
            ? (int) $body['assigned_district_id']
            : null;
        $permissions = isset($body['permissions']) && is_array($body['permissions']) ? $body['permissions'] : [];

        $errors = [];

        if ($email === '' || !Validator::validateEmail($email)) {
            $errors['email'] = 'A valid email address is required.';
        }
        if ($fullName === '' || mb_strlen($fullName, 'UTF-8') < 2) {
            $errors['full_name'] = 'Full name is required.';
        }
        if (!in_array($role, [AdminUser::ROLE_SUPER_ADMIN, AdminUser::ROLE_DATA_ENTRY_STAFF], true)) {
            $errors['role'] = 'Role must be super_admin or data_entry_staff.';
        }
        if (!Validator::validateStrongPassword($password)) {
            $errors['password'] = 'Password must be at least 8 characters and include uppercase, lowercase, and a number.';
        }

        if ($errors !== []) {
            Response::error('Please fix the staff creation errors.', 422, $errors);
        }

        $dupStmt = $this->db->prepare('SELECT id FROM admin_users WHERE LOWER(email) = :e OR LOWER(username) = :u LIMIT 1');
        $dupStmt->execute([':e' => $email, ':u' => $username]);
        if ($dupStmt->fetchColumn() !== false) {
            Response::error('An admin or staff account with this email or username already exists.', 409);
        }

        $created = $this->adminModel->createStaff([
            'username' => $username,
            'email' => $email,
            'full_name' => $fullName,
            'phone' => $phone,
            'role' => $role,
            'password' => $password,
            'assigned_district_id' => $assignedDistrictId,
        ], $permissions, (int) $superAdmin['id']);

        AuditLogger::logAdminAction(
            (int) $superAdmin['id'],
            'create_staff',
            'staff',
            (int) $created['id'],
            ['email' => $created['email'], 'role' => $created['role'], 'full_name' => $created['full_name']]
        );

        Response::success('Staff account created successfully.', [
            'staff' => $created,
        ], 201);
    }

    /**
     * PUT /api/admin/staff/{id}
     */
    public function update(int $id): never
    {
        $superAdmin = AdminAuthMiddleware::requireSuperAdmin();
        $existing = $this->adminModel->findById($id);
        if ($existing === null) {
            Response::error('Staff account not found.', 404);
        }

        $body = Validator::getJsonBody();

        // Prevent a Super Admin from accidentally deactivating or demoting their own account
        if ($id === (int) $superAdmin['id']) {
            if (isset($body['is_active']) && (int) $body['is_active'] === 0) {
                Response::error('You cannot deactivate your own active Super Admin account.', 422);
            }
            if (isset($body['role']) && $body['role'] !== AdminUser::ROLE_SUPER_ADMIN) {
                Response::error('You cannot demote your own Super Admin role.', 422);
            }
        }

        if (!empty($body['new_password']) && is_string($body['new_password'])) {
            if (!Validator::validateStrongPassword($body['new_password'])) {
                Response::error('New password must be at least 8 characters and include uppercase, lowercase, and a number.', 422);
            }
        }

        $permissions = isset($body['permissions']) && is_array($body['permissions']) ? $body['permissions'] : null;

        $updated = $this->adminModel->updateStaff($id, $body, $permissions, (int) $superAdmin['id']);

        AuditLogger::logAdminAction(
            (int) $superAdmin['id'],
            'change_permissions',
            'staff',
            $id,
            [
                'target_email' => $updated['email'],
                'role' => $updated['role'],
                'is_active' => $updated['is_active'],
                'password_reset' => !empty($body['new_password']),
            ]
        );

        Response::success('Staff account and permissions updated successfully.', [
            'staff' => $updated,
        ]);
    }

    /**
     * GET /api/admin/audit-logs
     */
    public function auditLogs(): never
    {
        AdminAuthMiddleware::requirePermission('audit_logs', 'view');
        $pagination = Validator::getPaginationParams(20, 100);

        $where = [];
        $params = [];

        if (!empty($_GET['module']) && is_string($_GET['module'])) {
            $where[] = 'l.module = :module';
            $params[':module'] = trim($_GET['module']);
        }

        if (!empty($_GET['action']) && is_string($_GET['action'])) {
            $where[] = 'l.action = :action';
            $params[':action'] = trim($_GET['action']);
        }

        $whereClause = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM audit_logs l {$whereClause}");
        foreach ($params as $k => $v) {
            $countStmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $sql = "SELECT l.id,
                       l.actor_type,
                       l.actor_admin_id,
                       a.full_name AS admin_name,
                       a.email AS admin_email,
                       l.action,
                       l.module,
                       l.entity_id,
                       l.ip_address,
                       l.details_json,
                       l.created_at
                FROM audit_logs l
                LEFT JOIN admin_users a ON a.id = l.actor_admin_id
                {$whereClause}
                ORDER BY l.id DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $pagination['limit'], PDO::PARAM_INT);
        $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
        $stmt->execute();

        Response::success('Audit logs retrieved.', [
            'items' => $stmt->fetchAll(),
            'pagination' => [
                'page' => $pagination['page'],
                'limit' => $pagination['limit'],
                'total' => $total,
                'total_pages' => max(1, (int) ceil($total / $pagination['limit'])),
            ],
        ]);
    }

    /**
     * GET /api/admin/users
     */
    public function users(): never
    {
        AdminAuthMiddleware::requireSuperAdmin();
        $pagination = Validator::getPaginationParams(15, 100);

        $where = [];
        $params = [];

        if (!empty($_GET['search']) && is_string($_GET['search'])) {
            $s = '%' . trim($_GET['search']) . '%';
            $where[] = '(u.full_name LIKE :s1 OR u.email LIKE :s2 OR u.mobile_number LIKE :s3)';
            $params[':s1'] = $s;
            $params[':s2'] = $s;
            $params[':s3'] = $s;
        }

        if (!empty($_GET['district_id']) && is_numeric($_GET['district_id'])) {
            $where[] = 'u.district_id = :district_id';
            $params[':district_id'] = (int) $_GET['district_id'];
        }

        if (!empty($_GET['account_status']) && is_string($_GET['account_status'])) {
            $where[] = 'u.account_status = :account_status';
            $params[':account_status'] = trim($_GET['account_status']);
        }

        $whereClause = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM users u {$whereClause}");
        foreach ($params as $k => $v) {
            $countStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $sql = "SELECT u.id,
                       u.full_name,
                       u.email,
                       u.email_verified_at,
                       u.is_email_verified,
                       u.mobile_number,
                       u.district_id,
                       u.preferred_language,
                       u.account_status,
                       u.created_at,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta
                FROM users u
                LEFT JOIN districts d ON d.id = u.district_id
                {$whereClause}
                ORDER BY u.id DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $pagination['limit'], PDO::PARAM_INT);
        $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
        $stmt->execute();

        Response::success('Registered users retrieved.', [
            'items' => $stmt->fetchAll(),
            'pagination' => [
                'page' => $pagination['page'],
                'limit' => $pagination['limit'],
                'total' => $total,
                'total_pages' => max(1, (int) ceil($total / $pagination['limit'])),
            ],
        ]);
    }
}
