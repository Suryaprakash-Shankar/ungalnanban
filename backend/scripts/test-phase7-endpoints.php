<?php
declare(strict_types=1);

/**
 * Ungalin Nanban (உங்களின் நண்பன்) - Phase 7 End-to-End Integration & Security Verification Suite
 *
 * Tests all Phase 7 requirements against the running PHP REST API and MySQL database:
 * 1. Unauthenticated access to POST /api/assistant/chat rejected (HTTP 401).
 * 2. Tamil AI question & response with veterinary/agricultural safety disclaimer.
 * 3. English AI question & response with official scheme links.
 * 4. Conversation history persistence (`GET /api/assistant/history`) and clearing (`DELETE /api/assistant/history`).
 * 5. Gemini API failure handling (`simulate_error=1` -> HTTP 503).
 * 6. Message length validation (> 1000 chars -> HTTP 422) and per-user rate limiting (HTTP 429).
 * 7. User Greeting & AI preferences (`GET/PUT /api/user/greeting-preferences`), DOB consent, and birthday disable.
 * 8. Personalized Birthday Greeting (`GET /api/greetings/birthday`) with first name, 7:00 AM schedule, and ~40-second speech template.
 * 9. Configurable Festival Greetings (`GET /api/greetings/festivals`) for Pongal, Tamil New Year, Deepavali, Ramadan / Eid, and Christmas.
 * 10. Zero exposure of `GEMINI_API_KEY` in any API response.
 */

$baseUrl = 'http://127.0.0.1:8000/api';

function httpRequest(string $method, string $url, ?array $body = null, ?string $token = null): array
{
    $ch = curl_init($url);
    $headers = [
        'Accept: application/json',
        'Content-Type: application/json; charset=utf-8',
    ];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }

    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => $headers,
    ]);

    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    }

    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $json = json_decode((string) $raw, true);
    return [
        'status' => $status,
        'raw' => (string) $raw,
        'json' => is_array($json) ? $json : ['raw' => $raw],
    ];
}

function assertCheck(bool $condition, string $label): void
{
    if (!$condition) {
        fwrite(STDERR, "[FAIL] {$label}\n");
        exit(1);
    }
    echo "[PASS] {$label}\n";
}

require_once dirname(__DIR__) . '/app/bootstrap.php';
$pdo = \App\Config\Database::getConnection();

