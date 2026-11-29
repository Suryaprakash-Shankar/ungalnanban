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
 * AdminSchemeController provides full CRUD for Government Schemes (`government_schemes`).
 */
final class AdminSchemeController
{
    public const ALLOWED_STATUSES = ['draft', 'published', 'unpublished'];

    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * GET /api/admin/schemes
     */
    public function index(): never
    {
        AdminAuthMiddleware::requirePermission('government_schemes', 'view');
        $pagination = Validator::getPaginationParams(15, 100);

        $where = [];
        $params = [];

        if (!empty($_GET['search']) && is_string($_GET['search'])) {
            $s = '%' . trim($_GET['search']) . '%';
            $where[] = '(g.scheme_title LIKE :s1 OR g.department LIKE :s2 OR g.description LIKE :s3)';
            $params[':s1'] = $s;
            $params[':s2'] = $s;
            $params[':s3'] = $s;
        }

        if (!empty($_GET['department']) && is_string($_GET['department'])) {
            $where[] = 'g.department LIKE :department';
            $params[':department'] = '%' . trim($_GET['department']) . '%';
        }

        if (!empty($_GET['district_id']) && is_numeric($_GET['district_id'])) {
            $where[] = '(g.district_id = :district_id OR g.district_id IS NULL)';
            $params[':district_id'] = (int) $_GET['district_id'];
        }

        if (!empty($_GET['status']) && is_string($_GET['status']) && in_array($_GET['status'], self::ALLOWED_STATUSES, true)) {
            $where[] = 'g.status = :status';
            $params[':status'] = $_GET['status'];
        }

        $whereClause = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM government_schemes g {$whereClause}");
        foreach ($params as $k => $v) {
            $countStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $sql = "SELECT g.*,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta
                FROM government_schemes g
                LEFT JOIN districts d ON d.id = g.district_id
                {$whereClause}
                ORDER BY g.id DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $pagination['limit'], PDO::PARAM_INT);
        $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
        $stmt->execute();

        Response::success('Government schemes retrieved.', [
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
     * GET /api/admin/schemes/{id}
     */
    public function show(int $id): never
    {
        AdminAuthMiddleware::requirePermission('government_schemes', 'view');
        $scheme = $this->findById($id);
        if ($scheme === null) {
            Response::error('Government scheme not found.', 404);
        }
        Response::success('Government scheme retrieved.', ['scheme' => $scheme]);
    }

    /**
     * POST /api/admin/schemes
     */
    public function store(): never
    {
        $admin = AdminAuthMiddleware::requirePermission('government_schemes', 'create');
        $body = Validator::getJsonBody();
        $validated = $this->validatePayload($body);

        $sql = 'INSERT INTO government_schemes (
                    scheme_title,
                    description,
                    department,
                    eligibility,
                    benefits,
                    application_url,
                    start_date,
                    end_date,
                    district_id,
                    status,
                    source_url,
                    last_verified_date,
                    created_by,
                    updated_by
                ) VALUES (
                    :scheme_title,
                    :description,
                    :department,
                    :eligibility,
                    :benefits,
                    :application_url,
                    :start_date,
                    :end_date,
                    :district_id,
                    :status,
                    :source_url,
                    :last_verified_date,
                    :created_by,
                    :updated_by
                )';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':scheme_title' => $validated['scheme_title'],
            ':description' => $validated['description'],
            ':department' => $validated['department'],
            ':eligibility' => $validated['eligibility'],
            ':benefits' => $validated['benefits'],
            ':application_url' => $validated['application_url'],
            ':start_date' => $validated['start_date'],
            ':end_date' => $validated['end_date'],
            ':district_id' => $validated['district_id'],
            ':status' => $validated['status'],
            ':source_url' => $validated['source_url'],
            ':last_verified_date' => $validated['last_verified_date'],
            ':created_by' => (int) $admin['id'],
            ':updated_by' => (int) $admin['id'],
        ]);

        $newId = (int) $this->db->lastInsertId();

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'create_record',
            'government_schemes',
            $newId,
            [
                'scheme_title' => $validated['scheme_title'],
                'department' => $validated['department'],
                'status' => $validated['status'],
                'last_verified_date' => $validated['last_verified_date'],
            ]
        );

