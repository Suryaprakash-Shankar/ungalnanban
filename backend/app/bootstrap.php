<?php
declare(strict_types=1);

// Load vendor autoloader (PHPMailer)
$vendorAutoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($vendorAutoload)) {
    require_once $vendorAutoload;
}

// PSR-4 style autoloader for App\* namespace
spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    $baseDir = __DIR__ . DIRECTORY_SEPARATOR;

    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relativeClass = substr($class, strlen($prefix));
    $parts = explode('\\', $relativeClass);
    $fileName = array_pop($parts) . '.php';
    $subDir = strtolower(implode(DIRECTORY_SEPARATOR, $parts));

    $filePath = $baseDir . ($subDir !== '' ? $subDir . DIRECTORY_SEPARATOR : '') . $fileName;

    if (is_file($filePath)) {
        require_once $filePath;
    }
});

use App\Config\Config;
use App\Config\Env;
use App\Controllers\AdminAuthController;
use App\Controllers\AdminHazardController;
use App\Controllers\AdminHospitalController;
use App\Controllers\AdminMarketplaceController;
use App\Controllers\AdminMarketPriceController;
use App\Controllers\AdminMechanicController;
use App\Controllers\AdminReportController;
use App\Controllers\AdminSchemeController;
use App\Controllers\AdminStaffController;
use App\Controllers\AdminVaccinationCampController;
use App\Controllers\AssistantController;
use App\Controllers\AuthController;
use App\Controllers\DistrictController;
use App\Controllers\GreetingController;
use App\Controllers\HazardController;
use App\Controllers\HealthController;
use App\Controllers\LivestockController;
use App\Controllers\MapController;
use App\Controllers\MarketplaceController;
use App\Controllers\RuralServiceController;
use App\Controllers\WeatherController;
use App\Middleware\CorsMiddleware;
use App\Middleware\ErrorHandler;
use App\Services\Router;

// Load environment configuration (.env fallback to .env.example defaults)
$rootDir = dirname(__DIR__);
if (is_file($rootDir . '/.env')) {
    Env::load($rootDir . '/.env');
} else {
    Env::load($rootDir . '/.env.example');
}

date_default_timezone_set((string) Config::get('app', 'timezone', 'Asia/Kolkata'));

ErrorHandler::register();
CorsMiddleware::handle();

$router = new Router();

// ============================================================================
// Phase 1 REST API Endpoints
// ============================================================================
$router->get('/', static function (): void {
    Response::json([
        'success' => true,
        'message' => 'Ungalin Nanban API is live and operational on Render',
        'version' => '1.3.0',
        'documentation' => 'https://github.com/Suryaprakash-Shankar/ungalnanban',
        'endpoints' => [
            'health' => '/api/health',
            'districts' => '/api/districts',
            'weather' => '/api/weather',
            'market_prices' => '/api/market-prices',
            'map' => '/api/map/ramanathapuram'
        ]
    ], 200);
});

$router->get('/api', static function (): void {
    Response::json([
        'success' => true,
        'message' => 'Ungalin Nanban REST API Base'
    ], 200);
});

$router->get('/api/health', static function (): void {
    (new HealthController())->check();
});

$router->get('/api/districts', static function (): void {
    (new DistrictController())->index();
});

// ============================================================================
// Phase 2 Authentication & User Registration Endpoints
// ============================================================================
$router->post('/api/auth/request-otp', static function (): void {
    (new AuthController())->requestOtp();
});

$router->post('/api/auth/resend-otp', static function (): void {
    (new AuthController())->resendOtp();
});

$router->post('/api/auth/verify-otp', static function (): void {
    (new AuthController())->verifyOtp();
});

$router->post('/api/auth/register', static function (): void {
    (new AuthController())->register();
});

$router->get('/api/auth/me', static function (): void {
    (new AuthController())->me();
});

$router->post('/api/auth/logout', static function (): void {
    (new AuthController())->logout();
});

$router->post('/api/auth/delete-account', static function (): void {
    (new AuthController())->requestAccountDeletion();
});

// Public Market Prices endpoint for mobile app
$router->get('/api/market-prices', static function (): void {
    (new AdminMarketPriceController())->publicIndex();
});

