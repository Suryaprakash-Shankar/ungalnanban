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
 * AdminHazardController provides full CRUD for Highway Hazards (`highway_hazards`).
 */
final class AdminHazardController
{
    public const ALLOWED_TYPES = [
        'dangerous_curve',
        'tollgate',
        'accident_blackspot',
        'pothole',
        'road_construction',
        'flooded_road',
        'speed_breaker',
        'other',
    ];

    public const ALLOWED_SEVERITIES = ['low', 'medium', 'high', 'critical'];
    public const ALLOWED_STATUSES = ['active', 'inactive', 'resolved'];

    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * GET /api/admin/hazards
     */
    public function index(): never
    {
        AdminAuthMiddleware::requirePermission('highway_hazards', 'view');
        $pagination = Validator::getPaginationParams(15, 100);

        $where = [];
        $params = [];

        if (!empty($_GET['search']) && is_string($_GET['search'])) {
            $search = '%' . trim($_GET['search']) . '%';
            $where[] = '(h.title LIKE :search1 OR h.highway_name LIKE :search2 OR h.description LIKE :search3)';
            $params[':search1'] = $search;
            $params[':search2'] = $search;
            $params[':search3'] = $search;
        }

        if (!empty($_GET['district_id']) && is_numeric($_GET['district_id'])) {
            $where[] = 'h.district_id = :district_id';
            $params[':district_id'] = (int) $_GET['district_id'];
        }

        if (!empty($_GET['hazard_type']) && is_string($_GET['hazard_type']) && in_array($_GET['hazard_type'], self::ALLOWED_TYPES, true)) {
            $where[] = 'h.hazard_type = :hazard_type';
            $params[':hazard_type'] = $_GET['hazard_type'];
        }

        if (!empty($_GET['severity']) && is_string($_GET['severity']) && in_array($_GET['severity'], self::ALLOWED_SEVERITIES, true)) {
            $where[] = 'h.severity = :severity';
            $params[':severity'] = $_GET['severity'];
        }

        if (!empty($_GET['status']) && is_string($_GET['status']) && in_array($_GET['status'], self::ALLOWED_STATUSES, true)) {
            $where[] = 'h.status = :status';
            $params[':status'] = $_GET['status'];
        }

        $whereClause = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM highway_hazards h {$whereClause}");
        foreach ($params as $k => $v) {
            $countStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $sql = "SELECT h.*,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta,
                       ca.full_name AS created_by_name,
                       ua.full_name AS updated_by_name
                FROM highway_hazards h
                INNER JOIN districts d ON d.id = h.district_id
                LEFT JOIN admin_users ca ON ca.id = h.created_by
                LEFT JOIN admin_users ua ON ua.id = h.updated_by
                {$whereClause}
                ORDER BY h.id DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $pagination['limit'], PDO::PARAM_INT);
        $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
        $stmt->execute();

        Response::success('Highway hazards retrieved.', [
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
     * GET /api/admin/hazards/{id}
     */
    public function show(int $id): never
    {
        AdminAuthMiddleware::requirePermission('highway_hazards', 'view');
        $hazard = $this->findById($id);
        if ($hazard === null) {
            Response::error('Highway hazard record not found.', 404);
        }

        Response::success('Highway hazard retrieved.', ['hazard' => $hazard]);
    }

    /**
     * POST /api/admin/hazards
     */
    public function store(): never
    {
        $admin = AdminAuthMiddleware::requirePermission('highway_hazards', 'create');
        $body = Validator::getJsonBody();
        $validated = $this->validatePayload($body);

        $sql = 'INSERT INTO highway_hazards (
                    title,
                    hazard_type,
                    description,
                    district_id,
                    highway_name,
                    latitude,
                    longitude,
                    severity,
                    road_direction,
                    status,
                    alert_distance_meters,
                    start_date,
                    end_date,
                    created_by,
                    updated_by
                ) VALUES (
                    :title,
                    :hazard_type,
                    :description,
                    :district_id,
                    :highway_name,
                    :latitude,
                    :longitude,
                    :severity,
                    :road_direction,
                    :status,
                    :alert_distance_meters,
                    :start_date,
                    :end_date,
                    :created_by,
                    :updated_by
                )';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':title' => $validated['title'],
            ':hazard_type' => $validated['hazard_type'],
            ':description' => $validated['description'],
            ':district_id' => $validated['district_id'],
            ':highway_name' => $validated['highway_name'],
            ':latitude' => $validated['latitude'],
            ':longitude' => $validated['longitude'],
            ':severity' => $validated['severity'],
            ':road_direction' => $validated['road_direction'],
            ':status' => $validated['status'],
            ':alert_distance_meters' => $validated['alert_distance_meters'],
            ':start_date' => $validated['start_date'],
            ':end_date' => $validated['end_date'],
            ':created_by' => (int) $admin['id'],
            ':updated_by' => (int) $admin['id'],
        ]);

        $newId = (int) $this->db->lastInsertId();

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'create_record',
            'highway_hazards',
            $newId,
            [
                'title' => $validated['title'],
                'hazard_type' => $validated['hazard_type'],
                'highway_name' => $validated['highway_name'],
                'severity' => $validated['severity'],
                'status' => $validated['status'],
            ]
        );

