<?php
declare(strict_types=1);

/**
 * Phase 8 End-to-End Test Suite:
 * Ramanathapuram 3D District Map & Location-Based Features
 */

require_once __DIR__ . '/../app/bootstrap.php';

use App\Config\Database;
use App\Models\UserSession;
use App\Models\AdminUser;

$db = Database::getConnection();
$sessionModel = new UserSession();
$adminModel = new AdminUser();

echo "========================================================\n";
echo " Ungalin Nanban — Phase 8 End-to-End Test Suite\n";
echo " Ramanathapuram 3D District Map & Location-Based Features\n";
echo "========================================================\n\n";

$testsPassed = 0;
$testsTotal = 0;

function assertCondition(bool $cond, string $title, ?string $detail = null): void {
    global $testsPassed, $testsTotal;
    $testsTotal++;
    if ($cond) {
        $testsPassed++;
        echo " [PASS] #{$testsTotal}: {$title}\n";
    } else {
        echo " [FAIL] #{$testsTotal}: {$title}\n";
        if ($detail !== null) {
            echo "        Detail: {$detail}\n";
        }
    }
}

// Ensure test user exists
$userStmt = $db->query("SELECT id, email, full_name FROM users WHERE is_active = 1 LIMIT 1");
$testUser = $userStmt->fetch();
if (!$testUser) {
    die("Error: No active user found for Phase 8 tests.\n");
}
$userToken = $sessionModel->createSession((int) $testUser['id']);

// Ensure super admin exists
$adminStmt = $db->query("SELECT id, username FROM admin_users WHERE role = 'super_admin' AND is_active = 1 LIMIT 1");
$testAdmin = $adminStmt->fetch();
if (!$testAdmin) {
    die("Error: No super admin found for Phase 8 tests.\n");
}
$adminToken = $adminModel->createAdminSession((int) $testAdmin['id']);

$baseUrl = 'http://127.0.0.1:8000';

function callHttp(string $url, string $method = 'GET', ?array $body = null, ?string $bearerToken = null): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    $headers = [
        'Accept: application/json',
        'Content-Type: application/json; charset=utf-8',
    ];
    if ($bearerToken !== null) {
        $headers[] = 'Authorization: Bearer ' . $bearerToken;
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    if ($body !== null && in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $raw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json = is_string($raw) ? json_decode($raw, true) : null;
    return ['status' => $code, 'data' => $json];
}

// 1. GET /api/map/ramanathapuram
$res1 = callHttp("{$baseUrl}/api/map/ramanathapuram", 'GET');
assertCondition($res1['status'] === 200, "GET /api/map/ramanathapuram responds HTTP 200");
assertCondition(isset($res1['data']['data']['district']['name_ta']) && $res1['data']['data']['district']['district_id'] === 21, "District is Ramanathapuram (ID 21)");
assertCondition(isset($res1['data']['data']['markers']) && count($res1['data']['data']['markers']) >= 10, "Returns at least 10 verified district markers (actual: " . count($res1['data']['data']['markers'] ?? []) . ")");
assertCondition(isset($res1['data']['data']['layers']['district_boundary']), "Map layer settings include 'district_boundary'");
assertCondition(isset($res1['data']['data']['attribution']['boundary_data']), "Attribution acknowledges OpenStreetMap ODbL boundary");

// 2. GET /api/map/ramanathapuram/boundary
$res2 = callHttp("{$baseUrl}/api/map/ramanathapuram/boundary", 'GET');
assertCondition($res2['status'] === 200, "GET /api/map/ramanathapuram/boundary responds HTTP 200");
assertCondition(isset($res2['data']['data']['type']) && $res2['data']['data']['type'] === 'FeatureCollection', "Returns verified FeatureCollection GeoJSON");

// 3. Search: GET /api/map/ramanathapuram/search?q=பரமக்குடி
$res3 = callHttp("{$baseUrl}/api/map/ramanathapuram/search?q=" . urlencode('பரமக்குடி'), 'GET');
assertCondition($res3['status'] === 200, "Search in Tamil 'பரமக்குடி' responds HTTP 200");
assertCondition(!empty($res3['data']['data']['items']), "Tamil search finds Paramakudi records");

// 4. Search: GET /api/map/ramanathapuram/search?q=Rameswaram
$res4 = callHttp("{$baseUrl}/api/map/ramanathapuram/search?q=Rameswaram", 'GET');
assertCondition($res4['status'] === 200, "Search in English 'Rameswaram' responds HTTP 200");
assertCondition(!empty($res4['data']['data']['items']), "English search finds Rameswaram records");

// 5. Submit Road Hazard Report: POST /api/map/reports
$reportPayload = [
    'report_type' => 'new_highway_hazard',
    'hazard_subtype' => 'pothole',
    'report_title' => 'Test Hazard NH-87 near Uchipuli',
    'road_name' => 'NH-87 Madurai-Dhanushkodi Rd',
    'description' => 'Large pothole reported on left lane towards Mandapam.',
    'latitude' => 9.351234,
    'longitude' => 78.961234
];
$res5 = callHttp("{$baseUrl}/api/map/reports", 'POST', $reportPayload, $userToken);
assertCondition($res5['status'] === 201, "POST /api/map/reports creates new pending report (HTTP 201)");
$newReportId = (int) ($res5['data']['data']['report_id'] ?? 0);
assertCondition($newReportId > 0, "Created report ID is valid ({$newReportId})");

// Verify report is 'pending' in database and NOT yet in highway_hazards
$repRow = $db->query("SELECT status, report_type FROM user_reports WHERE id = {$newReportId}")->fetch();
assertCondition($repRow && $repRow['status'] === 'pending', "Report status is 'pending' (moderation queue)");

// 6. Admin Approve Map Report: POST /api/admin/reports/{id}/approve-map-report
$res6 = callHttp("{$baseUrl}/api/admin/reports/{$newReportId}/approve-map-report", 'POST', [
    'admin_response' => 'Verified by NHAI inspection team and published.'
], $adminToken);
assertCondition($res6['status'] === 200, "Admin approves map report (HTTP 200)");
$repRowAfter = $db->query("SELECT status, admin_response FROM user_reports WHERE id = {$newReportId}")->fetch();
assertCondition($repRowAfter && $repRowAfter['status'] === 'resolved', "Report status transitioned to 'resolved'");

// Verify published to highway_hazards
$hazardRow = $db->query("SELECT id, title, highway_name FROM highway_hazards WHERE title LIKE '%Test Hazard NH-87%' ORDER BY id DESC LIMIT 1")->fetch();
assertCondition($hazardRow !== false, "Hazard was successfully published to highway_hazards table");

// 7. Admin Toggle Map Layer: PUT /api/admin/map/layers/1
$res7 = callHttp("{$baseUrl}/api/admin/map/layers/1", 'PUT', [
    'is_enabled' => 1,
    'data_source_name' => 'OpenStreetMap Contributors (Updated Test)'
], $adminToken);
assertCondition($res7['status'] === 200, "Admin updates map layer setting (HTTP 200)");

echo "\n--------------------------------------------------------\n";
echo " Phase 8 Test Results: {$testsPassed} / {$testsTotal} passed.\n";
echo "--------------------------------------------------------\n\n";

if ($testsPassed === $testsTotal) {
    echo " ALL PHASE 8 REQUIREMENTS VERIFIED SUCCESSFULLY!\n";
    exit(0);
} else {
    echo " SOME TESTS FAILED.\n";
    exit(1);
}
