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
 * AdminMechanicController provides full CRUD for Mechanics & Puncture Shops (`mechanics`).
 */
final class AdminMechanicController
{
    public const ALLOWED_SERVICE_TYPES = [
        'mechanic',
        'puncture_shop',
        'towing',
        'fuel_station',
        'other',
    ];

    public const ALLOWED_STATUSES = ['active', 'inactive'];

    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * GET /api/admin/mechanics
     */
    public function index(): never
    {
        AdminAuthMiddleware::requirePermission('mechanics', 'view');
        $pagination = Validator::getPaginationParams(15, 100);

        $where = [];
        $params = [];

        if (!empty($_GET['search']) && is_string($_GET['search'])) {
            $s = '%' . trim($_GET['search']) . '%';
            $where[] = '(m.shop_name LIKE :s1 OR m.address LIKE :s2 OR m.highway_name LIKE :s3)';
            $params[':s1'] = $s;
            $params[':s2'] = $s;
            $params[':s3'] = $s;
        }

        if (!empty($_GET['district_id']) && is_numeric($_GET['district_id'])) {
            $where[] = 'm.district_id = :district_id';
            $params[':district_id'] = (int) $_GET['district_id'];
        }

        if (!empty($_GET['service_type']) && is_string($_GET['service_type']) && in_array($_GET['service_type'], self::ALLOWED_SERVICE_TYPES, true)) {
            $where[] = 'm.service_type = :service_type';
            $params[':service_type'] = $_GET['service_type'];
        }

        if (!empty($_GET['status']) && is_string($_GET['status']) && in_array($_GET['status'], self::ALLOWED_STATUSES, true)) {
            $where[] = 'm.status = :status';
            $params[':status'] = $_GET['status'];
        }

        $whereClause = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM mechanics m {$whereClause}");
        foreach ($params as $k => $v) {
            $countStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $sql = "SELECT m.*,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta
                FROM mechanics m
                INNER JOIN districts d ON d.id = m.district_id
                {$whereClause}
                ORDER BY m.id DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $pagination['limit'], PDO::PARAM_INT);
        $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
        $stmt->execute();

        Response::success('Mechanics and roadside services retrieved.', [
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
     * GET /api/admin/mechanics/{id}
     */
    public function show(int $id): never
    {
        AdminAuthMiddleware::requirePermission('mechanics', 'view');
        $mechanic = $this->findById($id);
        if ($mechanic === null) {
            Response::error('Mechanic record not found.', 404);
        }
        Response::success('Mechanic record retrieved.', ['mechanic' => $mechanic]);
    }

    /**
     * POST /api/admin/mechanics
     */
    public function store(): never
    {
        $admin = AdminAuthMiddleware::requirePermission('mechanics', 'create');
        $body = Validator::getJsonBody();
        $validated = $this->validatePayload($body);

        $sql = 'INSERT INTO mechanics (
                    shop_name,
                    service_type,
                    district_id,
                    address,
                    latitude,
                    longitude,
                    phone_number,
                    opening_hours,
                    highway_name,
                    status,
                    created_by,
                    updated_by
                ) VALUES (
                    :shop_name,
                    :service_type,
                    :district_id,
                    :address,
                    :latitude,
                    :longitude,
                    :phone_number,
                    :opening_hours,
                    :highway_name,
                    :status,
                    :created_by,
                    :updated_by
                )';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':shop_name' => $validated['shop_name'],
            ':service_type' => $validated['service_type'],
            ':district_id' => $validated['district_id'],
            ':address' => $validated['address'],
            ':latitude' => $validated['latitude'],
            ':longitude' => $validated['longitude'],
            ':phone_number' => $validated['phone_number'],
            ':opening_hours' => $validated['opening_hours'],
            ':highway_name' => $validated['highway_name'],
            ':status' => $validated['status'],
            ':created_by' => (int) $admin['id'],
            ':updated_by' => (int) $admin['id'],
        ]);

        $newId = (int) $this->db->lastInsertId();

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'create_record',
            'mechanics',
            $newId,
            ['shop_name' => $validated['shop_name'], 'service_type' => $validated['service_type']]
        );

