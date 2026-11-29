<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Middleware\AdminAuthMiddleware;
use App\Services\AuditLogger;
use App\Services\Response;
use App\Services\Validator;
use PDO;

/**
 * AdminReportController manages community User Reports and Feedback (`user_reports`).
 */
final class AdminReportController
{
    public const ALLOWED_TYPES = [
        'new_highway_hazard',
        'incorrect_highway_hazard',
        'map_location_correction',
        'incorrect_market_price',
        'incorrect_hospital_info',
        'incorrect_mechanic_info',
        'marketplace_complaint',
        'other',
    ];

    public const ALLOWED_STATUSES = [
        'pending',
        'under_review',
        'resolved',
        'rejected',
    ];

    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * GET /api/admin/reports
     */
    public function index(): never
    {
        AdminAuthMiddleware::requirePermission('user_reports', 'view');
        $pagination = Validator::getPaginationParams(15, 100);

        $where = [];
        $params = [];

        if (!empty($_GET['search']) && is_string($_GET['search'])) {
            $s = '%' . trim($_GET['search']) . '%';
            $where[] = '(r.description LIKE :s1 OR r.admin_response LIKE :s2)';
            $params[':s1'] = $s;
            $params[':s2'] = $s;
        }

        if (!empty($_GET['report_type']) && is_string($_GET['report_type']) && in_array($_GET['report_type'], self::ALLOWED_TYPES, true)) {
            $where[] = 'r.report_type = :report_type';
            $params[':report_type'] = $_GET['report_type'];
        }

        if (!empty($_GET['status']) && is_string($_GET['status']) && in_array($_GET['status'], self::ALLOWED_STATUSES, true)) {
            $where[] = 'r.status = :status';
            $params[':status'] = $_GET['status'];
        }

        if (!empty($_GET['district_id']) && is_numeric($_GET['district_id'])) {
            $where[] = 'r.district_id = :district_id';
            $params[':district_id'] = (int) $_GET['district_id'];
        }

        $whereClause = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM user_reports r {$whereClause}");
        foreach ($params as $k => $v) {
            $countStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $sql = "SELECT r.*,
                       u.full_name AS reporter_name,
                       u.email AS reporter_email,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta,
                       ua.full_name AS updated_by_name
                FROM user_reports r
                LEFT JOIN users u ON u.id = r.user_id
                LEFT JOIN districts d ON d.id = r.district_id
                LEFT JOIN admin_users ua ON ua.id = r.updated_by
                {$whereClause}
                ORDER BY FIELD(r.status, 'pending', 'under_review', 'resolved', 'rejected'), r.id DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $pagination['limit'], PDO::PARAM_INT);
        $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
        $stmt->execute();

        Response::success('User reports retrieved.', [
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
     * GET /api/admin/reports/{id}
     */
    public function show(int $id): never
    {
        AdminAuthMiddleware::requirePermission('user_reports', 'view');
        $report = $this->findById($id);
        if ($report === null) {
            Response::error('User report not found.', 404);
        }
        Response::success('User report retrieved.', ['report' => $report]);
    }

    /**
     * POST /api/admin/reports
     */
    public function store(): never
    {
        $admin = AdminAuthMiddleware::requirePermission('user_reports', 'create');
        $body = Validator::getJsonBody();

        $reportType = isset($body['report_type']) ? strtolower(trim((string) $body['report_type'])) : 'other';
        $description = isset($body['description']) ? Validator::sanitizeString((string) $body['description'], 3000) : '';
        $userId = !empty($body['user_id']) && is_numeric($body['user_id']) ? (int) $body['user_id'] : null;
        $relatedRecordId = !empty($body['related_record_id']) && is_numeric($body['related_record_id']) ? (int) $body['related_record_id'] : null;
        $districtId = !empty($body['district_id']) && is_numeric($body['district_id']) ? (int) $body['district_id'] : null;

        if (!in_array($reportType, self::ALLOWED_TYPES, true)) {
            Response::error('Invalid report type.', 422);
        }
        if ($description === '') {
            Response::error('Report description is required.', 422);
        }

        $sql = "INSERT INTO user_reports (
                    report_type,
                    description,
                    user_id,
                    related_record_id,
                    district_id,
                    status,
                    updated_by
                ) VALUES (
                    :report_type,
                    :description,
                    :user_id,
                    :related_record_id,
                    :district_id,
                    'pending',
                    :updated_by
                )";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':report_type' => $reportType,
            ':description' => $description,
            ':user_id' => $userId,
            ':related_record_id' => $relatedRecordId,
            ':district_id' => $districtId,
            ':updated_by' => (int) $admin['id'],
        ]);

        $newId = (int) $this->db->lastInsertId();

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'create_record',
            'user_reports',
            $newId,
            ['report_type' => $reportType, 'status' => 'pending']
        );

        Response::success('User report recorded.', [
            'report' => $this->findById($newId),
        ], 201);
    }

    /**
     * PUT /api/admin/reports/{id}
     */
    public function update(int $id): never
    {
        $admin = AdminAuthMiddleware::requirePermission('user_reports', 'edit');
        $existing = $this->findById($id);
        if ($existing === null) {
            Response::error('User report not found.', 404);
        }

        $body = Validator::getJsonBody();
        $status = isset($body['status']) ? strtolower(trim((string) $body['status'])) : $existing['status'];
        $adminResponse = array_key_exists('admin_response', $body)
            ? Validator::sanitizeString((string) $body['admin_response'], 2000)
            : $existing['admin_response'];
        $internalNotes = array_key_exists('internal_notes', $body)
            ? Validator::sanitizeString((string) $body['internal_notes'], 2000)
            : $existing['internal_notes'];

        if (!in_array($status, self::ALLOWED_STATUSES, true)) {
            Response::error('Invalid report status. Allowed: pending, under_review, resolved, rejected.', 422);
        }

        $sql = 'UPDATE user_reports
                SET status = :status,
                    admin_response = :admin_response,
                    internal_notes = :internal_notes,
                    updated_by = :updated_by
                WHERE id = :id';
        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':status' => $status,
            ':admin_response' => $adminResponse !== '' ? $adminResponse : null,
            ':internal_notes' => $internalNotes !== '' ? $internalNotes : null,
            ':updated_by' => (int) $admin['id'],
            ':id' => $id,
        ]);

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'update_record',
            'user_reports',
            $id,
            ['status' => $status]
        );

        Response::success('User report status and response updated.', [
            'report' => $this->findById($id),
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findById(int $id): ?array
    {
        $sql = 'SELECT r.*,
                       u.full_name AS reporter_name,
                       u.email AS reporter_email,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta
                FROM user_reports r
                LEFT JOIN users u ON u.id = r.user_id
                LEFT JOIN districts d ON d.id = r.district_id
                WHERE r.id = :id
                LIMIT 1';
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }
}
