<?php
declare(strict_types=1);

/**
 * Ungalin Nanban (உங்களின் நண்பன்) - One-Time Initial Super Admin Setup Script (CLI)
 *
 * Usage:
 *   C:\xampp\php\php.exe backend\scripts\setup-super-admin.php --email="admin@ungalinanban.in" --name="Super Admin" --password="YourStrongPassword123"
 *
 * Security Rules:
 * - No hardcoded password in source code.
 * - Requires a strong password (min 8 chars, uppercase, lowercase, digit).
 * - Can only run ONCE. Automatically disabled if a Super Admin already exists.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('This script can only be executed from the command line (CLI).');
}

$backendDir = dirname(__DIR__);
require_once $backendDir . '/app/config/Env.php';
require_once $backendDir . '/app/config/Config.php';
require_once $backendDir . '/app/config/Database.php';
require_once $backendDir . '/app/services/Validator.php';
require_once $backendDir . '/app/services/AuditLogger.php';
require_once $backendDir . '/app/models/AdminUser.php';

use App\Config\Env;
use App\Models\AdminUser;
use App\Services\AuditLogger;
use App\Services\Validator;

if (is_file($backendDir . '/.env')) {
    Env::load($backendDir . '/.env');
} else {
    Env::load($backendDir . '/.env.example');
}

$adminModel = new AdminUser();

if ($adminModel->hasSuperAdmin()) {
    fwrite(STDERR, "[BLOCKED] A Super Admin account already exists. One-time setup is permanently disabled.\n");
    exit(1);
}

$options = getopt('', ['email:', 'name:', 'password:', 'username::', 'phone::']);

$email = isset($options['email']) ? trim((string) $options['email']) : '';
$fullName = isset($options['name']) ? trim((string) $options['name']) : '';
$password = isset($options['password']) ? (string) $options['password'] : '';
$username = isset($options['username']) ? trim((string) $options['username']) : '';
$phone = isset($options['phone']) ? trim((string) $options['phone']) : '';

if ($email === '' && defined('STDIN')) {
    echo "Enter Super Admin Email: ";
    $email = trim((string) fgets(STDIN));
}
if ($fullName === '' && defined('STDIN')) {
    echo "Enter Super Admin Full Name: ";
    $fullName = trim((string) fgets(STDIN));
}
if ($password === '' && defined('STDIN')) {
    echo "Enter Strong Password (min 8 chars, uppercase, lowercase, number): ";
    $password = trim((string) fgets(STDIN));
}

if (!Validator::validateEmail($email)) {
    fwrite(STDERR, "[ERROR] Please provide a valid email address (--email=\"admin@ungalinanban.in\").\n");
    exit(1);
}

if (mb_strlen($fullName, 'UTF-8') < 2) {
    fwrite(STDERR, "[ERROR] Full name must be at least 2 characters (--name=\"Super Admin\").\n");
    exit(1);
}

if (!Validator::validateStrongPassword($password)) {
    fwrite(STDERR, "[ERROR] Password must be at least 8 characters and include at least one uppercase letter, one lowercase letter, and one digit.\n");
    exit(1);
}

if ($username === '') {
    $username = preg_replace('/[^a-z0-9_]/', '_', strtolower(explode('@', $email)[0])) ?: 'super_admin';
}

$created = $adminModel->createInitialSuperAdmin([
    'username' => $username,
    'email' => $email,
    'full_name' => $fullName,
    'phone' => $phone,
    'password' => $password,
]);

AuditLogger::logAdminAction(
    (int) $created['id'],
    'setup_super_admin',
    'staff',
    (int) $created['id'],
    ['email' => $created['email'], 'role' => 'super_admin']
);

echo "[SUCCESS] Initial Super Admin created (ID #{$created['id']}, Email: {$created['email']}).\n";
echo "This one-time setup script is now permanently disabled.\n";
exit(0);