// Phase 4: Public Active Highway Hazards Synchronization Endpoint
$router->get('/api/hazards/active', static function (): void {
    (new HazardController())->active();
});

// ============================================================================
// Phase 6 Agriculture, Livestock, Weather, Rural Services & Marketplace APIs
// ============================================================================
$router->get('/api/weather', static function (): void {
    (new WeatherController())->show();
});

$router->get('/api/schemes', static function (): void {
    (new RuralServiceController())->schemes();
});

$router->get('/api/vaccination-camps', static function (): void {
    (new RuralServiceController())->vaccinationCamps();
});

$router->get('/api/veterinary-hospitals', static function (): void {
    (new RuralServiceController())->veterinaryHospitals();
});

$router->get('/api/mechanics', static function (): void {
    (new RuralServiceController())->mechanics();
});

// Livestock Marketplace (User-facing + Seller Management)
$router->get('/api/marketplace/listings', static function (): void {
    (new MarketplaceController())->index();
});

$router->post('/api/marketplace/listings', static function (): void {
    (new MarketplaceController())->store();
});

$router->get('/api/marketplace/my-listings', static function (): void {
    (new MarketplaceController())->myListings();
});

$router->put('/api/marketplace/listings/{id}', static function (array $params): void {
    (new MarketplaceController())->update((int) $params['id']);
});

$router->post('/api/marketplace/listings/{id}/sold', static function (array $params): void {
    (new MarketplaceController())->markSold((int) $params['id']);
});

// Personal Livestock & Vaccination Reminders
$router->get('/api/livestock', static function (): void {
    (new LivestockController())->listLivestock();
});

$router->post('/api/livestock', static function (): void {
    (new LivestockController())->storeLivestock();
});

$router->delete('/api/livestock/{id}', static function (array $params): void {
    (new LivestockController())->destroyLivestock((int) $params['id']);
});

$router->get('/api/livestock/reminders', static function (): void {
    (new LivestockController())->listReminders();
});

$router->post('/api/livestock/reminders', static function (): void {
    (new LivestockController())->storeReminder();
});

$router->put('/api/livestock/reminders/{id}', static function (array $params): void {
    (new LivestockController())->updateReminder((int) $params['id']);
});

$router->delete('/api/livestock/reminders/{id}', static function (array $params): void {
    (new LivestockController())->destroyReminder((int) $params['id']);
});

// User Notification Preferences
$router->get('/api/notifications/preferences', static function (): void {
    (new LivestockController())->getNotificationPreferences();
});

$router->put('/api/notifications/preferences', static function (): void {
    (new LivestockController())->updateNotificationPreferences();
});

// ============================================================================
// Phase 7 Gemini AI Assistant, Personalized Birthday & Festival Greetings APIs
// ============================================================================
$router->post('/api/assistant/chat', static function (): void {
    (new AssistantController())->chat();
});

$router->get('/api/assistant/history', static function (): void {
    (new AssistantController())->history();
});

$router->delete('/api/assistant/history', static function (): void {
    (new AssistantController())->clearHistory();
});

$router->get('/api/greetings/festivals', static function (): void {
    (new GreetingController())->festivals();
});

$router->get('/api/greetings/birthday', static function (): void {
    (new GreetingController())->birthday();
});

$router->get('/api/user/greeting-preferences', static function (): void {
    (new GreetingController())->getPreferences();
});

$router->put('/api/user/greeting-preferences', static function (): void {
    (new GreetingController())->updatePreferences();
});

// ============================================================================
// Phase 8 Ramanathapuram 3D District Map & Location-Based Endpoints
// ============================================================================
$router->get('/api/map/ramanathapuram', static function (): void {
    (new MapController())->districtOverview();
});

$router->get('/api/map/ramanathapuram/boundary', static function (): void {
    (new MapController())->boundaryGeoJson();
});

$router->get('/api/map/ramanathapuram/search', static function (): void {
    (new MapController())->search();
});

$router->post('/api/map/reports', static function (): void {
    (new MapController())->submitReport();
});

// ============================================================================
// Phase 3 Protected Admin REST API Endpoints
// ============================================================================
$router->post('/api/admin/login', static function (): void {
    (new AdminAuthController())->login();
});

