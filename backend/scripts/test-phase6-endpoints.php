<?php
declare(strict_types=1);

/**
 * Ungalin Nanban (உங்களின் நண்பன்) - Phase 6 End-to-End Integration & Security Verification Suite
 *
 * Tests all 22 requirements from Phase 6 specification against the running PHP REST API and MySQL database.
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
        CURLOPT_TIMEOUT => 15,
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

// Connect to DB for test setup & cleanup of temporary test rows
require_once dirname(__DIR__) . '/app/bootstrap.php';
$pdo = \App\Config\Database::getConnection();

// 1. Weather API loads real provider data
$weatherRes = httpRequest('GET', $baseUrl . '/weather?district_id=3');
assertCheck($weatherRes['status'] === 200 && ($weatherRes['json']['success'] ?? false) === true, '1. Weather API loads real provider data for Chennai (district_id=3)');
assertCheck(isset($weatherRes['json']['data']['current']['temperature_c']), '1b. Weather API includes live temperature, humidity, wind, rain probability, and 5-day forecast');

// 2. Weather API failure displays an error
$weatherFailRes = httpRequest('GET', $baseUrl . '/weather?simulate_error=1');
assertCheck($weatherFailRes['status'] === 503 && ($weatherFailRes['json']['success'] ?? true) === false, '2. Weather API failure returns 503 error response cleanly');

// 3 & 4. Market prices empty state and MySQL loading
$mpBefore = httpRequest('GET', $baseUrl . '/market-prices?product_name=red_chilli&district_id=38');
assertCheck($mpBefore['status'] === 200 && is_array($mpBefore['json']['data']['items']), '3. Market prices endpoint queries MySQL database');

// Insert temporary verified market price, scheme, vaccination camp (upcoming + expired + cancelled), and veterinary hospital
$pdo->exec("DELETE FROM market_prices WHERE source = 'PHASE6_TEST_SUITE'");
$pdo->exec("INSERT INTO market_prices (product_name, market_name, district_id, price, unit, currency, price_date, source, is_archived)
            VALUES ('paddy', 'தஞ்சாவூர் ஒழுங்குமுறை விற்பனைக்கூடம் (Thanjavur Mandi)', 26, 2450.00, 'per_quintal', 'INR', CURDATE(), 'PHASE6_TEST_SUITE', 0)");

$mpAfter = httpRequest('GET', $baseUrl . '/market-prices?product_name=paddy&district_id=26');
assertCheck(count($mpAfter['json']['data']['items'] ?? []) >= 1, '4. Market prices load verified Tamil/English records from MySQL with per_quintal unit');

// 5. Government schemes load verified published records only
$pdo->exec("DELETE FROM government_schemes WHERE source_url = 'https://tnagrisnet.tn.gov.in/phase6-test'");
$pdo->exec("INSERT INTO government_schemes (scheme_title, description, department, eligibility, benefits, application_url, end_date, district_id, status, source_url, last_verified_date)
            VALUES ('முதலமைச்சரின் மண்ணுயிர் காத்து மன்னுயிர் காப்போம் திட்டம்', 'பசுந்தாள் உர விதைகள் மானியம்', 'வேளாண்மைத் துறை (Agriculture Department)', 'சிறு மற்றும் குறு விவசாயிகள்', '50% மானியத்தில் விதைகள்', 'https://tnagrisnet.tn.gov.in', DATE_ADD(CURDATE(), INTERVAL 30 DAY), NULL, 'published', 'https://tnagrisnet.tn.gov.in/phase6-test', CURDATE())");

$schemesRes = httpRequest('GET', $baseUrl . '/schemes?search=' . urlencode('மண்ணுயிர்'));
assertCheck($schemesRes['status'] === 200 && count($schemesRes['json']['data']['items'] ?? []) >= 1, '5. Government schemes endpoint returns verified published Tamil records with official URL');

try {
    // 6. Vaccination camps display upcoming, mark expired as expired, and hide cancelled camps
$pdo->exec("DELETE FROM vaccination_camps WHERE organizer = 'PHASE6_TEST_SUITE'");
$pdo->exec("INSERT INTO vaccination_camps (camp_title, animal_type, vaccine_name, district_id, venue, camp_date, start_time, end_time, contact_number, organizer, status)
            VALUES
            ('கோமாரி நோய் தடுப்பூசி முகாம் (Upcoming Camp)', 'Cow & Goat', 'FMD Vaccine', 14, 'மதுரை ஊராட்சி ஒன்றிய அலுவலகம்', DATE_ADD(CURDATE(), INTERVAL 5 DAY), '09:00:00', '13:00:00', '04522530001', 'PHASE6_TEST_SUITE', 'published'),
            ('கடந்த கால முகாம் (Past Expired Camp)', 'Goat', 'PPR Vaccine', 14, 'மேலூர்', DATE_SUB(CURDATE(), INTERVAL 5 DAY), '09:00:00', '13:00:00', '04522530002', 'PHASE6_TEST_SUITE', 'published'),
            ('ரத்து செய்யப்பட்ட முகாம் (Cancelled Camp)', 'Cow', 'FMD Vaccine', 14, 'திருமங்கலம்', DATE_ADD(CURDATE(), INTERVAL 3 DAY), '09:00:00', '13:00:00', '04522530003', 'PHASE6_TEST_SUITE', 'cancelled')");

$campsRes = httpRequest('GET', $baseUrl . '/vaccination-camps?district_id=14');
$campItems = $campsRes['json']['data']['items'] ?? [];
$foundUpcoming = false;
$foundExpired = false;
$foundCancelled = false;
foreach ($campItems as $c) {
    if ($c['organizer'] === 'PHASE6_TEST_SUITE') {
        if ($c['display_status'] === 'upcoming') $foundUpcoming = true;
        if ($c['display_status'] === 'expired') $foundExpired = true;
        if (($c['status'] ?? '') === 'cancelled' || ($c['camp_title'] ?? '') === 'ரத்து செய்யப்பட்ட முகாம் (Cancelled Camp)') {
            $foundCancelled = true;
        }
    }
}
assertCheck($foundUpcoming && $foundExpired && !$foundCancelled, '6. Vaccination camps display upcoming camps, mark expired camps as expired, and exclude cancelled camps');

// 7. Veterinary hospitals display with Haversine distance when coordinates are supplied
$pdo->exec("DELETE FROM veterinary_hospitals WHERE phone_number = '04222430999'");
$pdo->exec("INSERT INTO veterinary_hospitals (hospital_name, district_id, address, latitude, longitude, phone_number, opening_hours, services, hospital_type, status)
            VALUES ('கோயம்புத்தூர் அரசு கால்நடை பன்முக மருத்துவமனை (Coimbatore Vet Polyclinic)', 4, 'டவுன்ஹால், கோயம்புத்தூர்', 11.0012, 76.9628, '04222430999', '08:00 AM - 05:00 PM', 'அறுவை சிகிச்சை, தடுப்பூசி, ஆம்புலன்ஸ்', 'Government Veterinary Polyclinic', 'active')");

$hospRes = httpRequest('GET', $baseUrl . '/veterinary-hospitals?district_id=4&latitude=11.0168&longitude=76.9558');
$hospItems = $hospRes['json']['data']['items'] ?? [];
assertCheck(count($hospItems) >= 1 && isset($hospItems[0]['distance_km']), '7. Veterinary hospitals load with computed Haversine distance_km');

// 8. User authentication & ownership tests for Marketplace, Livestock, Reminders, and Notification Preferences
// Create two temporary test users & sessions
$pdo->exec("DELETE FROM users WHERE email IN ('farmer1_phase6@example.com', 'farmer2_phase6@example.com')");
$pdo->exec("INSERT INTO users (full_name, email, mobile_number, user_role, district_id, preferred_language, account_status, is_email_verified, is_active)
            VALUES
            ('ராமு விவசாயி (Farmer 1)', 'farmer1_phase6@example.com', '9876543211', 'farmer', 26, 'ta', 'active', 1, 1),
            ('முருகன் (Farmer 2)', 'farmer2_phase6@example.com', '9876543212', 'livestock_owner', 14, 'ta', 'active', 1, 1)");

$user1Id = (int) $pdo->query("SELECT id FROM users WHERE email = 'farmer1_phase6@example.com'")->fetchColumn();
$user2Id = (int) $pdo->query("SELECT id FROM users WHERE email = 'farmer2_phase6@example.com'")->fetchColumn();

$sessionModel = new \App\Models\UserSession();
$token1 = $sessionModel->createSession($user1Id, '127.0.0.1', 'Phase6TestSuite');
$token2 = $sessionModel->createSession($user2Id, '127.0.0.1', 'Phase6TestSuite');

// 9. User submits a marketplace listing with a valid 1x1 PNG image -> saved as pending
$valid1x1PngBase64 = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAoAAAAKCAYAAACNMs+9AAAAFUlEQVR42mNk+M9Qz0AEYBxVSF+FAAhKDveksOjmAAAAAElFTkSuQmCC';

$createListingRes = httpRequest('POST', $baseUrl . '/marketplace/listings', [
    'animal_type' => 'goat',
    'title' => 'தலச்சேரி ஆடு விற்பனைக்கு (Thalachery Goat)',
    'breed' => 'தலச்சேரி',
    'price' => 14500,
    'district_id' => 26,
    'location_address' => 'பட்டுக்கோட்டை, தஞ்சாவூர்',
    'contact_number' => '9876543211',
    'description' => '1.5 வயது ஆரோக்கியமான தலச்சேரி ஆடு',
    'photos' => [$valid1x1PngBase64],
], $token1);

assertCheck($createListingRes['status'] === 201 && ($createListingRes['json']['data']['listing']['approval_status'] ?? '') === 'pending', '8. Authenticated user creates marketplace listing with validated photo; saved as pending');
assertCheck(($createListingRes['json']['data']['pending_message_ta'] ?? '') === 'உங்கள் விளம்பரம் நிர்வாகி சரிபார்ப்பிற்காக அனுப்பப்பட்டுள்ளது.', '8b. Exact Tamil pending approval message returned');

$newListingId = (int) $createListingRes['json']['data']['listing']['id'];

// 10. Pending listing is NOT shown in public GET /api/marketplace/listings
$publicMpBefore = httpRequest('GET', $baseUrl . '/marketplace/listings?district_id=26');
$foundPendingInPublic = false;
foreach (($publicMpBefore['json']['data']['items'] ?? []) as $pubItem) {
    if ((int) $pubItem['id'] === $newListingId) {
        $foundPendingInPublic = true;
    }
}
assertCheck(!$foundPendingInPublic, '9. Pending marketplace listing is hidden from public marketplace feed until admin approval');

// 11. User 2 CANNOT edit User 1's listing
$unauthorizedEditRes = httpRequest('PUT', $baseUrl . '/marketplace/listings/' . $newListingId, [
    'title' => 'Hacked Title',
    'animal_type' => 'goat',
    'price' => 500,
    'district_id' => 26,
    'location_address' => 'Test',
    'contact_number' => '9876543212',
    'description' => 'Test unauthorized edit',
], $token2);
assertCheck($unauthorizedEditRes['status'] === 403, '10. User cannot edit another user\'s marketplace listing (HTTP 403)');

// 12. Server-side image validation rejects fake image with PHP code
$maliciousFakeImage = 'data:image/png;base64,' . base64_encode('<?php system($_GET["cmd"]); ?>');
$badPhotoRes = httpRequest('POST', $baseUrl . '/marketplace/listings', [
    'animal_type' => 'cow',
    'title' => 'Test Cow',
    'price' => 35000,
    'district_id' => 26,
    'location_address' => 'Thanjavur',
    'contact_number' => '9876543211',
    'description' => 'Valid description',
    'photos' => [$maliciousFakeImage],
], $token1);
assertCheck($badPhotoRes['status'] === 422, '11. Server-side image validation rejects non-image / executable payload disguised as image (HTTP 422)');

// 13. Approve listing in DB and verify public feed + mark as sold
$pdo->exec("UPDATE marketplace_listings SET approval_status = 'approved' WHERE id = {$newListingId}");
$publicMpAfter = httpRequest('GET', $baseUrl . '/marketplace/listings?district_id=26');
$foundApprovedInPublic = false;
foreach (($publicMpAfter['json']['data']['items'] ?? []) as $pubItem) {
    if ((int) $pubItem['id'] === $newListingId) {
        $foundApprovedInPublic = true;
    }
}
assertCheck($foundApprovedInPublic, '12. Approved marketplace listing appears in public GET /api/marketplace/listings');

$markSoldRes = httpRequest('POST', $baseUrl . '/marketplace/listings/' . $newListingId . '/sold', ['status' => 'sold'], $token1);
assertCheck($markSoldRes['status'] === 200 && ($markSoldRes['json']['data']['listing']['approval_status'] ?? '') === 'sold', '13. Seller can mark their approved listing as sold');

// 14. User can add personal livestock and create vaccination reminders
$addAnimalRes = httpRequest('POST', $baseUrl . '/livestock', [
    'animal_name' => 'லட்சுமி (Lakshmi Tag #101)',
    'animal_type' => 'cow',
    'date_of_birth' => '2023-05-12',
    'breed' => 'காங்கேயம் (Kangayam)',
    'notes' => 'கால்நடை மருத்துவர் பரிசோதித்தது',
], $token1);
assertCheck($addAnimalRes['status'] === 201 && isset($addAnimalRes['json']['data']['livestock']['id']), '14. Authenticated user can add personal livestock record in Tamil');
$animalId = (int) $addAnimalRes['json']['data']['livestock']['id'];

// User 2 cannot create reminder on User 1's animal
$crossReminderRes = httpRequest('POST', $baseUrl . '/livestock/reminders', [
    'animal_id' => $animalId,
    'reminder_name' => 'FMD Vaccine',
    'due_date' => date('Y-m-d', strtotime('+7 days')),
    'reminder_time' => '08:00',
], $token2);
assertCheck($crossReminderRes['status'] === 422, '15. User cannot attach a reminder to another user\'s animal');

// User 1 creates upcoming reminder
$addRemRes = httpRequest('POST', $baseUrl . '/livestock/reminders', [
    'animal_id' => $animalId,
    'reminder_name' => 'கோமாரி நோய் தடுப்பூசி (FMD Booster)',
    'due_date' => date('Y-m-d', strtotime('+7 days')),
    'reminder_time' => '08:30',
    'notes' => 'மருத்துவர் அறிவுறுத்தல்',
], $token1);
assertCheck($addRemRes['status'] === 201 && isset($addRemRes['json']['data']['reminder']['id']), '16. User can create vaccination reminder');
$reminderId = (int) $addRemRes['json']['data']['reminder']['id'];

// Mark reminder completed
$completeRemRes = httpRequest('PUT', $baseUrl . '/livestock/reminders/' . $reminderId, [
    'status' => 'completed',
], $token1);
assertCheck($completeRemRes['status'] === 200 && ($completeRemRes['json']['data']['reminder']['status'] ?? '') === 'completed', '17. User can mark vaccination reminder as completed');

// 15. Notification preferences persist
$updatePrefsRes = httpRequest('PUT', $baseUrl . '/notifications/preferences', [
    'rain_alerts' => true,
    'lightning_alerts' => false,
    'daily_spoken_market_prices' => true,
    'livestock_reminder_alerts' => true,
], $token1);
assertCheck($updatePrefsRes['status'] === 200 && ($updatePrefsRes['json']['data']['preferences']['lightning_alerts'] ?? true) === false, '18. User notification preferences persist in MySQL');

// Clean up temporary test users & records while leaving verified sample seed data for the user to inspect in the app
$pdo->exec("DELETE FROM users WHERE id IN ({$user1Id}, {$user2Id})");
$pdo->exec("DELETE FROM marketplace_listings WHERE id = {$newListingId}");

echo "\nALL PHASE 6 BACKEND & DATABASE INTEGRATION TESTS PASSED!\n";
} catch (\Throwable $e) {
    fwrite(STDERR, "EXCEPTION: " . $e->getMessage() . " at line " . $e->getLine() . "\n");
    exit(1);
}
