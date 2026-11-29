<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

use App\Models\AdminUser;
use App\Services\AuditLogger;
use App\Services\Validator;

$adminModel = new AdminUser();
$alreadySetup = $adminModel->hasSuperAdmin();
$errorMessage = '';
$successMessage = '';

if (!$alreadySetup && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;

    if (!verify_csrf_token($submittedToken)) {
        $errorMessage = 'Invalid security token (CSRF). Please refresh and try again.';
    } else {
        $fullName = isset($_POST['full_name']) ? Validator::sanitizeString((string) $_POST['full_name'], 120) : '';
        $email = isset($_POST['email']) ? strtolower(trim((string) $_POST['email'])) : '';
        $phone = isset($_POST['phone']) ? trim((string) $_POST['phone']) : '';
        $password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';
        $confirmPassword = isset($_POST['confirm_password']) && is_string($_POST['confirm_password']) ? $_POST['confirm_password'] : '';

        if (mb_strlen($fullName, 'UTF-8') < 2) {
            $errorMessage = 'Please enter the Super Admin full name (at least 2 characters).';
        } elseif (!Validator::validateEmail($email)) {
            $errorMessage = 'Please enter a valid admin email address.';
        } elseif (!Validator::validateStrongPassword($password)) {
            $errorMessage = 'Password must be at least 8 characters and contain uppercase, lowercase, and a number.';
        } elseif ($password !== $confirmPassword) {
            $errorMessage = 'Passwords do not match.';
        } else {
            try {
                $username = preg_replace('/[^a-z0-9_]/', '_', strtolower(explode('@', $email)[0] ?? 'super_admin')) ?: 'super_admin';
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

                $alreadySetup = true;
                $successMessage = 'Initial Super Admin created successfully! This one-time setup page is now permanently disabled.';
            } catch (Throwable $e) {
                $errorMessage = $e->getMessage();
            }
        }
    }
}

$token = csrf_token();
?>
<!DOCTYPE html>
<html lang="ta">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>One-Time Super Admin Setup — Ungalin Nanban</title>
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
                <h1 class="login-title">Initial Super Admin Setup</h1>
                <p class="login-subtitle">உங்களின் நண்பன் • தலைமை நிர்வாகி உருவாக்கம்</p>
            </div>
        </div>

        <?php if ($successMessage !== ''): ?>
            <div class="alert-success" role="status">
                <?php echo e($successMessage); ?>
            </div>
        <?php endif; ?>

        <?php if ($errorMessage !== ''): ?>
            <div class="alert-error" role="alert">
                <?php echo e($errorMessage); ?>
            </div>
        <?php endif; ?>

        <?php if ($alreadySetup): ?>
            <div class="empty-state-box" style="padding: 20px;">
                <div class="empty-state-badge">Setup Locked</div>
                <h3>Super Admin Already Configured</h3>
                <p class="empty-state-text" style="margin-bottom: 16px;">
                    The initial Super Admin account has already been created. For security, this one-time setup page is permanently disabled.
                </p>
                <a href="login.php" class="btn-primary-full" style="display:inline-block;text-decoration:none;text-align:center;">
                    Proceed to Admin Login / உள்நுழைக &rarr;
                </a>
            </div>
        <?php else: ?>
            <form method="POST" action="setup.php" class="login-form" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?php echo e($token); ?>">

                <div class="form-group">
                    <label for="full_name">Super Admin Full Name / முழு பெயர் *</label>
                    <input type="text" id="full_name" name="full_name" placeholder="Surya Mithra" required>
                </div>

                <div class="form-group">
                    <label for="email">Admin Email Address / மின்னஞ்சல் *</label>
                    <input type="email" id="email" name="email" placeholder="admin@ungalinanban.in" required>
                </div>

                <div class="form-group">
                    <label for="phone">Phone Number / தொலைபேசி (Optional)</label>
                    <input type="text" id="phone" name="phone" placeholder="9876543210">
                </div>

                <div class="form-group">
                    <label for="password">Strong Password / கடவுச்சொல் (Min 8 chars, A-Z, a-z, 0-9) *</label>
                    <input type="password" id="password" name="password" placeholder="••••••••••••" required>
                </div>

                <div class="form-group">
                    <label for="confirm_password">Confirm Password / கடவுச்சொல் உறுதிப்படுத்தல் *</label>
                    <input type="password" id="confirm_password" name="confirm_password" placeholder="••••••••••••" required>
                </div>

                <button type="submit" class="btn-primary-full">
                    Create Super Admin Account / கணக்கை உருவாக்கு
                </button>
            </form>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
