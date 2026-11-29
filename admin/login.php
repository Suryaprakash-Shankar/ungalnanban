<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

use App\Models\AdminUser;

if (is_admin_logged_in()) {
    header('Location: index.php');
    exit;
}

$hasSuperAdmin = false;
try {
    $hasSuperAdmin = (new AdminUser())->hasSuperAdmin();
} catch (Throwable) {
    $hasSuperAdmin = false;
}

$errorMessage = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
        ? $_POST['csrf_token']
        : null;

    if (!verify_csrf_token($submittedToken)) {
        $errorMessage = 'Invalid security token (CSRF). Please refresh and try again.';
    } else {
        $email = isset($_POST['email']) && is_string($_POST['email']) ? $_POST['email'] : '';
        $password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';

        $result = attempt_admin_login($email, $password);
        if ($result['success']) {
            header('Location: index.php');
            exit;
        }
        $errorMessage = $result['message'];
    }
}

$token = csrf_token();
?>
<!DOCTYPE html>
<html lang="ta">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Login — Ungalin Nanban (உங்களின் நண்பன்)</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Noto+Sans+Tamil:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/admin.css">
</head>
<body class="login-page-body">
<div class="login-container">
    <div class="login-card">
        <div class="login-brand">
            <div class="brand-logo brand-logo-lg" aria-hidden="true">உ</div>
            <div>
                <h1 class="login-title">Ungalin Nanban</h1>
                <p class="login-subtitle">உங்களின் நண்பன் • நிர்வாக நுழைவு (Admin Portal)</p>
            </div>
        </div>

        <?php if ($errorMessage !== ''): ?>
            <div class="alert-error" role="alert">
                <?php echo e($errorMessage); ?>
            </div>
        <?php endif; ?>

        <?php if (!$hasSuperAdmin): ?>
            <div class="alert-warning" role="status" style="margin-bottom:16px;">
                <strong>First-Time Setup Required:</strong> No Super Admin exists yet.
                <a href="setup.php" style="color:#EA580C;font-weight:700;display:block;margin-top:4px;">
                    Run One-Time Super Admin Setup &rarr;
                </a>
            </div>
        <?php endif; ?>

        <form method="POST" action="login.php" class="login-form" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?php echo e($token); ?>">

            <div class="form-group">
                <label for="email">Admin Email Address / நிர்வாக மின்னஞ்சல்</label>
                <input
                    type="email"
                    id="email"
                    name="email"
                    placeholder="admin@ungalinanban.in"
                    required
                >
            </div>

            <div class="form-group">
                <label for="password">Password / கடவுச்சொல்</label>
                <input
                    type="password"
                    id="password"
                    name="password"
                    placeholder="••••••••••••"
                    required
                >
            </div>

            <button type="submit" class="btn-primary-full">
                Sign In to Admin Portal / உள்நுழைக
            </button>
        </form>

        <p class="login-footnote">
            Protected with PDO prepared statements, <code>password_verify()</code>, rate limiting, CSRF token validation, and HttpOnly session cookies.
        </p>
    </div>
</div>
</body>
</html>