        Response::success('Government scheme created successfully.', [
            'scheme' => $this->findById($newId),
        ], 201);
    }

    /**
     * PUT /api/admin/schemes/{id}
     */
    public function update(int $id): never
    {
        $admin = AdminAuthMiddleware::requirePermission('government_schemes', 'edit');
        $existing = $this->findById($id);
        if ($existing === null) {
            Response::error('Government scheme not found.', 404);
        }

        $body = Validator::getJsonBody();
        $merged = array_merge($existing, $body);
        $validated = $this->validatePayload($merged);

        $sql = 'UPDATE government_schemes
                SET scheme_title = :scheme_title,
                    description = :description,
                    department = :department,
                    eligibility = :eligibility,
                    benefits = :benefits,
                    application_url = :application_url,
                    start_date = :start_date,
                    end_date = :end_date,
                    district_id = :district_id,
                    status = :status,
                    source_url = :source_url,
                    last_verified_date = :last_verified_date,
                    updated_by = :updated_by
                WHERE id = :id';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':scheme_title' => $validated['scheme_title'],
            ':description' => $validated['description'],
            ':department' => $validated['department'],
            ':eligibility' => $validated['eligibility'],
            ':benefits' => $validated['benefits'],
            ':application_url' => $validated['application_url'],
            ':start_date' => $validated['start_date'],
            ':end_date' => $validated['end_date'],
            ':district_id' => $validated['district_id'],
            ':status' => $validated['status'],
            ':source_url' => $validated['source_url'],
            ':last_verified_date' => $validated['last_verified_date'],
            ':updated_by' => (int) $admin['id'],
            ':id' => $id,
        ]);

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'update_record',
            'government_schemes',
            $id,
            ['scheme_title' => $validated['scheme_title'], 'status' => $validated['status']]
        );

        Response::success('Government scheme updated successfully.', [
            'scheme' => $this->findById($id),
        ]);
    }

    /**
     * DELETE /api/admin/schemes/{id}
     */
    public function destroy(int $id): never
    {
        $admin = AdminAuthMiddleware::requirePermission('government_schemes', 'delete');
        $existing = $this->findById($id);
        if ($existing === null) {
            Response::error('Government scheme not found.', 404);
        }

        $this->db->prepare('DELETE FROM government_schemes WHERE id = :id')->execute([':id' => $id]);

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'delete_record',
            'government_schemes',
            $id,
            ['scheme_title' => $existing['scheme_title']]
        );

        Response::success('Government scheme deleted successfully.');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findById(int $id): ?array
    {
        $sql = 'SELECT g.*, d.name_en AS district_name_en, d.name_ta AS district_name_ta
                FROM government_schemes g
                LEFT JOIN districts d ON d.id = g.district_id
                WHERE g.id = :id
                LIMIT 1';
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function validatePayload(array $body): array
    {
        $schemeTitle = isset($body['scheme_title']) ? Validator::sanitizeString((string) $body['scheme_title'], 220) : '';
        $description = isset($body['description']) ? Validator::sanitizeString((string) $body['description'], 4000) : '';
        $department = isset($body['department']) ? Validator::sanitizeString((string) $body['department'], 160) : '';
        $eligibility = isset($body['eligibility']) ? Validator::sanitizeString((string) $body['eligibility'], 3000) : '';
        $benefits = isset($body['benefits']) ? Validator::sanitizeString((string) $body['benefits'], 3000) : '';
        $applicationUrl = !empty($body['application_url']) ? trim((string) $body['application_url']) : null;
        $startDate = !empty($body['start_date']) ? trim((string) $body['start_date']) : null;
        $endDate = !empty($body['end_date']) ? trim((string) $body['end_date']) : null;
        $districtId = !empty($body['district_id']) && is_numeric($body['district_id']) && (int) $body['district_id'] > 0
            ? (int) $body['district_id']
            : null;
        $status = isset($body['status']) ? strtolower(trim((string) $body['status'])) : 'draft';
        $sourceUrl = isset($body['source_url']) ? trim((string) $body['source_url']) : '';
        $lastVerifiedDate = isset($body['last_verified_date']) ? trim((string) $body['last_verified_date']) : '';

        $errors = [];

        if ($schemeTitle === '') {
            $errors['scheme_title'] = 'Scheme title is required.';
        }
        if ($description === '') {
            $errors['description'] = 'Scheme description is required.';
        }
        if ($department === '') {
            $errors['department'] = 'Department is required.';
        }
        if ($eligibility === '') {
            $errors['eligibility'] = 'Eligibility criteria are required.';
        }
        if ($benefits === '') {
            $errors['benefits'] = 'Scheme benefits are required.';
        }
        if ($applicationUrl !== null && !Validator::validateUrl($applicationUrl)) {
            $errors['application_url'] = 'Application URL must be a valid http/https URL.';
        }
        if (!Validator::validateUrl($sourceUrl)) {
            $errors['source_url'] = 'Official verification source URL (http/https) is required.';
        }
        if (!Validator::validateDate($lastVerifiedDate)) {
            $errors['last_verified_date'] = 'Valid last verified date (YYYY-MM-DD) is required before saving or publishing.';
        }
        if ($startDate !== null && !Validator::validateDate($startDate)) {
            $errors['start_date'] = 'Invalid start date (YYYY-MM-DD).';
        }
        if ($endDate !== null && !Validator::validateDate($endDate)) {
            $errors['end_date'] = 'Invalid end date (YYYY-MM-DD).';
        }
        if (!in_array($status, self::ALLOWED_STATUSES, true)) {
            $errors['status'] = 'Status must be draft, published, or unpublished.';
        }

        if ($errors !== []) {
            Response::error('Please fix the government scheme validation errors.', 422, $errors);
        }

        return [
            'scheme_title' => $schemeTitle,
            'description' => $description,
            'department' => $department,
            'eligibility' => $eligibility,
            'benefits' => $benefits,
            'application_url' => $applicationUrl,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'district_id' => $districtId,
            'status' => $status,
            'source_url' => $sourceUrl,
            'last_verified_date' => $lastVerifiedDate,
        ];
    }
}
