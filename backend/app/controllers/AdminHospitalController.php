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
 * AdminHospitalController provides full CRUD for Veterinary Hospitals (`veterinary_hospitals`).
 */
final class AdminHospitalController
{
    public const ALLOWED_STATUSES = ['active', 'inactive'];

    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * GET /api/admin/hospitals
     */
    public function index(): never
    {
        AdminAuthMiddleware::requirePermission('veterinary_hospitals', 'view');
        $pagination = Validator::getPaginationParams(15, 100);

        $where = [];
        $params = [];

        if (!empty($_GET['search']) && is_string($_GET['search'])) {
            $s = '%' . trim($_GET['search']) . '%';
            $where[] = '(v.hospital_name LIKE :s1 OR v.address LIKE :s2 OR v.services LIKE :s3)';
            $params[':s1'] = $s;
            $params[':s2'] = $s;
            $params[':s3'] = $s;
        }

        if (!empty($_GET['district_id']) && is_numeric($_GET['district_id'])) {
            $where[] = 'v.district_id = :district_id';
            $params[':district_id'] = (int) $_GET['district_id'];
        }

        if (!empty($_GET['status']) && is_string($_GET['status']) && in_array($_GET['status'], self::ALLOWED_STATUSES, true)) {
            $where[] = 'v.status = :status';
            $params[':status'] = $_GET['status'];
        }

        $whereClause = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM veterinary_hospitals v {$whereClause}");
        foreach ($params as $k => $v) {
            $countStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $sql = "SELECT v.*,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta
                FROM veterinary_hospitals v
                INNER JOIN districts d ON d.id = v.district_id
                {$whereClause}
                ORDER BY v.id DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $pagination['limit'], PDO::PARAM_INT);
        $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
        $stmt->execute();

        Response::success('Veterinary hospitals retrieved.', [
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
     * GET /api/admin/hospitals/{id}
     */
    public function show(int $id): never
    {
        AdminAuthMiddleware::requirePermission('veterinary_hospitals', 'view');
        $hospital = $this->findById($id);
        if ($hospital === null) {
            Response::error('Veterinary hospital not found.', 404);
        }
        Response::success('Veterinary hospital retrieved.', ['hospital' => $hospital]);
    }

    /**
     * POST /api/admin/hospitals
     */
    public function store(): never
    {
        $admin = AdminAuthMiddleware::requirePermission('veterinary_hospitals', 'create');
        $body = Validator::getJsonBody();
        $validated = $this->validatePayload($body);

        $sql = 'INSERT INTO veterinary_hospitals (
                    hospital_name,
                    district_id,
                    address,
                    latitude,
                    longitude,
                    phone_number,
                    opening_hours,
                    services,
                    hospital_type,
                    status,
                    created_by,
                    updated_by
                ) VALUES (
                    :hospital_name,
                    :district_id,
                    :address,
                    :latitude,
                    :longitude,
                    :phone_number,
                    :opening_hours,
                    :services,
                    :hospital_type,
                    :status,
                    :created_by,
                    :updated_by
                )';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':hospital_name' => $validated['hospital_name'],
            ':district_id' => $validated['district_id'],
            ':address' => $validated['address'],
            ':latitude' => $validated['latitude'],
            ':longitude' => $validated['longitude'],
            ':phone_number' => $validated['phone_number'],
            ':opening_hours' => $validated['opening_hours'],
            ':services' => $validated['services'],
            ':hospital_type' => $validated['hospital_type'],
            ':status' => $validated['status'],
            ':created_by' => (int) $admin['id'],
            ':updated_by' => (int) $admin['id'],
        ]);

        $newId = (int) $this->db->lastInsertId();

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'create_record',
            'veterinary_hospitals',
            $newId,
            ['hospital_name' => $validated['hospital_name'], 'district_id' => $validated['district_id']]
        );

