<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

use App\Config\Database;

// Protect admin pages from unauthorized access
$adminUser = require_admin_auth();

$sections = get_admin_sections();
$requestedSection = isset($_GET['section']) && is_string($_GET['section'])
    ? trim($_GET['section'])
    : 'dashboard';

if (!array_key_exists($requestedSection, $sections)) {
    $requestedSection = 'dashboard';
}

$currentSection = $requestedSection;
$pageTitle = $sections[$currentSection]['title_en'];

$pendingListingsCount = 0;
$pendingReportsCount = 0;
try {
    $pdo = Database::getConnection();
    $pendingListingsCount = (int) $pdo->query("SELECT COUNT(*) FROM marketplace_listings WHERE approval_status = 'pending'")->fetchColumn();
    $pendingReportsCount = (int) $pdo->query("SELECT COUNT(*) FROM user_reports WHERE status = 'pending'")->fetchColumn();
} catch (Throwable) {
}

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>
<div class="admin-main">
    <header class="admin-topbar">
        <div class="topbar-left">
            <button type="button" class="sidebar-toggle-btn" id="sidebarToggleBtn" aria-label="Toggle Navigation">
                &#9776;
            </button>
            <div class="topbar-titles">
                <h1 class="page-heading-en"><?php echo e($sections[$currentSection]['title_en']); ?></h1>
                <span class="page-heading-ta"><?php echo e($sections[$currentSection]['title_ta']); ?></span>
            </div>
        </div>
        <div class="topbar-right">
            <!-- Notifications Area -->
            <div class="topbar-notifications" aria-label="Admin Notifications">
                <a href="index.php?section=marketplace" class="notif-pill" title="Pending Marketplace Listings">
                    <span>Marketplace Pending:</span>
                    <strong><?php echo e((string) $pendingListingsCount); ?></strong>
                </a>
                <a href="index.php?section=user-reports" class="notif-pill" title="Pending User Reports">
                    <span>Reports Pending:</span>
                    <strong><?php echo e((string) $pendingReportsCount); ?></strong>
                </a>
            </div>

            <!-- Logged-in Admin Profile Menu -->
            <div class="admin-user-chip">
                <span class="user-role-dot" aria-hidden="true"></span>
                <span class="user-chip-name"><?php echo e((string) ($adminUser['full_name'] ?? 'Admin')); ?></span>
                <span class="user-chip-role">(<?php echo e((string) ($adminUser['role'] ?? 'data_entry_staff')); ?>)</span>
            </div>
            <a href="logout.php" class="btn-topbar-logout">Logout</a>
        </div>
    </header>

    <main class="admin-content">
        <?php if (!can_access_admin_section($adminUser, $currentSection)): ?>
            <section class="module-foundation-card">
                <div class="empty-state-box">
                    <div class="empty-state-badge" style="background:#DC2626;">403 Access Restricted</div>
                    <h3>Module Permission Required</h3>
                    <p class="empty-state-ta">இந்தப் பிரிவை அணுக உங்களுக்கு அனுமதி இல்லை</p>
                    <p class="empty-state-text">
                        Your account role (<code><?php echo e((string) ($adminUser['role'] ?? '')); ?></code>) does not have permission to access <strong><?php echo e($sections[$currentSection]['title_en']); ?></strong>. Please contact a Super Admin to request module access.
                    </p>
                </div>
            </section>
        <?php elseif ($currentSection === 'dashboard'): ?>
            <?php require __DIR__ . '/pages/dashboard.php'; ?>
        <?php elseif ($currentSection === 'users'): ?>
            <?php require __DIR__ . '/pages/users.php'; ?>
        <?php elseif ($currentSection === 'districts'): ?>
            <?php require __DIR__ . '/pages/section-placeholder.php'; ?>
        <?php else: ?>
            <?php require __DIR__ . '/pages/crud-module.php'; ?>
        <?php endif; ?>
    </main>
<?php
require_once __DIR__ . '/includes/footer.php';
