<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Middleware\AuthMiddleware;
use App\Services\AuditLogger;
use App\Services\Response;
use App\Services\Validator;
use PDO;

/**
 * LivestockController manages user-owned livestock animals (`user_livestock`),
 * personal vaccination & care reminders (`livestock_reminders`),
 * and user notification preferences (`user_notification_preferences`).
 *
 * Security Rules:
 * - All endpoints require valid Bearer authentication via AuthMiddleware.
 * - Strict ownership checks ensure users can only view, edit, or delete their own animals and reminders.
 * - Does not automatically invent medical or vaccination schedules; reminders are created by the user
 *   based on verified veterinary guidance.
 */
final class LivestockController
{
    public const ALLOWED_ANIMAL_TYPES = ['goat', 'cow', 'chicken', 'other'];
    public const ALLOWED_REMINDER_STATUSES = ['pending', 'completed', 'cancelled'];

    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * GET /api/livestock
     */
    public function listLivestock(): never
    {
        $auth = AuthMiddleware::requireAuth();
        $userId = (int) $auth['user']['id'];

        $stmt = $this->db->prepare(
            'SELECT id, user_id, animal_name, animal_type, date_of_birth, breed, notes, created_at, updated_at
             FROM user_livestock
             WHERE user_id = :uid
             ORDER BY id DESC'
        );
        $stmt->execute([':uid' => $userId]);

        Response::success('Livestock records retrieved.', [
            'items' => $stmt->fetchAll(),
        ]);
    }

