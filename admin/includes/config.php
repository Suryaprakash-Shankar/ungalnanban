<?php
declare(strict_types=1);

// Load backend classes
$backendApp = dirname(__DIR__, 2) . '/backend/app';
require_once $backendApp . '/config/Env.php';
require_once $backendApp . '/config/Config.php';
require_once $backendApp . '/config/Database.php';
require_once $backendApp . '/services/Validator.php';
require_once $backendApp . '/services/RateLimiter.php';
require_once $backendApp . '/services/AuditLogger.php';
require_once $backendApp . '/models/User.php';
require_once $backendApp . '/models/AdminUser.php';
require_once $backendApp . '/controllers/AdminAuthController.php';

use App\Config\Config;
use App\Config\Env;

$backendRoot = dirname(__DIR__, 2) . '/backend';
if (is_file($backendRoot . '/.env')) {
    Env::load($backendRoot . '/.env');
} else {
    Env::load($backendRoot . '/.env.example');
}

date_default_timezone_set((string) Config::get('app', 'timezone', 'Asia/Kolkata'));

// Secure Session Configuration
if (session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? null) == 443);

    session_name('UNGALIN_NANBAN_ADMIN_SID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
}

if (!headers_sent()) {
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}

function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return (string) $_SESSION['csrf_token'];
}

function verify_csrf_token(?string $token): bool
{
    if ($token === null || empty($_SESSION['csrf_token'])) {
        return false;
    }
    return hash_equals((string) $_SESSION['csrf_token'], $token);
}

/**
 * Navigation Registry for Admin Modules mapped to permission keys.
 *
 * @return array<string, array{title_en: string, title_ta: string, module_key: string, super_admin_only?: bool, description: string}>
 */
function get_admin_sections(): array
{
    return [
        'dashboard' => [
            'title_en' => 'Dashboard',
            'title_ta' => 'கட்டுப்பாட்டு அறை',
            'module_key' => 'dashboard',
            'description' => 'Live MySQL platform metrics, pending queues, and recent audit activity.',
        ],
        'highway-hazards' => [
            'title_en' => 'Highway Hazards',
            'title_ta' => 'நெடுஞ்சாலை அபாயங்கள்',
            'module_key' => 'highway_hazards',
            'description' => 'Manage accident blackspots, dangerous curves, tollgates, roadworks, and 1 km alert zones.',
        ],
        'market-prices' => [
            'title_en' => 'Market Prices',
            'title_ta' => 'சந்தை விலைகள்',
            'module_key' => 'market_prices',
            'description' => 'Publish verified market prices for Goat, Cow, Chicken, Paddy, and Red Chilli.',
        ],
        'hospitals' => [
            'title_en' => 'Veterinary Hospitals',
            'title_ta' => 'கால்நடை மருத்துவமனைகள்',
            'module_key' => 'veterinary_hospitals',
            'description' => 'Manage district veterinary hospitals, polyclinics, and emergency coordinates.',
        ],
        'mechanics' => [
            'title_en' => 'Mechanics & Shops',
            'title_ta' => 'வாகன பழுதுபார்ப்போர்',
            'module_key' => 'mechanics',
            'description' => 'Directory of verified highway mechanics, puncture shops, towing, and fuel stations.',
        ],
        'government-schemes' => [
            'title_en' => 'Government Schemes',
            'title_ta' => 'அரசு திட்டங்கள்',
            'module_key' => 'government_schemes',
            'description' => 'Curate verified Tamil Nadu and Central schemes with official source URLs.',
        ],
        'vaccination-camps' => [
            'title_en' => 'Vaccination Camps',
            'title_ta' => 'தடுப்பூசி முகாம்கள்',
            'module_key' => 'vaccination_camps',
            'description' => 'Schedule district-wise livestock vaccination camps and track active/expired camps.',
        ],
        'marketplace' => [
            'title_en' => 'Marketplace Moderation',
            'title_ta' => 'கால்நடை சந்தை',
            'module_key' => 'marketplace',
            'description' => 'Review, approve, or reject farmer livestock listings before publication.',
        ],
        'festival-greetings' => [
            'title_en' => 'Festival Greetings',
            'title_ta' => 'பண்டிகை வாழ்த்துகள்',
            'module_key' => 'festival_greetings',
            'description' => 'Manage Tamil & English festival greeting cards, configurable annual dates, and ~40-second spoken greeting templates.',
        ],
        'map-landmarks' => [
            'title_en' => '3D Map & Landmarks',
            'title_ta' => '3D வரைபடம் & இடங்கள்',
            'module_key' => 'map_landmarks',
            'description' => 'Manage Ramanathapuram 3D District Map landmarks, towns, villages, public places, data sources, and layer visibility.',
        ],
        'user-reports' => [
            'title_en' => 'User Reports',
            'title_ta' => 'பயனர் புகார்கள்',
            'module_key' => 'user_reports',
            'description' => 'Review community-reported hazards, price corrections, and marketplace complaints.',
        ],
        'users' => [
            'title_en' => 'Registered Users',
            'title_ta' => 'பயனர்கள்',
            'module_key' => 'users',
            'super_admin_only' => true,
            'description' => 'View OTP-verified mobile app users across all 38 districts of Tamil Nadu.',
        ],
        'districts' => [
            'title_en' => 'Districts (38)',
            'title_ta' => 'மாவட்டங்கள் (38)',
            'module_key' => 'districts',
            'description' => 'Reference directory of all 38 districts of Tamil Nadu.',
        ],
        'staff' => [
            'title_en' => 'Staff Management',
            'title_ta' => 'பணியாளர் மேலாண்மை',
            'module_key' => 'staff',
            'super_admin_only' => true,
            'description' => 'Create staff accounts, assign Super Admin or Data Entry Staff roles, and configure module permissions.',
        ],
        'audit-logs' => [
            'title_en' => 'Audit Logs',
            'title_ta' => 'தணிக்கை பதிவுகள்',
            'module_key' => 'audit_logs',
            'description' => 'Immutable audit trail of logins, data changes, approvals, and permission updates.',
        ],
        'settings' => [
            'title_en' => 'Settings',
            'title_ta' => 'அமைப்புகள்',
            'module_key' => 'settings',
            'super_admin_only' => true,
            'description' => 'System security configuration, domain settings, and API status.',
        ],
    ];
}