        Response::success('Mechanic / roadside shop created successfully.', [
            'mechanic' => $this->findById($newId),
        ], 201);
    }

    /**
     * PUT /api/admin/mechanics/{id}
     */
    public function update(int $id): never
    {
        $admin = AdminAuthMiddleware::requirePermission('mechanics', 'edit');
        $existing = $this->findById($id);
        if ($existing === null) {
            Response::error('Mechanic record not found.', 404);
        }

        $body = Validator::getJsonBody();
        $merged = array_merge($existing, $body);
        $validated = $this->validatePayload($merged);

        $sql = 'UPDATE mechanics
                SET shop_name = :shop_name,
                    service_type = :service_type,
                    district_id = :district_id,
                    address = :address,
                    latitude = :latitude,
                    longitude = :longitude,
                    phone_number = :phone_number,
                    opening_hours = :opening_hours,
                    highway_name = :highway_name,
                    status = :status,
                    updated_by = :updated_by
                WHERE id = :id';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':shop_name' => $validated['shop_name'],
            ':service_type' => $validated['service_type'],
            ':district_id' => $validated['district_id'],
            ':address' => $validated['address'],
            ':latitude' => $validated['latitude'],
            ':longitude' => $validated['longitude'],
            ':phone_number' => $validated['phone_number'],
            ':opening_hours' => $validated['opening_hours'],
            ':highway_name' => $validated['highway_name'],
            ':status' => $validated['status'],
            ':updated_by' => (int) $admin['id'],
            ':id' => $id,
        ]);

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'update_record',
            'mechanics',
            $id,
            ['shop_name' => $validated['shop_name'], 'status' => $validated['status']]
        );

        Response::success('Mechanic / roadside shop updated successfully.', [
            'mechanic' => $this->findById($id),
        ]);
    }

    /**
     * DELETE /api/admin/mechanics/{id}
     */
    public function destroy(int $id): never
    {
        $admin = AdminAuthMiddleware::requirePermission('mechanics', 'delete');
        $existing = $this->findById($id);
        if ($existing === null) {
            Response::error('Mechanic record not found.', 404);
        }

        $this->db->prepare('DELETE FROM mechanics WHERE id = :id')->execute([':id' => $id]);

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'delete_record',
            'mechanics',
            $id,
            ['shop_name' => $existing['shop_name']]
        );

        Response::success('Mechanic / roadside shop deleted successfully.');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findById(int $id): ?array
    {
        $sql = 'SELECT m.*, d.name_en AS district_name_en, d.name_ta AS district_name_ta
                FROM mechanics m
                INNER JOIN districts d ON d.id = m.district_id
                WHERE m.id = :id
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
        $shopName = isset($body['shop_name']) ? Validator::sanitizeString((string) $body['shop_name'], 180) : '';
        $serviceType = isset($body['service_type']) ? strtolower(trim((string) $body['service_type'])) : 'mechanic';
        $districtId = isset($body['district_id']) ? (int) $body['district_id'] : 0;
        $address = isset($body['address']) ? Validator::sanitizeString((string) $body['address'], 1000) : '';
        $latitude = $body['latitude'] ?? null;
        $longitude = $body['longitude'] ?? null;
        $phoneNumber = isset($body['phone_number']) ? trim((string) $body['phone_number']) : '';
        $openingHours = isset($body['opening_hours']) ? Validator::sanitizeString((string) $body['opening_hours'], 120) : '';
        $highwayName = isset($body['highway_name']) ? Validator::sanitizeString((string) $body['highway_name'], 150) : null;
        $status = isset($body['status']) ? strtolower(trim((string) $body['status'])) : 'active';

        $errors = [];

        if ($shopName === '') {
            $errors['shop_name'] = 'Shop name is required.';
        }
        if (!in_array($serviceType, self::ALLOWED_SERVICE_TYPES, true)) {
            $errors['service_type'] = 'Supported service types: mechanic, puncture_shop, towing, fuel_station, other.';
        }
        if ($districtId <= 0) {
            $errors['district_id'] = 'District is required.';
        }
        if ($address === '') {
            $errors['address'] = 'Address is required.';
        }
        if (!Validator::validateLatitude($latitude)) {
            $errors['latitude'] = 'Valid latitude between -90 and 90 is required.';
        }
        if (!Validator::validateLongitude($longitude)) {
            $errors['longitude'] = 'Valid longitude between -180 and 180 is required.';
        }
        if ($phoneNumber === '' || !Validator::validatePhone($phoneNumber)) {
            $errors['phone_number'] = 'A valid phone number is required.';
        }
        if ($openingHours === '') {
            $errors['opening_hours'] = 'Opening hours are required.';
        }
        if (!in_array($status, self::ALLOWED_STATUSES, true)) {
            $errors['status'] = 'Status must be active or inactive.';
        }

        if ($errors !== []) {
            Response::error('Please fix the mechanic / shop validation errors.', 422, $errors);
        }

        return [
            'shop_name' => $shopName,
            'service_type' => $serviceType,
            'district_id' => $districtId,
            'address' => $address,
            'latitude' => round((float) $latitude, 7),
            'longitude' => round((float) $longitude, 7),
            'phone_number' => $phoneNumber,
            'opening_hours' => $openingHours,
            'highway_name' => $highwayName !== '' ? $highwayName : null,
            'status' => $status,
        ];
    }
}