$router->post('/api/admin/logout', static function (): void {
    (new AdminAuthController())->logout();
});

$router->get('/api/admin/me', static function (): void {
    (new AdminAuthController())->me();
});

$router->get('/api/admin/dashboard', static function (): void {
    (new AdminAuthController())->dashboard();
});

// 1. Highway Hazards CRUD
$router->get('/api/admin/hazards', static function (): void {
    (new AdminHazardController())->index();
});
$router->post('/api/admin/hazards', static function (): void {
    (new AdminHazardController())->store();
});
$router->get('/api/admin/hazards/{id}', static function (array $params): void {
    (new AdminHazardController())->show((int) $params['id']);
});
$router->put('/api/admin/hazards/{id}', static function (array $params): void {
    (new AdminHazardController())->update((int) $params['id']);
});
$router->delete('/api/admin/hazards/{id}', static function (array $params): void {
    (new AdminHazardController())->destroy((int) $params['id']);
});

// 2. Market Prices CRUD
$router->get('/api/admin/market-prices', static function (): void {
    (new AdminMarketPriceController())->index();
});
$router->post('/api/admin/market-prices', static function (): void {
    (new AdminMarketPriceController())->store();
});
$router->get('/api/admin/market-prices/{id}', static function (array $params): void {
    (new AdminMarketPriceController())->show((int) $params['id']);
});
$router->put('/api/admin/market-prices/{id}', static function (array $params): void {
    (new AdminMarketPriceController())->update((int) $params['id']);
});
$router->delete('/api/admin/market-prices/{id}', static function (array $params): void {
    (new AdminMarketPriceController())->destroy((int) $params['id']);
});

// 3. Veterinary Hospitals CRUD
$router->get('/api/admin/hospitals', static function (): void {
    (new AdminHospitalController())->index();
});
$router->post('/api/admin/hospitals', static function (): void {
    (new AdminHospitalController())->store();
});
$router->get('/api/admin/hospitals/{id}', static function (array $params): void {
    (new AdminHospitalController())->show((int) $params['id']);
});
$router->put('/api/admin/hospitals/{id}', static function (array $params): void {
    (new AdminHospitalController())->update((int) $params['id']);
});
$router->delete('/api/admin/hospitals/{id}', static function (array $params): void {
    (new AdminHospitalController())->destroy((int) $params['id']);
});

// 4. Mechanics & Puncture Shops CRUD
$router->get('/api/admin/mechanics', static function (): void {
    (new AdminMechanicController())->index();
});
$router->post('/api/admin/mechanics', static function (): void {
    (new AdminMechanicController())->store();
});
$router->get('/api/admin/mechanics/{id}', static function (array $params): void {
    (new AdminMechanicController())->show((int) $params['id']);
});
$router->put('/api/admin/mechanics/{id}', static function (array $params): void {
    (new AdminMechanicController())->update((int) $params['id']);
});
$router->delete('/api/admin/mechanics/{id}', static function (array $params): void {
    (new AdminMechanicController())->destroy((int) $params['id']);
});

// 5. Government Schemes CRUD
$router->get('/api/admin/schemes', static function (): void {
    (new AdminSchemeController())->index();
});
$router->post('/api/admin/schemes', static function (): void {
    (new AdminSchemeController())->store();
});
$router->get('/api/admin/schemes/{id}', static function (array $params): void {
    (new AdminSchemeController())->show((int) $params['id']);
});
$router->put('/api/admin/schemes/{id}', static function (array $params): void {
    (new AdminSchemeController())->update((int) $params['id']);
});
$router->delete('/api/admin/schemes/{id}', static function (array $params): void {
    (new AdminSchemeController())->destroy((int) $params['id']);
});

// 6. Vaccination Camps CRUD
$router->get('/api/admin/vaccination-camps', static function (): void {
    (new AdminVaccinationCampController())->index();
});
$router->post('/api/admin/vaccination-camps', static function (): void {
    (new AdminVaccinationCampController())->store();
});
$router->get('/api/admin/vaccination-camps/{id}', static function (array $params): void {
    (new AdminVaccinationCampController())->show((int) $params['id']);
});
$router->put('/api/admin/vaccination-camps/{id}', static function (array $params): void {
    (new AdminVaccinationCampController())->update((int) $params['id']);
});
$router->delete('/api/admin/vaccination-camps/{id}', static function (array $params): void {
    (new AdminVaccinationCampController())->destroy((int) $params['id']);
});

