<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Middleware\AdminAuthMiddleware;
use App\Middleware\AuthMiddleware;
use App\Services\AuditLogger;
use App\Services\Response;
use App\Services\Validator;
use PDO;

/**
 * GreetingController handles Phase 7 Personalized Birthday Greetings,
 * Festival Greetings & Shareable Cards, ~40-Second Personalized Spoken Greetings,
 * User Greeting/Voice Settings, and Admin Festival CRUD:
 *
 * Mobile App Endpoints:
 * - GET /api/greetings/festivals
 * - GET /api/greetings/birthday
 * - GET /api/user/greeting-preferences
 * - PUT /api/user/greeting-preferences
 *
 * Admin Portal Endpoints:
 * - GET /api/admin/festival-greetings
 * - POST /api/admin/festival-greetings
 * - GET /api/admin/festival-greetings/{id}
 * - PUT /api/admin/festival-greetings/{id}
 * - DELETE /api/admin/festival-greetings/{id}
 */
final class GreetingController
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * GET /api/greetings/festivals
     * Returns active configurable festival greetings with personalized ~40-second spoken scripts.
     */
    public function festivals(): never
    {
        // Optionally personalize with the authenticated user's first name if a valid bearer token is provided
        $firstName = 'நண்பரே';
        $firstNameEn = 'Friend';

        $rawToken = AuthMiddleware::extractBearerToken();
        if ($rawToken !== null) {
            $sessionModel = new \App\Models\UserSession($this->db);
            $session = $sessionModel->findActiveSessionByToken($rawToken);
            if ($session !== null) {
                $userModel = new \App\Models\User($this->db);
                $user = $userModel->findById($session['user_id']);
                if ($user !== null && !empty($user['full_name'])) {
                    $extracted = self::extractFirstName((string) $user['full_name']);
                    $firstName = $extracted;
                    $firstNameEn = $extracted;
                }
            }
        }

        $stmt = $this->db->query(
            'SELECT id,
                    festival_key,
                    festival_name_ta,
                    festival_name_en,
                    festival_date,
                    greeting_title_ta,
                    greeting_title_en,
                    greeting_message_ta,
                    greeting_message_en,
                    long_speech_template_ta,
                    long_speech_template_en,
                    card_theme_color,
                    updated_at
             FROM festival_greetings
             WHERE is_active = 1
             ORDER BY (festival_date >= CURDATE()) DESC, festival_date ASC, id ASC'
        );

        $rows = $stmt !== false ? $stmt->fetchAll() : [];
        $items = [];

        foreach ($rows as $row) {
            $longTa = str_replace('{name}', $firstName, (string) $row['long_speech_template_ta']);
            $longEn = str_replace('{name}', $firstNameEn, (string) $row['long_speech_template_en']);

            $items[] = [
                'id' => (int) $row['id'],
                'festival_key' => (string) $row['festival_key'],
                'festival_name_ta' => (string) $row['festival_name_ta'],
                'festival_name_en' => (string) $row['festival_name_en'],
                'festival_date' => (string) $row['festival_date'],
                'greeting_title_ta' => (string) $row['greeting_title_ta'],
                'greeting_title_en' => (string) $row['greeting_title_en'],
                'greeting_message_ta' => (string) $row['greeting_message_ta'],
                'greeting_message_en' => (string) $row['greeting_message_en'],
                'personalized_40s_speech_ta' => $longTa,
                'personalized_40s_speech_en' => $longEn,
                'card_theme_color' => (string) $row['card_theme_color'],
                'share_text_ta' => sprintf(
                    "🎉 *%s*\n\n%s\n\n— *உங்களின் நண்பன் (Ungalin Nanban)*",
                    $row['greeting_title_ta'],
                    $row['greeting_message_ta']
                ),
                'share_text_en' => sprintf(
                    "🎉 *%s*\n\n%s\n\n— *Ungalin Nanban (உங்களின் நண்பன்)*",
                    $row['greeting_title_en'],
                    $row['greeting_message_en']
                ),
            ];
        }

        Response::success('Festival greetings retrieved.', [
            'items' => $items,
            'personalized_for_first_name' => $firstName,
        ]);
    }

    /**
     * GET /api/greetings/birthday
     * Returns the authenticated user's personalized short and ~40-second birthday greeting
     * ONLY if the user has provided their date of birth, consented, and enabled birthday greetings.
     * Never exposes the user's raw date of birth in public endpoints.
     */
    public function birthday(): never
    {
        $auth = AuthMiddleware::requireAuth();
        $user = $auth['user'];
        $userId = (int) $user['id'];

        $prefs = $this->ensureGreetingPreferences($userId, (string) ($user['preferred_language'] ?? 'ta'));
        $firstName = self::extractFirstName((string) ($user['full_name'] ?? 'நண்பரே'));

        $hasConsentedDob = !empty($prefs['dob_consent_given'])
            && !empty($prefs['date_of_birth'])
            && !empty($prefs['birthday_greeting_enabled']);

        $isBirthdayToday = false;
        $birthMonth = null;
        $birthDay = null;

        if ($hasConsentedDob) {
            $dobStr = (string) $prefs['date_of_birth'];
            $parts = explode('-', $dobStr);
            if (count($parts) === 3) {
                $birthMonth = (int) $parts[1];
                $birthDay = (int) $parts[2];
                $isBirthdayToday = ($birthMonth === (int) date('n') && $birthDay === (int) date('j'));
            }
        }

        $shortGreetingTa = sprintf(
            '%s அவர்களுக்கு இனிய பிறந்தநாள் வாழ்த்துகள்! உங்கள் வாழ்க்கையில் மகிழ்ச்சி, ஆரோக்கியம் மற்றும் வெற்றி நிறைந்திருக்கட்டும்.',
            $firstName
        );
        $shortGreetingEn = sprintf(
            'Happy Birthday, %s! May your life be filled with happiness, good health, peace, and success.',
            $firstName
        );

        // Approx 40-second personalized Tamil & English spoken birthday greeting template (~75-85 words)
        $long40sGreetingTa = sprintf(
            'வணக்கம் %s! உங்களின் நண்பன் செயலியின் சார்பாக உங்களுக்கு இனிய பிறந்தநாள் நல்வாழ்த்துகள்! இனிய பிறந்தநாள் வாழ்த்துகள்! உங்கள் வாழ்க்கையில் மகிழ்ச்சி, ஆரோக்கியம் மற்றும் வெற்றி நிறைந்திருக்கட்டும். இந்தப் புதிய ஆண்டில் உங்கள் குடும்பத்தில் அமைதியும், விவசாயம் மற்றும் கால்நடை வளர்ப்பில் அமோக வளர்ச்சியும், நீங்கள் மேற்கொள்ளும் ஒவ்வொரு நெடுஞ்சாலைப் பயணத்திலும் முழுப் பாதுகாப்பும் கிடைக்க உங்களின் நண்பன் மனதார வாழ்த்துகிறது. நீண்ட ஆயுளுடனும் நிறைந்த செல்வத்துடனும் வாழ வாழ்த்துகிறோம். இனிய பிறந்தநாள் வாழ்த்துகள் %s!',
            $firstName,
            $firstName
        );

        $long40sGreetingEn = sprintf(
            'Hello %s! On behalf of the Ungalin Nanban family, we wish you a very Happy Birthday! May your life be filled with happiness, good health, and lasting success. In this wonderful new year of your life, may your farming fields yield abundant harvests, may your livestock thrive in good health, and may every highway journey you undertake across Tamil Nadu be safe and peaceful. Wishing you and your loved ones joy and prosperity always. Happy Birthday, %s!',
            $firstName,
            $firstName
        );

        Response::success('Personalized birthday greeting retrieved.', [
            'birthday_greeting_active' => $hasConsentedDob,
            'is_birthday_today' => $isBirthdayToday,
            'schedule_time_local' => '07:00',
            'birth_month' => $birthMonth,
            'birth_day' => $birthDay,
            'first_name' => $firstName,
            'short_greeting_ta' => $shortGreetingTa,
            'short_greeting_en' => $shortGreetingEn,
            'personalized_40s_speech_ta' => $long40sGreetingTa,
            'personalized_40s_speech_en' => $long40sGreetingEn,
            'share_text_ta' => "🎂 *இனிய பிறந்தநாள் நல்வாழ்த்துகள்!*\n\n" . $shortGreetingTa . "\n\n— *உங்களின் நண்பன் (Ungalin Nanban)*",
            'share_text_en' => "🎂 *Happy Birthday Wishes!*\n\n" . $shortGreetingEn . "\n\n— *Ungalin Nanban (உங்களின் நண்பன்)*",
        ]);
    }

    /**
     * GET /api/user/greeting-preferences
     */
    public function getPreferences(): never
    {
        $auth = AuthMiddleware::requireAuth();
        $user = $auth['user'];
        $userId = (int) $user['id'];

        $prefs = $this->ensureGreetingPreferences($userId, (string) ($user['preferred_language'] ?? 'ta'));

        Response::success('User greeting and AI preferences retrieved.', [
            'preferences' => $prefs,
        ]);
    }

    /**
     * PUT /api/user/greeting-preferences
     */
    public function updatePreferences(): never
    {
        $auth = AuthMiddleware::requireAuth();
        $user = $auth['user'];
        $userId = (int) $user['id'];

        $existing = $this->ensureGreetingPreferences($userId, (string) ($user['preferred_language'] ?? 'ta'));
        $body = Validator::getJsonBody();

        $dobConsent = isset($body['dob_consent_given'])
            ? ((bool) $body['dob_consent_given'] ? 1 : 0)
            : ($existing['dob_consent_given'] ? 1 : 0);

        $dob = $existing['date_of_birth'];
        if (array_key_exists('date_of_birth', $body)) {
            $rawDob = trim((string) ($body['date_of_birth'] ?? ''));
            if ($rawDob === '') {
                $dob = null;
            } elseif (!Validator::validateDate($rawDob) || strtotime($rawDob) > time()) {
                Response::error('சரியான பிறந்த தேதியை உள்ளிடவும். (Please enter a valid date of birth in YYYY-MM-DD format.)', 422, [
                    'date_of_birth' => 'Valid past date (YYYY-MM-DD) is required.',
                ]);
            } else {
                $dob = $rawDob;
            }
        }

        // If user revokes consent, clear stored date_of_birth
        if ($dobConsent === 0) {
            $dob = null;
        }

        $aiEnabled = isset($body['ai_assistant_enabled']) ? ((bool) $body['ai_assistant_enabled'] ? 1 : 0) : ($existing['ai_assistant_enabled'] ? 1 : 0);
        $voiceIn = isset($body['voice_input_enabled']) ? ((bool) $body['voice_input_enabled'] ? 1 : 0) : ($existing['voice_input_enabled'] ? 1 : 0);
        $voiceOut = isset($body['voice_output_enabled']) ? ((bool) $body['voice_output_enabled'] ? 1 : 0) : ($existing['voice_output_enabled'] ? 1 : 0);
        $bdayEnabled = isset($body['birthday_greeting_enabled']) ? ((bool) $body['birthday_greeting_enabled'] ? 1 : 0) : ($existing['birthday_greeting_enabled'] ? 1 : 0);
        $festEnabled = isset($body['festival_notifications_enabled']) ? ((bool) $body['festival_notifications_enabled'] ? 1 : 0) : ($existing['festival_notifications_enabled'] ? 1 : 0);
        $soundEnabled = isset($body['greeting_sound_enabled']) ? ((bool) $body['greeting_sound_enabled'] ? 1 : 0) : ($existing['greeting_sound_enabled'] ? 1 : 0);
        $prefLang = isset($body['preferred_language']) && in_array($body['preferred_language'], ['ta', 'en'], true)
            ? (string) $body['preferred_language']
            : (string) $existing['preferred_language'];

        $sql = 'UPDATE user_greeting_preferences
                SET date_of_birth = :dob,
                    dob_consent_given = :consent,
                    ai_assistant_enabled = :ai,
                    voice_input_enabled = :vin,
                    voice_output_enabled = :vout,
                    birthday_greeting_enabled = :bday,
                    festival_notifications_enabled = :fest,
                    greeting_sound_enabled = :snd,
                    preferred_language = :lang
                WHERE user_id = :uid';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':dob' => $dob,
            ':consent' => $dobConsent,
            ':ai' => $aiEnabled,
            ':vin' => $voiceIn,
            ':vout' => $voiceOut,
            ':bday' => $bdayEnabled,
            ':fest' => $festEnabled,
            ':snd' => $soundEnabled,
            ':lang' => $prefLang,
            ':uid' => $userId,
        ]);

        // Synchronize user preferred language in users & user_settings tables
        $this->db->prepare('UPDATE users SET preferred_language = :lang WHERE id = :uid')
            ->execute([':lang' => $prefLang, ':uid' => $userId]);
        $this->db->prepare('UPDATE user_settings SET preferred_language = :lang WHERE user_id = :uid')
            ->execute([':lang' => $prefLang, ':uid' => $userId]);

        $updated = $this->ensureGreetingPreferences($userId, $prefLang);

        Response::success(
            'உங்கள் AI மற்றும் வாழ்த்து அமைப்புகள் சேமிக்கப்பட்டன. (Your AI and greeting preferences have been saved.)',
            ['preferences' => $updated]
        );
    }

    // =========================================================================
    // Admin Portal CRUD for `festival_greetings`
    // =========================================================================

    /**
     * GET /api/admin/festival-greetings
     */
    public function adminIndex(): never
    {
        AdminAuthMiddleware::requirePermission('festival_greetings', 'view');
        $pagination = Validator::getPaginationParams(15, 100);

        $where = [];
        $params = [];

        if (!empty($_GET['search']) && is_string($_GET['search'])) {
            $s = '%' . trim($_GET['search']) . '%';
            $where[] = '(f.festival_name_ta LIKE :s1 OR f.festival_name_en LIKE :s2 OR f.greeting_title_ta LIKE :s3 OR f.greeting_title_en LIKE :s4)';
            $params[':s1'] = $s;
            $params[':s2'] = $s;
            $params[':s3'] = $s;
            $params[':s4'] = $s;
        }

        $whereClause = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM festival_greetings f {$whereClause}");
        foreach ($params as $k => $v) {
            $countStmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $sql = "SELECT f.*
                FROM festival_greetings f
                {$whereClause}
                ORDER BY f.festival_date ASC, f.id DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $pagination['limit'], PDO::PARAM_INT);
        $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
        $stmt->execute();

        Response::success('Festival greetings retrieved.', [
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
     * GET /api/admin/festival-greetings/{id}
     */
    public function adminShow(int $id): never
    {
        AdminAuthMiddleware::requirePermission('festival_greetings', 'view');
        $row = $this->findFestivalById($id);
        if ($row === null) {
            Response::error('Festival greeting template not found.', 404);
        }
        Response::success('Festival greeting retrieved.', ['festival_greeting' => $row]);
    }

    /**
     * POST /api/admin/festival-greetings
     */
    public function adminStore(): never
    {
        $admin = AdminAuthMiddleware::requirePermission('festival_greetings', 'create');
        $body = Validator::getJsonBody();
        $validated = $this->validateFestivalPayload($body);

        $sql = 'INSERT INTO festival_greetings (
                    festival_key,
                    festival_name_ta,
                    festival_name_en,
                    festival_date,
                    greeting_title_ta,
                    greeting_title_en,
                    greeting_message_ta,
                    greeting_message_en,
                    long_speech_template_ta,
                    long_speech_template_en,
                    card_theme_color,
                    is_active,
                    created_by,
                    updated_by
                ) VALUES (
                    :festival_key,
                    :festival_name_ta,
                    :festival_name_en,
                    :festival_date,
                    :greeting_title_ta,
                    :greeting_title_en,
                    :greeting_message_ta,
                    :greeting_message_en,
                    :long_speech_template_ta,
                    :long_speech_template_en,
                    :card_theme_color,
                    :is_active,
                    :created_by,
                    :updated_by
                )';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':festival_key' => $validated['festival_key'],
            ':festival_name_ta' => $validated['festival_name_ta'],
            ':festival_name_en' => $validated['festival_name_en'],
            ':festival_date' => $validated['festival_date'],
            ':greeting_title_ta' => $validated['greeting_title_ta'],
            ':greeting_title_en' => $validated['greeting_title_en'],
            ':greeting_message_ta' => $validated['greeting_message_ta'],
            ':greeting_message_en' => $validated['greeting_message_en'],
            ':long_speech_template_ta' => $validated['long_speech_template_ta'],
            ':long_speech_template_en' => $validated['long_speech_template_en'],
            ':card_theme_color' => $validated['card_theme_color'],
            ':is_active' => $validated['is_active'],
            ':created_by' => (int) $admin['id'],
            ':updated_by' => (int) $admin['id'],
        ]);

        $newId = (int) $this->db->lastInsertId();
        AuditLogger::logAdminAction((int) $admin['id'], 'create_record', 'festival_greetings', $newId, [
            'festival_key' => $validated['festival_key'],
            'festival_date' => $validated['festival_date'],
        ]);

        Response::success('Festival greeting created successfully.', [
            'festival_greeting' => $this->findFestivalById($newId),
        ], 201);
    }

    /**
     * PUT /api/admin/festival-greetings/{id}
     */
    public function adminUpdate(int $id): never
    {
        $admin = AdminAuthMiddleware::requirePermission('festival_greetings', 'edit');
        $existing = $this->findFestivalById($id);
        if ($existing === null) {
            Response::error('Festival greeting template not found.', 404);
        }

        $body = Validator::getJsonBody();
        $merged = array_merge($existing, $body);
        $validated = $this->validateFestivalPayload($merged);

        $sql = 'UPDATE festival_greetings
                SET festival_key = :festival_key,
                    festival_name_ta = :festival_name_ta,
                    festival_name_en = :festival_name_en,
                    festival_date = :festival_date,
                    greeting_title_ta = :greeting_title_ta,
                    greeting_title_en = :greeting_title_en,
                    greeting_message_ta = :greeting_message_ta,
                    greeting_message_en = :greeting_message_en,
                    long_speech_template_ta = :long_speech_template_ta,
                    long_speech_template_en = :long_speech_template_en,
                    card_theme_color = :card_theme_color,
                    is_active = :is_active,
                    updated_by = :updated_by
                WHERE id = :id';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':festival_key' => $validated['festival_key'],
            ':festival_name_ta' => $validated['festival_name_ta'],
            ':festival_name_en' => $validated['festival_name_en'],
            ':festival_date' => $validated['festival_date'],
            ':greeting_title_ta' => $validated['greeting_title_ta'],
            ':greeting_title_en' => $validated['greeting_title_en'],
            ':greeting_message_ta' => $validated['greeting_message_ta'],
            ':greeting_message_en' => $validated['greeting_message_en'],
            ':long_speech_template_ta' => $validated['long_speech_template_ta'],
            ':long_speech_template_en' => $validated['long_speech_template_en'],
            ':card_theme_color' => $validated['card_theme_color'],
            ':is_active' => $validated['is_active'],
            ':updated_by' => (int) $admin['id'],
            ':id' => $id,
        ]);

        AuditLogger::logAdminAction((int) $admin['id'], 'update_record', 'festival_greetings', $id, [
            'festival_key' => $validated['festival_key'],
            'festival_date' => $validated['festival_date'],
        ]);

        Response::success('Festival greeting updated successfully.', [
            'festival_greeting' => $this->findFestivalById($id),
        ]);
    }

    /**
     * DELETE /api/admin/festival-greetings/{id}
     */
    public function adminDestroy(int $id): never
    {
        $admin = AdminAuthMiddleware::requirePermission('festival_greetings', 'delete');
        $existing = $this->findFestivalById($id);
        if ($existing === null) {
            Response::error('Festival greeting template not found.', 404);
        }

        $this->db->prepare('DELETE FROM festival_greetings WHERE id = :id')->execute([':id' => $id]);

        AuditLogger::logAdminAction((int) $admin['id'], 'delete_record', 'festival_greetings', $id, [
            'festival_key' => $existing['festival_key'],
        ]);

        Response::success('Festival greeting deleted successfully.');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findFestivalById(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM festival_greetings WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function validateFestivalPayload(array $body): array
    {
        $festivalKey = isset($body['festival_key']) ? strtolower((string) preg_replace('/[^a-zA-Z0-9_]/', '_', trim((string) $body['festival_key']))) : '';
        $nameTa = isset($body['festival_name_ta']) ? Validator::sanitizeString((string) $body['festival_name_ta'], 160) : '';
        $nameEn = isset($body['festival_name_en']) ? Validator::sanitizeString((string) $body['festival_name_en'], 160) : '';
        $date = isset($body['festival_date']) ? trim((string) $body['festival_date']) : '';
        $titleTa = isset($body['greeting_title_ta']) ? Validator::sanitizeString((string) $body['greeting_title_ta'], 220) : '';
        $titleEn = isset($body['greeting_title_en']) ? Validator::sanitizeString((string) $body['greeting_title_en'], 220) : '';
        $msgTa = isset($body['greeting_message_ta']) ? Validator::sanitizeString((string) $body['greeting_message_ta'], 2000) : '';
        $msgEn = isset($body['greeting_message_en']) ? Validator::sanitizeString((string) $body['greeting_message_en'], 2000) : '';
        $longTa = isset($body['long_speech_template_ta']) && trim((string) $body['long_speech_template_ta']) !== ''
            ? Validator::sanitizeString((string) $body['long_speech_template_ta'], 3000)
            : $msgTa;
        $longEn = isset($body['long_speech_template_en']) && trim((string) $body['long_speech_template_en']) !== ''
            ? Validator::sanitizeString((string) $body['long_speech_template_en'], 3000)
            : $msgEn;
        $themeColor = isset($body['card_theme_color']) && in_array($body['card_theme_color'], ['orange', 'green', 'navy'], true)
            ? (string) $body['card_theme_color']
            : 'orange';
        $isActive = isset($body['is_active']) ? ((int) $body['is_active'] === 1 ? 1 : 0) : 1;

        $errors = [];
        if ($festivalKey === '') $errors['festival_key'] = 'Festival key (e.g. pongal, deepavali) is required.';
        if ($nameTa === '') $errors['festival_name_ta'] = 'Tamil festival name is required.';
        if ($nameEn === '') $errors['festival_name_en'] = 'English festival name is required.';
        if (!Validator::validateDate($date)) $errors['festival_date'] = 'Valid festival date (YYYY-MM-DD) is required.';
        if ($titleTa === '') $errors['greeting_title_ta'] = 'Tamil greeting title is required.';
        if ($titleEn === '') $errors['greeting_title_en'] = 'English greeting title is required.';
        if ($msgTa === '') $errors['greeting_message_ta'] = 'Tamil greeting message is required.';
        if ($msgEn === '') $errors['greeting_message_en'] = 'English greeting message is required.';

        if ($errors !== []) {
            Response::error('Please fix the festival greeting validation errors.', 422, $errors);
        }

        return [
            'festival_key' => $festivalKey,
            'festival_name_ta' => $nameTa,
            'festival_name_en' => $nameEn,
            'festival_date' => $date,
            'greeting_title_ta' => $titleTa,
            'greeting_title_en' => $titleEn,
            'greeting_message_ta' => $msgTa,
            'greeting_message_en' => $msgEn,
            'long_speech_template_ta' => $longTa,
            'long_speech_template_en' => $longEn,
            'card_theme_color' => $themeColor,
            'is_active' => $isActive,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function ensureGreetingPreferences(int $userId, string $defaultLang = 'ta'): array
    {
        $stmt = $this->db->prepare('SELECT * FROM user_greeting_preferences WHERE user_id = :uid LIMIT 1');
        $stmt->execute([':uid' => $userId]);
        $row = $stmt->fetch();

        if ($row === false) {
            $lang = ($defaultLang === 'en') ? 'en' : 'ta';
            $this->db->prepare(
                'INSERT IGNORE INTO user_greeting_preferences (user_id, preferred_language) VALUES (:uid, :lang)'
            )->execute([':uid' => $userId, ':lang' => $lang]);
            $stmt->execute([':uid' => $userId]);
            $row = $stmt->fetch();
        }

        $dob = $row['date_of_birth'] ?? null;
        $consent = (bool) ($row['dob_consent_given'] ?? 0);

        $birthMonth = null;
        $birthDay = null;
        if ($consent && is_string($dob) && $dob !== '') {
            $parts = explode('-', $dob);
            if (count($parts) === 3) {
                $birthMonth = (int) $parts[1];
                $birthDay = (int) $parts[2];
            }
        }

        return [
            'user_id' => $userId,
            'date_of_birth' => ($consent && $dob !== null) ? (string) $dob : '',
            'dob_consent_given' => $consent,
            'birth_month' => $birthMonth,
            'birth_day' => $birthDay,
            'ai_assistant_enabled' => (bool) ($row['ai_assistant_enabled'] ?? 1),
            'voice_input_enabled' => (bool) ($row['voice_input_enabled'] ?? 1),
            'voice_output_enabled' => (bool) ($row['voice_output_enabled'] ?? 0),
            'birthday_greeting_enabled' => (bool) ($row['birthday_greeting_enabled'] ?? 1),
            'festival_notifications_enabled' => (bool) ($row['festival_notifications_enabled'] ?? 1),
            'greeting_sound_enabled' => (bool) ($row['greeting_sound_enabled'] ?? 1),
            'preferred_language' => (string) ($row['preferred_language'] ?? 'ta'),
        ];
    }

    public static function extractFirstName(string $fullName): string
    {
        $cleaned = trim(preg_replace('/\s+/', ' ', $fullName) ?? '');
        if ($cleaned === '') {
            return 'நண்பரே';
        }
        $parts = explode(' ', $cleaned);
        return $parts[0] !== '' ? $parts[0] : $cleaned;
    }
}