        Response::success('Veterinary hospital created successfully.', [
            'hospital' => $this->findById($newId),
        ], 201);
    }

    /**
     * PUT /api/admin/hospitals/{id}
     */
    public function update(int $id): never
    {
        $admin = AdminAuthMiddleware::requirePermission('veterinary_hospitals', 'edit');
        $existing = $this->findById($id);
        if ($existing === null) {
            Response::error('Veterinary hospital not found.', 404);
        }

        $body = Validator::getJsonBody();
        $merged = array_merge($existing, $body);
        $validated = $this->validatePayload($merged);

        $sql = 'UPDATE veterinary_hospitals
                SET hospital_name = :hospital_name,
                    district_id = :district_id,
                    address = :address,
                    latitude = :latitude,
                    longitude = :longitude,
                    phone_number = :phone_number,
                    opening_hours = :opening_hours,
                    services = :services,
                    hospital_type = :hospital_type,
                    status = :status,
                    updated_by = :updated_by
                WHERE id = :id';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':hospital_name' => $validated['hospital_name'],
            ':district_id' => $validated['district_id'],
            ':address' => $validated['address'],
            ':latitude' => $validated['latitude'],
            ':longitude' => $validated['longitude'],
            ':phone_number' => $validated['phone_number'],
            ':opening_hours' => $validated['opening_hours'],
            ':services' => $validated['services'],
            ':hospital_type' => $validated['hospital_type'],
            ':status' => $validated['status'],
            ':updated_by' => (int) $admin['id'],
            ':id' => $id,
        ]);

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'update_record',
            'veterinary_hospitals',
            $id,
            ['hospital_name' => $validated['hospital_name'], 'status' => $validated['status']]
        );

        Response::success('Veterinary hospital updated successfully.', [
            'hospital' => $this->findById($id),
        ]);
    }

    /**
     * DELETE /api/admin/hospitals/{id}
     */
    public function destroy(int $id): never
    {
        $admin = AdminAuthMiddleware::requirePermission('veterinary_hospitals', 'delete');
        $existing = $this->findById($id);
        if ($existing === null) {
            Response::error('Veterinary hospital not found.', 404);
        }

        $this->db->prepare('DELETE FROM veterinary_hospitals WHERE id = :id')->execute([':id' => $id]);

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'delete_record',
            'veterinary_hospitals',
            $id,
            ['hospital_name' => $existing['hospital_name']]
        );

        Response::success('Veterinary hospital deleted successfully.');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findById(int $id): ?array
    {
        $sql = 'SELECT v.*, d.name_en AS district_name_en, d.name_ta AS district_name_ta
                FROM veterinary_hospitals v
                INNER JOIN districts d ON d.id = v.district_id
                WHERE v.id = :id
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
        $hospitalName = isset($body['hospital_name']) ? Validator::sanitizeString((string) $body['hospital_name'], 180) : '';
        $districtId = isset($body['district_id']) ? (int) $body['district_id'] : 0;
        $address = isset($body['address']) ? Validator::sanitizeString((string) $body['address'], 1000) : '';
        $latitude = $body['latitude'] ?? null;
        $longitude = $body['longitude'] ?? null;
        $phoneNumber = isset($body['phone_number']) ? trim((string) $body['phone_number']) : '';
        $openingHours = isset($body['opening_hours']) ? Validator::sanitizeString((string) $body['opening_hours'], 120) : '';
        $services = isset($body['services']) ? Validator::sanitizeString((string) $body['services'], 1500) : null;
        $hospitalType = isset($body['hospital_type']) && trim((string) $body['hospital_type']) !== ''
            ? Validator::sanitizeString((string) $body['hospital_type'], 80)
            : 'Government Veterinary Hospital';
        $status = isset($body['status']) ? strtolower(trim((string) $body['status'])) : 'active';

        $errors = [];

        if ($hospitalName === '') {
            $errors['hospital_name'] = 'Hospital name is required.';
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
            Response::error('Please fix the veterinary hospital validation errors.', 422, $errors);
        }

        return [
            'hospital_name' => $hospitalName,
            'district_id' => $districtId,
            'address' => $address,
            'latitude' => round((float) $latitude, 7),
            'longitude' => round((float) $longitude, 7),
            'phone_number' => $phoneNumber,
            'opening_hours' => $openingHours,
            'services' => $services !== '' ? $services : null,
            'hospital_type' => $hospitalType,
            'status' => $status,
        ];
    }
}
