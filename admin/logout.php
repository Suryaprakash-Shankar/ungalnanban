<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

use App\Services\AuditLogger;

$currentAdmin = get_current_admin();
if ($currentAdmin !== null) {
    AuditLogger::logAdminAction(
        (int) $currentAdmin['id'],
        'logout',
        'auth',
        (int) $currentAdmin['id'],
        ['email' => $currentAdmin['email']]
    );
}

$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'],
        $params['domain'],
        $params['secure'],
        $params['httponly']
    );
}

session_destroy();

header('Location: login.php');
exit;