        Response::success('Highway hazard created successfully.', [
            'hazard' => $this->findById($newId),
        ], 201);
    }

    /**
     * PUT /api/admin/hazards/{id}
     */
    public function update(int $id): never
    {
        $admin = AdminAuthMiddleware::requirePermission('highway_hazards', 'edit');
        $existing = $this->findById($id);
        if ($existing === null) {
            Response::error('Highway hazard record not found.', 404);
        }

        $body = Validator::getJsonBody();
        $merged = array_merge($existing, $body);
        $validated = $this->validatePayload($merged);

        $sql = 'UPDATE highway_hazards
                SET title = :title,
                    hazard_type = :hazard_type,
                    description = :description,
                    district_id = :district_id,
                    highway_name = :highway_name,
                    latitude = :latitude,
                    longitude = :longitude,
                    severity = :severity,
                    road_direction = :road_direction,
                    status = :status,
                    alert_distance_meters = :alert_distance_meters,
                    start_date = :start_date,
                    end_date = :end_date,
                    updated_by = :updated_by
                WHERE id = :id';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':title' => $validated['title'],
            ':hazard_type' => $validated['hazard_type'],
            ':description' => $validated['description'],
            ':district_id' => $validated['district_id'],
            ':highway_name' => $validated['highway_name'],
            ':latitude' => $validated['latitude'],
            ':longitude' => $validated['longitude'],
            ':severity' => $validated['severity'],
            ':road_direction' => $validated['road_direction'],
            ':status' => $validated['status'],
            ':alert_distance_meters' => $validated['alert_distance_meters'],
            ':start_date' => $validated['start_date'],
            ':end_date' => $validated['end_date'],
            ':updated_by' => (int) $admin['id'],
            ':id' => $id,
        ]);

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'update_record',
            'highway_hazards',
            $id,
            [
                'title' => $validated['title'],
                'status' => $validated['status'],
                'severity' => $validated['severity'],
            ]
        );

        Response::success('Highway hazard updated successfully.', [
            'hazard' => $this->findById($id),
        ]);
    }

    /**
     * DELETE /api/admin/hazards/{id}
     */
    public function destroy(int $id): never
    {
        $admin = AdminAuthMiddleware::requirePermission('highway_hazards', 'delete');
        $existing = $this->findById($id);
        if ($existing === null) {
            Response::error('Highway hazard record not found.', 404);
        }

        $stmt = $this->db->prepare('DELETE FROM highway_hazards WHERE id = :id');
        $stmt->execute([':id' => $id]);

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'delete_record',
            'highway_hazards',
            $id,
            ['title' => $existing['title'], 'highway_name' => $existing['highway_name']]
        );

        Response::success('Highway hazard deleted successfully.');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findById(int $id): ?array
    {
        $sql = 'SELECT h.*,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta,
                       ca.full_name AS created_by_name,
                       ua.full_name AS updated_by_name
                FROM highway_hazards h
                INNER JOIN districts d ON d.id = h.district_id
                LEFT JOIN admin_users ca ON ca.id = h.created_by
                LEFT JOIN admin_users ua ON ua.id = h.updated_by
                WHERE h.id = :id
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
        $title = isset($body['title']) ? Validator::sanitizeString((string) $body['title'], 180) : '';
        $hazardType = isset($body['hazard_type']) ? trim((string) $body['hazard_type']) : '';
        $description = isset($body['description']) ? Validator::sanitizeString((string) $body['description'], 2000) : null;
        $districtId = isset($body['district_id']) ? (int) $body['district_id'] : 0;
        $highwayName = isset($body['highway_name']) ? Validator::sanitizeString((string) $body['highway_name'], 150) : '';
        $latitude = $body['latitude'] ?? null;
        $longitude = $body['longitude'] ?? null;
        $severity = isset($body['severity']) ? strtolower(trim((string) $body['severity'])) : 'medium';
        $roadDirection = isset($body['road_direction']) && trim((string) $body['road_direction']) !== ''
            ? Validator::sanitizeString((string) $body['road_direction'], 100)
            : 'Both Directions';
        $status = isset($body['status']) ? strtolower(trim((string) $body['status'])) : 'active';
        $alertDistance = isset($body['alert_distance_meters']) && is_numeric($body['alert_distance_meters'])
            ? max(100, min(10000, (int) $body['alert_distance_meters']))
            : 1000;
        $startDate = !empty($body['start_date']) ? trim((string) $body['start_date']) : null;
        $endDate = !empty($body['end_date']) ? trim((string) $body['end_date']) : null;

        $errors = [];

        if ($title === '') {
            $errors['title'] = 'Hazard title is required.';
        }
        if (!in_array($hazardType, self::ALLOWED_TYPES, true)) {
            $errors['hazard_type'] = 'Invalid hazard type. Allowed: ' . implode(', ', self::ALLOWED_TYPES);
        }
        if ($districtId <= 0) {
            $errors['district_id'] = 'A valid Tamil Nadu district is required.';
        }
        if ($highwayName === '') {
            $errors['highway_name'] = 'Highway name or road name is required.';
        }
        if (!Validator::validateLatitude($latitude)) {
            $errors['latitude'] = 'Valid latitude between -90 and 90 is required.';
        }
        if (!Validator::validateLongitude($longitude)) {
            $errors['longitude'] = 'Valid longitude between -180 and 180 is required.';
        }
        if (!in_array($severity, self::ALLOWED_SEVERITIES, true)) {
            $errors['severity'] = 'Invalid severity level.';
        }
        if (!in_array($status, self::ALLOWED_STATUSES, true)) {
            $errors['status'] = 'Invalid hazard status.';
        }
        if ($startDate !== null && !Validator::validateDate($startDate)) {
            $errors['start_date'] = 'Invalid start date (YYYY-MM-DD).';
        }
        if ($endDate !== null && !Validator::validateDate($endDate)) {
            $errors['end_date'] = 'Invalid end date (YYYY-MM-DD).';
        }

        if ($errors !== []) {
            Response::error('Please fix the highway hazard validation errors.', 422, $errors);
        }

        return [
            'title' => $title,
            'hazard_type' => $hazardType,
            'description' => $description !== '' ? $description : null,
            'district_id' => $districtId,
            'highway_name' => $highwayName,
            'latitude' => round((float) $latitude, 7),
            'longitude' => round((float) $longitude, 7),
            'severity' => $severity,
            'road_direction' => $roadDirection,
            'status' => $status,
            'alert_distance_meters' => $alertDistance,
            'start_date' => $startDate,
            'end_date' => $endDate,
        ];
    }
}
