<?php
declare(strict_types=1);

namespace App\Models;

use App\Config\Database;
use PDO;
use RuntimeException;
use Throwable;

/**
 * AdminUser Model for Super Admin & Data Entry Staff authentication,
 * session management, and granular module permissions.
 */
final class AdminUser
{
    private PDO $db;

    public const ROLE_SUPER_ADMIN = 'super_admin';
    public const ROLE_DATA_ENTRY_STAFF = 'data_entry_staff';

    public const ALL_MODULES = [
        'dashboard',
        'users',
        'districts',
        'highway_hazards',
        'market_prices',
        'veterinary_hospitals',
        'mechanics',
        'government_schemes',
        'vaccination_camps',
        'marketplace',
        'festival_greetings',
        'map_landmarks',
        'user_reports',
        'staff',
        'audit_logs',
        'settings',
    ];

    public const DATA_ENTRY_ASSIGNABLE_MODULES = [
        'dashboard',
        'districts',
        'highway_hazards',
        'market_prices',
        'veterinary_hospitals',
        'mechanics',
        'government_schemes',
        'vaccination_camps',
        'marketplace',
        'festival_greetings',
        'map_landmarks',
        'user_reports',
        'audit_logs',
    ];

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    /**
     * Check whether any Super Admin account exists.
     */
    public function hasSuperAdmin(): bool
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM admin_users WHERE role = :role');
        $stmt->bindValue(':role', self::ROLE_SUPER_ADMIN, PDO::PARAM_STR);
        $stmt->execute();