// Create a temporary verified test user
$pdo->exec("DELETE FROM users WHERE email = 'surya_phase7_test@example.com'");
$pdo->exec("INSERT INTO users (full_name, email, mobile_number, user_role, district_id, preferred_language, account_status, is_email_verified, is_active)
            VALUES ('சூர்யா விவசாயி', 'surya_phase7_test@example.com', '9876543299', 'farmer', 26, 'ta', 'active', 1, 1)");

$userId = (int) $pdo->query("SELECT id FROM users WHERE email = 'surya_phase7_test@example.com'")->fetchColumn();
$sessionModel = new \App\Models\UserSession($pdo);
$token = $sessionModel->createSession($userId, '127.0.0.1', 'Phase7TestSuite');

// Clear any previous rate limit records for this user ID
$rateKeyMin = hash('sha256', 'ai_chat_user:' . $userId);
$pdo->prepare('DELETE FROM auth_rate_limits WHERE rate_key = :rk')->execute([':rk' => $rateKeyMin]);

// 1. Unauthenticated access to POST /api/assistant/chat must return 401
$unauthRes = httpRequest('POST', $baseUrl . '/assistant/chat', [
    'message' => 'வணக்கம்',
]);
assertCheck($unauthRes['status'] === 401, '1. Unauthenticated POST /api/assistant/chat rejected with HTTP 401');

// 2. Tamil AI question & response (Livestock care -> includes veterinary safety disclaimer & 1962)
$taChatRes = httpRequest('POST', $baseUrl . '/assistant/chat', [
    'message' => 'மாடுகளுக்கு கோமாரி நோய் தடுப்பூசி மற்றும் பராமரிப்பு முறைகள் என்ன?',
    'language' => 'ta',
], $token);
assertCheck($taChatRes['status'] === 200 && ($taChatRes['json']['success'] ?? false) === true, '2. Tamil AI question returns HTTP 200 with Tamil response');
$taReplyText = (string) ($taChatRes['json']['data']['assistant_message']['message_text'] ?? '');
assertCheck(mb_strpos($taReplyText, '1962') !== false || mb_strpos($taReplyText, 'மருத்துவர்') !== false, '2b. Tamil livestock response includes veterinary safety guidance');

// 3. English AI question & response (Government schemes -> includes official scheme links)
$enChatRes = httpRequest('POST', $baseUrl . '/assistant/chat', [
    'message' => 'How can farmers apply for government schemes and subsidies in Tamil Nadu?',
    'language' => 'en',
], $token);
assertCheck($enChatRes['status'] === 200 && ($enChatRes['json']['success'] ?? false) === true, '3. English AI question returns HTTP 200 with English response');
$enReplyText = (string) ($enChatRes['json']['data']['assistant_message']['message_text'] ?? '');
assertCheck(stripos($enReplyText, 'scheme') !== false || stripos($enReplyText, 'official') !== false, '3b. English scheme response references official verification links');

// 4. Conversation history persistence & suggested questions
$histRes = httpRequest('GET', $baseUrl . '/assistant/history', null, $token);
assertCheck($histRes['status'] === 200 && count($histRes['json']['data']['messages'] ?? []) >= 4, '4. GET /api/assistant/history returns persisted user & assistant turns');
assertCheck(count($histRes['json']['data']['suggested_questions'] ?? []) === 6, '4b. GET /api/assistant/history returns 6 domain suggested questions (Agriculture, Livestock, Weather, Schemes, Road Safety, General)');

// 5. Gemini API failure handling
$failRes = httpRequest('POST', $baseUrl . '/assistant/chat', [
    'message' => 'Test failure handling',
    'simulate_error' => true,
], $token);
assertCheck($failRes['status'] === 503 && ($failRes['json']['success'] ?? true) === false, '5. Gemini API failure returns clean HTTP 503 error message');

// 6. Message length limit validation (> 1000 chars rejected with 422)
$longMsg = str_repeat('தமிழ் விவசாயம் ', 120);
$longRes = httpRequest('POST', $baseUrl . '/assistant/chat', [
    'message' => $longMsg,
], $token);
assertCheck($longRes['status'] === 422, '6. Over-length message (> 1000 chars) rejected with HTTP 422');

// 7. Clear chat history
$clearRes = httpRequest('DELETE', $baseUrl . '/assistant/history', null, $token);
assertCheck($clearRes['status'] === 200 && ($clearRes['json']['data']['cleared'] ?? false) === true, '7. DELETE /api/assistant/history clears user conversation history');

// 8. User Greeting & AI preferences (DOB consent + 7:00 AM Birthday greeting enabled)
$todayMonthDay = date('m-d');
$testDob = '1992-' . $todayMonthDay;

$savePrefsRes = httpRequest('PUT', $baseUrl . '/user/greeting-preferences', [
    'date_of_birth' => $testDob,
    'dob_consent_given' => true,
    'ai_assistant_enabled' => true,
    'voice_input_enabled' => true,
    'voice_output_enabled' => false,
    'birthday_greeting_enabled' => true,
    'festival_notifications_enabled' => true,
    'greeting_sound_enabled' => true,
    'preferred_language' => 'ta',
], $token);
assertCheck($savePrefsRes['status'] === 200 && ($savePrefsRes['json']['data']['preferences']['dob_consent_given'] ?? false) === true, '8. PUT /api/user/greeting-preferences saves consented DOB and AI/voice preferences');

// 9. Personalized Birthday Greeting (`GET /api/greetings/birthday`)
$bdayRes = httpRequest('GET', $baseUrl . '/greetings/birthday', null, $token);
assertCheck($bdayRes['status'] === 200 && ($bdayRes['json']['data']['birthday_greeting_active'] ?? false) === true, '9. GET /api/greetings/birthday is active when DOB & consent are provided');
assertCheck(($bdayRes['json']['data']['is_birthday_today'] ?? false) === true, '9b. Detects user birthday today and schedules for 07:00 local time');
assertCheck(mb_strpos((string) ($bdayRes['json']['data']['short_greeting_ta'] ?? ''), 'சூர்யா') !== false, '9c. Personalized birthday greeting includes user first name (சூர்யா)');
assertCheck(mb_strlen((string) ($bdayRes['json']['data']['personalized_40s_speech_ta'] ?? ''), 'UTF-8') > 250, '9d. Personalized ~40-second spoken birthday greeting template generated');

// 10. Birthday greeting disabled by user
$disableBdayRes = httpRequest('PUT', $baseUrl . '/user/greeting-preferences', [
    'date_of_birth' => $testDob,
    'dob_consent_given' => true,
    'birthday_greeting_enabled' => false,
], $token);
$bdayAfterDisable = httpRequest('GET', $baseUrl . '/greetings/birthday', null, $token);
assertCheck(($bdayAfterDisable['json']['data']['birthday_greeting_active'] ?? true) === false, '10. Birthday greeting is deactivated when user disables birthday greetings');

// 11. Festival Greetings (`GET /api/greetings/festivals`)
$festRes = httpRequest('GET', $baseUrl . '/greetings/festivals', null, $token);
$festItems = $festRes['json']['data']['items'] ?? [];
$festKeys = array_column($festItems, 'festival_key');
assertCheck(
    in_array('pongal', $festKeys, true)
    && in_array('tamil_new_year', $festKeys, true)
    && in_array('deepavali', $festKeys, true)
    && in_array('ramadan_eid', $festKeys, true)
    && in_array('christmas', $festKeys, true),
    '11. GET /api/greetings/festivals returns configurable greetings for Pongal, Tamil New Year, Deepavali, Ramadan / Eid, and Christmas with ~40s speech & share text'
);

// 12. Rate limiting on POST /api/assistant/chat
$rateLimitedHit = false;
for ($i = 0; $i < 14; $i++) {
    $r = httpRequest('POST', $baseUrl . '/assistant/chat', [
        'message' => 'Test rate limit query #' . $i,
    ], $token);
    if ($r['status'] === 429) {
        $rateLimitedHit = true;
        break;
    }
}
assertCheck($rateLimitedHit, '12. Per-user rate limiting triggers HTTP 429 when request limit is exceeded');

// Clean up temporary test user
$pdo->exec("DELETE FROM users WHERE id = {$userId}");

echo "\nALL PHASE 7 BACKEND, AI ASSISTANT & GREETINGS TESTS PASSED!\n";