// 7. Marketplace Listing Moderation
$router->get('/api/admin/marketplace/listings', static function (): void {
    (new AdminMarketplaceController())->index();
});
$router->post('/api/admin/marketplace/listings', static function (): void {
    (new AdminMarketplaceController())->store();
});
$router->get('/api/admin/marketplace/listings/{id}', static function (array $params): void {
    (new AdminMarketplaceController())->show((int) $params['id']);
});
$router->post('/api/admin/marketplace/listings/{id}/approve', static function (array $params): void {
    (new AdminMarketplaceController())->approve((int) $params['id']);
});
$router->post('/api/admin/marketplace/listings/{id}/reject', static function (array $params): void {
    (new AdminMarketplaceController())->reject((int) $params['id']);
});

// 8. User Reports & Feedback
$router->get('/api/admin/reports', static function (): void {
    (new AdminReportController())->index();
});
$router->post('/api/admin/reports', static function (): void {
    (new AdminReportController())->store();
});
$router->get('/api/admin/reports/{id}', static function (array $params): void {
    (new AdminReportController())->show((int) $params['id']);
});
$router->put('/api/admin/reports/{id}', static function (array $params): void {
    (new AdminReportController())->update((int) $params['id']);
});

// 9. Staff Management, Audit Logs & Registered Users
$router->get('/api/admin/staff', static function (): void {
    (new AdminStaffController())->index();
});
$router->post('/api/admin/staff', static function (): void {
    (new AdminStaffController())->store();
});
$router->get('/api/admin/staff/{id}', static function (array $params): void {
    (new AdminStaffController())->show((int) $params['id']);
});
$router->put('/api/admin/staff/{id}', static function (array $params): void {
    (new AdminStaffController())->update((int) $params['id']);
});
$router->get('/api/admin/audit-logs', static function (): void {
    (new AdminStaffController())->auditLogs();
});
$router->get('/api/admin/users', static function (): void {
    (new AdminStaffController())->users();
});

// 10. Phase 7: Festival Greetings CRUD
$router->get('/api/admin/festival-greetings', static function (): void {
    (new GreetingController())->adminIndex();
});
$router->post('/api/admin/festival-greetings', static function (): void {
    (new GreetingController())->adminStore();
});
$router->get('/api/admin/festival-greetings/{id}', static function (array $params): void {
    (new GreetingController())->adminShow((int) $params['id']);
});
$router->put('/api/admin/festival-greetings/{id}', static function (array $params): void {
    (new GreetingController())->adminUpdate((int) $params['id']);
});
$router->delete('/api/admin/festival-greetings/{id}', static function (array $params): void {
    (new GreetingController())->adminDestroy((int) $params['id']);
});

// 11. Phase 8: Ramanathapuram 3D Map Landmarks, Layer Settings & Report Approval
$router->get('/api/admin/map/landmarks', static function (): void {
    (new MapController())->adminListLandmarks();
});
$router->post('/api/admin/map/landmarks', static function (): void {
    (new MapController())->adminStoreLandmark();
});
$router->get('/api/admin/map/landmarks/{id}', static function (array $params): void {
    (new MapController())->adminShowLandmark((int) $params['id']);
});
$router->put('/api/admin/map/landmarks/{id}', static function (array $params): void {
    (new MapController())->adminUpdateLandmark((int) $params['id']);
});
$router->delete('/api/admin/map/landmarks/{id}', static function (array $params): void {
    (new MapController())->adminDestroyLandmark((int) $params['id']);
});
$router->get('/api/admin/map/layers', static function (): void {
    (new MapController())->adminListLayers();
});
$router->put('/api/admin/map/layers/{id}', static function (array $params): void {
    (new MapController())->adminUpdateLayer((int) $params['id']);
});
$router->post('/api/admin/reports/{id}/approve-map-report', static function (array $params): void {
    (new MapController())->adminApproveMapReport((int) $params['id']);
});

return $router;