        return ((int) $stmt->fetchColumn()) > 0;
    }

    /**
     * One-time setup of the initial Super Admin account.
     * Fails if a Super Admin already exists.
     *
     * @param array{username: string, email: string, full_name: string, password: string, phone?: string} $data
     * @return array<string, mixed>
     */
    public function createInitialSuperAdmin(array $data): array
    {
        if ($this->hasSuperAdmin()) {
            throw new RuntimeException('Initial Super Admin setup has already been completed and is permanently disabled.', 403);
        }

        $email = strtolower(trim($data['email']));
        $username = strtolower(trim($data['username']));
        $fullName = trim($data['full_name']);
        $phone = isset($data['phone']) && trim($data['phone']) !== '' ? trim($data['phone']) : null;
        $passwordHash = password_hash($data['password'], PASSWORD_DEFAULT);

        $sql = 'INSERT INTO admin_users (
                    username,
                    email,
                    full_name,
                    phone,
                    password_hash,
                    role,
                    is_active
                ) VALUES (
                    :username,
                    :email,
                    :full_name,
                    :phone,
                    :password_hash,
                    :role,
                    1
                )';

        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(':username', $username, PDO::PARAM_STR);
        $stmt->bindValue(':email', $email, PDO::PARAM_STR);
        $stmt->bindValue(':full_name', $fullName, PDO::PARAM_STR);
        $stmt->bindValue(':phone', $phone, PDO::PARAM_STR);
        $stmt->bindValue(':password_hash', $passwordHash, PDO::PARAM_STR);
        $stmt->bindValue(':role', self::ROLE_SUPER_ADMIN, PDO::PARAM_STR);
        $stmt->execute();

        $adminId = (int) $this->db->lastInsertId();
        $created = $this->findById($adminId);
        if ($created === null) {
            throw new RuntimeException('Failed to load created Super Admin account.', 500);
        }
        return $created;
    }

    /**
     * Verify admin credentials using email and password_verify().
     *
     * @return array<string, mixed>|null
     */
    public function verifyCredentials(string $email, string $password): ?array
    {
        $normalizedEmail = strtolower(trim($email));

        $sql = 'SELECT id, username, email, full_name, phone, password_hash, role, assigned_district_id, is_active
                FROM admin_users
                WHERE LOWER(email) = :email
                LIMIT 1';
        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(':email', $normalizedEmail, PDO::PARAM_STR);
        $stmt->execute();

        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        if (!password_verify($password, (string) $row['password_hash'])) {
            return null;
        }

        if ((int) $row['is_active'] !== 1) {
            throw new RuntimeException('This staff account is deactivated. Please contact the Super Admin.', 403);
        }

        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $upd = $this->db->prepare('UPDATE admin_users SET last_login_at = NOW(), last_login_ip = :ip WHERE id = :id');
        $upd->execute([
            ':ip' => $ip,
            ':id' => (int) $row['id'],
        ]);

        return $this->findById((int) $row['id']);
    }

    /**
     * Issue a hashed bearer session token for an admin user in `admin_sessions`.
     */
    public function createAdminSession(int $adminId, ?string $ipAddress = null, ?string $userAgent = null): string
    {
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);

        $sql = 'INSERT INTO admin_sessions (
                    admin_id,
                    token_hash,
                    ip_address,
                    user_agent,
                    expires_at,
                    last_used_at
                ) VALUES (
                    :admin_id,
                    :token_hash,
                    :ip_address,
                    :user_agent,
                    DATE_ADD(NOW(), INTERVAL 12 HOUR),
                    NOW()
                )';

        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(':admin_id', $adminId, PDO::PARAM_INT);
        $stmt->bindValue(':token_hash', $tokenHash, PDO::PARAM_STR);
        $stmt->bindValue(':ip_address', $ipAddress, PDO::PARAM_STR);
        $stmt->bindValue(':user_agent', $userAgent !== null ? mb_substr($userAgent, 0, 255, 'UTF-8') : null, PDO::PARAM_STR);
        $stmt->execute();

        return $rawToken;
    }

    /**
     * Resolve an active admin session by raw bearer token.
     *
     * @return array<string, mixed>|null
     */
    public function findAdminByToken(string $rawToken): ?array
    {
        $trimmed = trim($rawToken);
        if ($trimmed === '' || strlen($trimmed) < 32) {
            return null;
        }

        $tokenHash = hash('sha256', $trimmed);

        $sql = 'SELECT s.id AS session_id, s.admin_id
                FROM admin_sessions s
                INNER JOIN admin_users a ON a.id = s.admin_id
                WHERE s.token_hash = :token_hash
                  AND s.revoked_at IS NULL
                  AND s.expires_at > NOW()
                  AND a.is_active = 1
                LIMIT 1';

        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(':token_hash', $tokenHash, PDO::PARAM_STR);
        $stmt->execute();

        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        $this->db->prepare('UPDATE admin_sessions SET last_used_at = NOW() WHERE id = :id')
            ->execute([':id' => (int) $row['session_id']]);

        return $this->findById((int) $row['admin_id']);
    }

    /**
     * Revoke an admin session by raw token.
     */
    public function revokeSessionByToken(string $rawToken): bool
    {
        $tokenHash = hash('sha256', trim($rawToken));
        $stmt = $this->db->prepare('UPDATE admin_sessions SET revoked_at = NOW() WHERE token_hash = :th AND revoked_at IS NULL');
        $stmt->bindValue(':th', $tokenHash, PDO::PARAM_STR);
        $stmt->execute();

        return $stmt->rowCount() > 0;
    }

    /**
     * Find admin user by ID (never includes password_hash).
     *
     * @return array<string, mixed>|null
     */
    public function findById(int $adminId): ?array
    {
        $sql = 'SELECT a.id,
                       a.username,
                       a.email,
                       a.full_name,
                       a.phone,
                       a.role,
                       a.assigned_district_id,
                       a.is_active,
                       a.last_login_at,
                       a.last_login_ip,
                       a.created_at,
                       a.updated_at,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta
                FROM admin_users a
                LEFT JOIN districts d ON d.id = a.assigned_district_id
                WHERE a.id = :id
                LIMIT 1';

        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(':id', $adminId, PDO::PARAM_INT);
        $stmt->execute();

        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        return $this->formatAdmin($row);
    }

    /**
     * Get module permissions map for an admin user.
     *
     * @return array<string, array{can_view: bool, can_create: bool, can_edit: bool, can_delete: bool}>
     */
    public function getPermissionsForAdmin(int $adminId, string $role): array
    {
        $map = [];
        if ($role === self::ROLE_SUPER_ADMIN) {
            foreach (self::ALL_MODULES as $mod) {
                $map[$mod] = [
                    'can_view' => true,
                    'can_create' => true,
                    'can_edit' => true,
                    'can_delete' => true,
                ];
            }
            return $map;
        }

        // Default all modules to false for data_entry_staff, except dashboard view
        foreach (self::ALL_MODULES as $mod) {
            $map[$mod] = [
                'can_view' => ($mod === 'dashboard'),
                'can_create' => false,
                'can_edit' => false,
                'can_delete' => false,
            ];
        }

        $sql = 'SELECT module_key, can_view, can_create, can_edit, can_delete
                FROM admin_role_permissions
                WHERE admin_user_id = :admin_id';
        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(':admin_id', $adminId, PDO::PARAM_INT);
        $stmt->execute();

        foreach ($stmt->fetchAll() as $perm) {
            $modKey = (string) $perm['module_key'];
            if (!in_array($modKey, self::DATA_ENTRY_ASSIGNABLE_MODULES, true)) {
                continue;
            }
            // Audit logs are strictly read-only for Data Entry Staff
            if ($modKey === 'audit_logs') {
                $map[$modKey] = [
                    'can_view' => ((int) $perm['can_view'] === 1),
                    'can_create' => false,
                    'can_edit' => false,
                    'can_delete' => false,
                ];
                continue;
            }

            $map[$modKey] = [
                'can_view' => ((int) $perm['can_view'] === 1),
                'can_create' => ((int) $perm['can_create'] === 1),
                'can_edit' => ((int) $perm['can_edit'] === 1),
                'can_delete' => ((int) $perm['can_delete'] === 1),
            ];
        }

        return $map;
    }

    /**
     * Check if an admin user has permission for a module and action ('view', 'create', 'edit', 'delete').
     *
     * @param array<string, mixed> $admin
     */
    public static function hasPermission(array $admin, string $moduleKey, string $action = 'view'): bool
    {
        if ((int) ($admin['is_active'] ?? 0) !== 1) {
            return false;
        }

        $role = (string) ($admin['role'] ?? '');
        if ($role === self::ROLE_SUPER_ADMIN) {
            return true;
        }

        // Data Entry Staff cannot manage staff, system settings, or users
        if (in_array($moduleKey, ['staff', 'settings', 'users'], true)) {
            return false;
        }

        // Audit logs are strictly read-only for Data Entry Staff
        if ($moduleKey === 'audit_logs' && $action !== 'view') {
            return false;
        }

        $perms = $admin['permissions'][$moduleKey] ?? null;
        if (!is_array($perms)) {
            return false;
        }

        return match ($action) {
            'view' => !empty($perms['can_view']),
            'create' => !empty($perms['can_create']),
            'edit' => !empty($perms['can_edit']),
            'delete' => !empty($perms['can_delete']),
            default => false,
        };
    }

    /**
     * Create a new staff account and assign initial module permissions.
     *
     * @param array<string, mixed> $data
     * @param array<string, array<string, mixed>> $permissions
     * @return array<string, mixed>
     */
    public function createStaff(array $data, array $permissions, int $actorAdminId): array
    {
        $email = strtolower(trim((string) $data['email']));
        $username = strtolower(trim((string) $data['username']));
        $fullName = trim((string) $data['full_name']);
        $phone = isset($data['phone']) && trim((string) $data['phone']) !== '' ? trim((string) $data['phone']) : null;
        $role = ($data['role'] === self::ROLE_SUPER_ADMIN) ? self::ROLE_SUPER_ADMIN : self::ROLE_DATA_ENTRY_STAFF;
        $districtId = !empty($data['assigned_district_id']) ? (int) $data['assigned_district_id'] : null;
        $passwordHash = password_hash((string) $data['password'], PASSWORD_DEFAULT);

        $this->db->beginTransaction();
        try {
            $sql = 'INSERT INTO admin_users (
                        username,
                        email,
                        full_name,
                        phone,
                        password_hash,
                        role,
                        assigned_district_id,
                        is_active,
                        created_by,
                        updated_by
                    ) VALUES (
                        :username,
                        :email,
                        :full_name,
                        :phone,
                        :password_hash,
                        :role,
                        :district_id,
                        1,
                        :created_by,
                        :updated_by
                    )';
            $stmt = $this->db->prepare($sql);
            $stmt->bindValue(':username', $username, PDO::PARAM_STR);
            $stmt->bindValue(':email', $email, PDO::PARAM_STR);
            $stmt->bindValue(':full_name', $fullName, PDO::PARAM_STR);
            $stmt->bindValue(':phone', $phone, PDO::PARAM_STR);
            $stmt->bindValue(':password_hash', $passwordHash, PDO::PARAM_STR);
            $stmt->bindValue(':role', $role, PDO::PARAM_STR);
            if ($districtId !== null && $districtId > 0) {
                $stmt->bindValue(':district_id', $districtId, PDO::PARAM_INT);
            } else {
                $stmt->bindValue(':district_id', null, PDO::PARAM_NULL);
            }
            $stmt->bindValue(':created_by', $actorAdminId, PDO::PARAM_INT);
            $stmt->bindValue(':updated_by', $actorAdminId, PDO::PARAM_INT);
            $stmt->execute();

            $newStaffId = (int) $this->db->lastInsertId();

            if ($role === self::ROLE_DATA_ENTRY_STAFF) {
                $this->savePermissionsInternal($newStaffId, $permissions);
            }

            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        $created = $this->findById($newStaffId);
        if ($created === null) {
            throw new RuntimeException('Unable to load created staff record.', 500);
        }
        return $created;
    }

    /**
     * Update an existing staff account and its module permissions.
     *
     * @param array<string, mixed> $data
     * @param array<string, array<string, mixed>>|null $permissions
     * @return array<string, mixed>
     */
    public function updateStaff(int $staffId, array $data, ?array $permissions, int $actorAdminId): array
    {
        $existing = $this->findById($staffId);
        if ($existing === null) {
            throw new RuntimeException('Staff account not found.', 404);
        }

        $fullName = isset($data['full_name']) ? trim((string) $data['full_name']) : $existing['full_name'];
        $phone = array_key_exists('phone', $data)
            ? (trim((string) $data['phone']) !== '' ? trim((string) $data['phone']) : null)
            : $existing['phone'];
        $role = isset($data['role']) && in_array($data['role'], [self::ROLE_SUPER_ADMIN, self::ROLE_DATA_ENTRY_STAFF], true)
            ? (string) $data['role']
            : $existing['role'];
        $isActive = isset($data['is_active']) ? ((int) $data['is_active'] === 1 ? 1 : 0) : (int) $existing['is_active'];
        $districtId = array_key_exists('assigned_district_id', $data)
            ? (!empty($data['assigned_district_id']) ? (int) $data['assigned_district_id'] : null)
            : $existing['assigned_district_id'];

        $this->db->beginTransaction();
        try {
            $sql = 'UPDATE admin_users
                    SET full_name = :full_name,
                        phone = :phone,
                        role = :role,
                        assigned_district_id = :district_id,
                        is_active = :is_active,
                        updated_by = :updated_by
                    WHERE id = :id';
            $stmt = $this->db->prepare($sql);
            $stmt->bindValue(':full_name', $fullName, PDO::PARAM_STR);
            $stmt->bindValue(':phone', $phone, PDO::PARAM_STR);
            $stmt->bindValue(':role', $role, PDO::PARAM_STR);
            if ($districtId !== null && $districtId > 0) {
                $stmt->bindValue(':district_id', $districtId, PDO::PARAM_INT);
            } else {
                $stmt->bindValue(':district_id', null, PDO::PARAM_NULL);
            }
            $stmt->bindValue(':is_active', $isActive, PDO::PARAM_INT);
            $stmt->bindValue(':updated_by', $actorAdminId, PDO::PARAM_INT);
            $stmt->bindValue(':id', $staffId, PDO::PARAM_INT);
            $stmt->execute();

            if (!empty($data['new_password']) && is_string($data['new_password'])) {
                $pwHash = password_hash($data['new_password'], PASSWORD_DEFAULT);
                $pwStmt = $this->db->prepare('UPDATE admin_users SET password_hash = :ph WHERE id = :id');
                $pwStmt->execute([':ph' => $pwHash, ':id' => $staffId]);
            }

            if ($permissions !== null && $role === self::ROLE_DATA_ENTRY_STAFF) {
                $this->savePermissionsInternal($staffId, $permissions);
            }

            if ($isActive === 0) {
                $this->db->prepare('UPDATE admin_sessions SET revoked_at = NOW() WHERE admin_id = :id AND revoked_at IS NULL')
                    ->execute([':id' => $staffId]);
            }

            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        return $this->findById($staffId) ?? $existing;
    }

    /**
     * List all admin and staff accounts (never exposes password_hash).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listStaff(): array
    {
        $sql = 'SELECT a.id,
                       a.username,
                       a.email,
                       a.full_name,
                       a.phone,
                       a.role,
                       a.assigned_district_id,
                       a.is_active,
                       a.last_login_at,
                       a.last_login_ip,
                       a.created_at,
                       a.updated_at,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta
                FROM admin_users a
                LEFT JOIN districts d ON d.id = a.assigned_district_id
                ORDER BY a.id ASC';
        $stmt = $this->db->query($sql);
        $rows = $stmt !== false ? $stmt->fetchAll() : [];

        $list = [];
        foreach ($rows as $row) {
            $list[] = $this->formatAdmin($row);
        }
        return $list;
    }

    /**
     * @param array<string, array<string, mixed>> $permissions
     */
    private function savePermissionsInternal(int $adminUserId, array $permissions): void
    {
        $this->db->prepare('DELETE FROM admin_role_permissions WHERE admin_user_id = :id')
            ->execute([':id' => $adminUserId]);

        $ins = $this->db->prepare(
            'INSERT INTO admin_role_permissions (admin_user_id, module_key, can_view, can_create, can_edit, can_delete)
             VALUES (:admin_id, :module_key, :can_view, :can_create, :can_edit, :can_delete)'
        );

        foreach (self::DATA_ENTRY_ASSIGNABLE_MODULES as $modKey) {
            $p = $permissions[$modKey] ?? [];
            $canView = !empty($p['can_view']) ? 1 : ($modKey === 'dashboard' ? 1 : 0);
            $canCreate = ($modKey !== 'audit_logs' && !empty($p['can_create'])) ? 1 : 0;
            $canEdit = ($modKey !== 'audit_logs' && !empty($p['can_edit'])) ? 1 : 0;
            $canDelete = ($modKey !== 'audit_logs' && !empty($p['can_delete'])) ? 1 : 0;

            $ins->execute([
                ':admin_id' => $adminUserId,
                ':module_key' => $modKey,
                ':can_view' => $canView,
                ':can_create' => $canCreate,
                ':can_edit' => $canEdit,
                ':can_delete' => $canDelete,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatAdmin(array $row): array
    {
        $id = (int) $row['id'];
        $role = (string) $row['role'];

        return [
            'id' => $id,
            'username' => (string) $row['username'],
            'email' => (string) $row['email'],
            'full_name' => (string) $row['full_name'],
            'phone' => $row['phone'] !== null ? (string) $row['phone'] : '',
            'role' => $role,
            'assigned_district_id' => $row['assigned_district_id'] !== null ? (int) $row['assigned_district_id'] : null,
            'district_name_en' => $row['district_name_en'] ?? null,
            'district_name_ta' => $row['district_name_ta'] ?? null,
            'is_active' => (int) $row['is_active'] === 1,
            'last_login_at' => $row['last_login_at'] ?? null,
            'last_login_ip' => $row['last_login_ip'] ?? null,
            'created_at' => (string) $row['created_at'],
            'permissions' => $this->getPermissionsForAdmin($id, $role),
        ];
    }
}