    /**
     * POST /api/livestock
     */
    public function storeLivestock(): never
    {
        $auth = AuthMiddleware::requireAuth();
        $userId = (int) $auth['user']['id'];
        $body = Validator::getJsonBody();

        $animalName = isset($body['animal_name']) ? Validator::sanitizeString((string) $body['animal_name'], 120) : '';
        $animalType = isset($body['animal_type']) ? strtolower(trim((string) $body['animal_type'])) : '';
        $dateOfBirth = !empty($body['date_of_birth']) ? trim((string) $body['date_of_birth']) : null;
        $breed = !empty($body['breed']) ? Validator::sanitizeString((string) $body['breed'], 120) : null;
        $notes = !empty($body['notes']) ? Validator::sanitizeString((string) $body['notes'], 1500) : null;

        $errors = [];
        if ($animalName === '') {
            $errors['animal_name'] = 'Animal name or tag identifier is required.';
        }
        if (!in_array($animalType, self::ALLOWED_ANIMAL_TYPES, true)) {
            $errors['animal_type'] = 'Animal type must be goat, cow, chicken, or other.';
        }
        if ($dateOfBirth !== null && !Validator::validateDate($dateOfBirth)) {
            $errors['date_of_birth'] = 'Invalid date of birth format (YYYY-MM-DD).';
        }

        if ($errors !== []) {
            Response::error('Please fix the livestock validation errors.', 422, $errors);
        }

        $sql = 'INSERT INTO user_livestock (
                    user_id,
                    animal_name,
                    animal_type,
                    date_of_birth,
                    breed,
                    notes
                ) VALUES (
                    :user_id,
                    :animal_name,
                    :animal_type,
                    :date_of_birth,
                    :breed,
                    :notes
                )';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':user_id' => $userId,
            ':animal_name' => $animalName,
            ':animal_type' => $animalType,
            ':date_of_birth' => $dateOfBirth,
            ':breed' => $breed,
            ':notes' => $notes,
        ]);

        $newId = (int) $this->db->lastInsertId();

        AuditLogger::logUserAction($userId, 'create_livestock', 'user_livestock', $newId, [
            'animal_name' => $animalName,
            'animal_type' => $animalType,
        ]);

        Response::success('உங்கள் கால்நடை விவரம் சேமிக்கப்பட்டது. (Livestock record added successfully.)', [
            'livestock' => $this->findLivestockById($newId, $userId),
        ], 201);
    }

    /**
     * DELETE /api/livestock/{id}
     */
    public function destroyLivestock(int $id): never
    {
        $auth = AuthMiddleware::requireAuth();
        $userId = (int) $auth['user']['id'];

        $existing = $this->findLivestockById($id, $userId);
        if ($existing === null) {
            Response::error('Livestock record not found.', 404);
        }

        $stmt = $this->db->prepare('DELETE FROM user_livestock WHERE id = :id AND user_id = :uid');
        $stmt->execute([':id' => $id, ':uid' => $userId]);

        Response::success('கால்நடை விவரம் நீக்கப்பட்டது. (Livestock record deleted.)');
    }

    /**
     * GET /api/livestock/reminders
     */
    public function listReminders(): never
    {
        $auth = AuthMiddleware::requireAuth();
        $userId = (int) $auth['user']['id'];

        $sql = "SELECT r.id,
                       r.user_id,
                       r.animal_id,
                       r.reminder_name,
                       r.due_date,
                       r.reminder_time,
                       r.notes,
                       r.status,
                       r.completed_at,
                       r.created_at,
                       r.updated_at,
                       a.animal_name,
                       a.animal_type,
                       a.breed,
                       CASE
                           WHEN r.status = 'completed' THEN 'completed'
                           WHEN r.status = 'cancelled' THEN 'cancelled'
                           WHEN CONCAT(r.due_date, ' ', r.reminder_time) < NOW() THEN 'overdue'
                           ELSE 'upcoming'
                       END AS timeline_state
                FROM livestock_reminders r
                INNER JOIN user_livestock a ON a.id = r.animal_id
                WHERE r.user_id = :uid
                ORDER BY (r.status = 'pending') DESC, r.due_date ASC, r.reminder_time ASC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([':uid' => $userId]);
        $items = $stmt->fetchAll();

        $upcoming = [];
        $overdue = [];
        $completed = [];

        foreach ($items as $item) {
            if ($item['timeline_state'] === 'overdue') {
                $overdue[] = $item;
            } elseif ($item['timeline_state'] === 'upcoming') {
                $upcoming[] = $item;
            } else {
                $completed[] = $item;
            }
        }

        Response::success('Livestock reminders retrieved.', [
            'items' => $items,
            'upcoming' => $upcoming,
            'overdue' => $overdue,
            'completed' => $completed,
        ]);
    }

    /**
     * POST /api/livestock/reminders
     */
    public function storeReminder(): never
    {
        $auth = AuthMiddleware::requireAuth();
        $userId = (int) $auth['user']['id'];
        $body = Validator::getJsonBody();

        $validated = $this->validateReminderPayload($body, $userId);

        $sql = "INSERT INTO livestock_reminders (
                    user_id,
                    animal_id,
                    reminder_name,
                    due_date,
                    reminder_time,
                    notes,
                    status
                ) VALUES (
                    :user_id,
                    :animal_id,
                    :reminder_name,
                    :due_date,
                    :reminder_time,
                    :notes,
                    'pending'
                )";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':user_id' => $userId,
            ':animal_id' => $validated['animal_id'],
            ':reminder_name' => $validated['reminder_name'],
            ':due_date' => $validated['due_date'],
            ':reminder_time' => $validated['reminder_time'],
            ':notes' => $validated['notes'],
        ]);

        $newId = (int) $this->db->lastInsertId();

        Response::success('தடுப்பூசி நினைவூட்டல் சேமிக்கப்பட்டது. (Livestock reminder scheduled.)', [
            'reminder' => $this->findReminderById($newId, $userId),
        ], 201);
    }

    /**
     * PUT /api/livestock/reminders/{id}
     * Supports editing reminder fields, marking completed, or deleting (`action = 'delete'`).
     */
    public function updateReminder(int $id): never
    {
        $auth = AuthMiddleware::requireAuth();
        $userId = (int) $auth['user']['id'];

        $existing = $this->findReminderById($id, $userId);
        if ($existing === null) {
            Response::error('Livestock reminder not found.', 404);
        }

        $body = Validator::getJsonBody();

        if (!empty($body['action']) && $body['action'] === 'delete') {
            $stmt = $this->db->prepare('DELETE FROM livestock_reminders WHERE id = :id AND user_id = :uid');
            $stmt->execute([':id' => $id, ':uid' => $userId]);
            Response::success('நினைவூட்டல் நீக்கப்பட்டது. (Reminder deleted.)', [
                'deleted_id' => $id,
            ]);
        }

        $merged = array_merge($existing, $body);
        $validated = $this->validateReminderPayload($merged, $userId);
        $status = isset($body['status']) && in_array($body['status'], self::ALLOWED_REMINDER_STATUSES, true)
            ? (string) $body['status']
            : (string) $existing['status'];

        $completedAt = ($status === 'completed') ? date('Y-m-d H:i:s') : null;

        $sql = 'UPDATE livestock_reminders
                SET animal_id = :animal_id,
                    reminder_name = :reminder_name,
                    due_date = :due_date,
                    reminder_time = :reminder_time,
                    notes = :notes,
                    status = :status,
                    completed_at = :completed_at
                WHERE id = :id AND user_id = :uid';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':animal_id' => $validated['animal_id'],
            ':reminder_name' => $validated['reminder_name'],
            ':due_date' => $validated['due_date'],
            ':reminder_time' => $validated['reminder_time'],
            ':notes' => $validated['notes'],
            ':status' => $status,
            ':completed_at' => $completedAt,
            ':id' => $id,
            ':uid' => $userId,
        ]);

        Response::success('நினைவூட்டல் புதுப்பிக்கப்பட்டது. (Reminder updated.)', [
            'reminder' => $this->findReminderById($id, $userId),
        ]);
    }

    /**
     * DELETE /api/livestock/reminders/{id}
     */
    public function destroyReminder(int $id): never
    {
        $auth = AuthMiddleware::requireAuth();
        $userId = (int) $auth['user']['id'];

        $existing = $this->findReminderById($id, $userId);
        if ($existing === null) {
            Response::error('Livestock reminder not found.', 404);
        }

        $stmt = $this->db->prepare('DELETE FROM livestock_reminders WHERE id = :id AND user_id = :uid');
        $stmt->execute([':id' => $id, ':uid' => $userId]);

        Response::success('நினைவூட்டல் நீக்கப்பட்டது. (Reminder deleted.)', [
            'deleted_id' => $id,
        ]);
    }

    /**
     * GET /api/notifications/preferences
     */
    public function getNotificationPreferences(): never
    {
        $auth = AuthMiddleware::requireAuth();
        $userId = (int) $auth['user']['id'];

        $prefs = $this->ensureNotificationPreferences($userId);

        Response::success('Notification preferences retrieved.', [
            'preferences' => $prefs,
        ]);
    }

    /**
     * PUT /api/notifications/preferences
     */
    public function updateNotificationPreferences(): never
    {
        $auth = AuthMiddleware::requireAuth();
        $userId = (int) $auth['user']['id'];
        $existing = $this->ensureNotificationPreferences($userId);
        $body = Validator::getJsonBody();

        $fields = [
            'rain_alerts',
            'lightning_alerts',
            'market_price_alerts',
            'daily_spoken_market_prices',
            'scheme_deadline_alerts',
            'vaccination_camp_alerts',
            'livestock_reminder_alerts',
            'marketplace_status_alerts',
        ];

        $updates = [];
        foreach ($fields as $f) {
            $updates[$f] = isset($body[$f]) ? ((bool) $body[$f] ? 1 : 0) : (int) $existing[$f];
        }

        $sql = 'UPDATE user_notification_preferences
                SET rain_alerts = :rain_alerts,
                    lightning_alerts = :lightning_alerts,
                    market_price_alerts = :market_price_alerts,
                    daily_spoken_market_prices = :daily_spoken_market_prices,
                    scheme_deadline_alerts = :scheme_deadline_alerts,
                    vaccination_camp_alerts = :vaccination_camp_alerts,
                    livestock_reminder_alerts = :livestock_reminder_alerts,
                    marketplace_status_alerts = :marketplace_status_alerts
                WHERE user_id = :uid';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':rain_alerts' => $updates['rain_alerts'],
            ':lightning_alerts' => $updates['lightning_alerts'],
            ':market_price_alerts' => $updates['market_price_alerts'],
            ':daily_spoken_market_prices' => $updates['daily_spoken_market_prices'],
            ':scheme_deadline_alerts' => $updates['scheme_deadline_alerts'],
            ':vaccination_camp_alerts' => $updates['vaccination_camp_alerts'],
            ':livestock_reminder_alerts' => $updates['livestock_reminder_alerts'],
            ':marketplace_status_alerts' => $updates['marketplace_status_alerts'],
            ':uid' => $userId,
        ]);

        // Keep user_settings table synchronized for backward compatibility
        try {
            $this->db->prepare(
                'UPDATE user_settings SET weather_notifications = :w, market_notifications = :m WHERE user_id = :uid'
            )->execute([
                ':w' => $updates['rain_alerts'],
                ':m' => $updates['market_price_alerts'],
                ':uid' => $userId,
            ]);
        } catch (\Throwable) {
        }

        Response::success('அறிவிப்பு அமைப்புகள் சேமிக்கப்பட்டன. (Notification preferences saved.)', [
            'preferences' => $this->ensureNotificationPreferences($userId),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function ensureNotificationPreferences(int $userId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM user_notification_preferences WHERE user_id = :uid LIMIT 1');
        $stmt->execute([':uid' => $userId]);
        $row = $stmt->fetch();

        if ($row === false) {
            $this->db->prepare('INSERT IGNORE INTO user_notification_preferences (user_id) VALUES (:uid)')->execute([':uid' => $userId]);
            $stmt->execute([':uid' => $userId]);
            $row = $stmt->fetch();
        }

        return [
            'user_id' => $userId,
            'rain_alerts' => (bool) ($row['rain_alerts'] ?? 1),
            'lightning_alerts' => (bool) ($row['lightning_alerts'] ?? 1),
            'market_price_alerts' => (bool) ($row['market_price_alerts'] ?? 1),
            'daily_spoken_market_prices' => (bool) ($row['daily_spoken_market_prices'] ?? 1),
            'scheme_deadline_alerts' => (bool) ($row['scheme_deadline_alerts'] ?? 1),
            'vaccination_camp_alerts' => (bool) ($row['vaccination_camp_alerts'] ?? 1),
            'livestock_reminder_alerts' => (bool) ($row['livestock_reminder_alerts'] ?? 1),
            'marketplace_status_alerts' => (bool) ($row['marketplace_status_alerts'] ?? 1),
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function validateReminderPayload(array $body, int $userId): array
    {
        $animalId = isset($body['animal_id']) && is_numeric($body['animal_id']) ? (int) $body['animal_id'] : 0;
        $reminderName = isset($body['reminder_name']) ? Validator::sanitizeString((string) $body['reminder_name'], 180) : '';
        $dueDate = isset($body['due_date']) ? trim((string) $body['due_date']) : '';
        $reminderTime = isset($body['reminder_time']) && trim((string) $body['reminder_time']) !== ''
            ? trim((string) $body['reminder_time'])
            : '08:00';
        $notes = !empty($body['notes']) ? Validator::sanitizeString((string) $body['notes'], 1500) : null;

        $errors = [];

        if ($animalId <= 0 || $this->findLivestockById($animalId, $userId) === null) {
            $errors['animal_id'] = 'Please select one of your registered animals.';
        }
        if ($reminderName === '') {
            $errors['reminder_name'] = 'Vaccine or reminder name is required.';
        }
        if (!Validator::validateDate($dueDate)) {
            $errors['due_date'] = 'Valid due date (YYYY-MM-DD) is required.';
        }
        if (!Validator::validateTime($reminderTime)) {
            $errors['reminder_time'] = 'Valid reminder time (HH:MM) is required.';
        }

        if ($errors !== []) {
            Response::error('Please fix the reminder validation errors.', 422, $errors);
        }

        if (strlen($reminderTime) === 5) {
            $reminderTime .= ':00';
        }

        return [
            'animal_id' => $animalId,
            'reminder_name' => $reminderName,
            'due_date' => $dueDate,
            'reminder_time' => $reminderTime,
            'notes' => $notes,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findLivestockById(int $id, int $userId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM user_livestock WHERE id = :id AND user_id = :uid LIMIT 1');
        $stmt->execute([':id' => $id, ':uid' => $userId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findReminderById(int $id, int $userId): ?array
    {
        $sql = "SELECT r.*,
                       a.animal_name,
                       a.animal_type,
                       a.breed,
                       CASE
                           WHEN r.status = 'completed' THEN 'completed'
                           WHEN r.status = 'cancelled' THEN 'cancelled'
                           WHEN CONCAT(r.due_date, ' ', r.reminder_time) < NOW() THEN 'overdue'
                           ELSE 'upcoming'
                       END AS timeline_state
                FROM livestock_reminders r
                INNER JOIN user_livestock a ON a.id = r.animal_id
                WHERE r.id = :id AND r.user_id = :uid
                LIMIT 1";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':id' => $id, ':uid' => $userId]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }
}
