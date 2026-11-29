<?php
declare(strict_types=1);

use App\Config\Database;
use App\Controllers\AdminAuthController;

$stats = [
    'total_registered_users' => 0,
    'verified_users' => 0,
    'active_users' => 0,
    'total_highway_hazards' => 0,
    'active_highway_hazards' => 0,
    'total_market_price_records' => 0,
    'total_veterinary_hospitals' => 0,
    'total_mechanics' => 0,
    'total_government_schemes' => 0,
    'total_vaccination_camps' => 0,
    'pending_marketplace_listings' => 0,
    'pending_user_reports' => 0,
];
$recentLogs = [];

try {
    $pdo = Database::getConnection();
    $stats = AdminAuthController::queryDashboardStats($pdo);

    $auditStmt = $pdo->query(
        'SELECT l.id, a.full_name AS admin_name, l.action, l.module, l.entity_id, l.ip_address, l.created_at
         FROM audit_logs l
         LEFT JOIN admin_users a ON a.id = l.actor_admin_id
         ORDER BY l.id DESC
         LIMIT 10'
    );
    $recentLogs = $auditStmt !== false ? $auditStmt->fetchAll() : [];
} catch (Throwable) {
    // Default to 0 when database is unreachable
}

$dashboardCards = [
    [
        'title_en' => 'Total Registered Users',
        'title_ta' => 'மொத்த பதிவுசெய்த பயனர்கள்',
        'value' => (string) $stats['total_registered_users'],
        'badge' => 'MySQL Live',
        'accent' => 'navy',
        'link' => 'index.php?section=users',
        'desc' => 'Total user accounts registered in the system.',
    ],
    [
        'title_en' => 'Verified Users',
        'title_ta' => 'மின்னஞ்சல் சரிபார்க்கப்பட்டோர்',
        'value' => (string) $stats['verified_users'],
        'badge' => 'OTP Verified',
        'accent' => 'green',
        'link' => 'index.php?section=users',
        'desc' => 'Users who verified their email address via 6-digit OTP.',
    ],
    [
        'title_en' => 'Active Users',
        'title_ta' => 'செயலில் உள்ள பயனர்கள்',
        'value' => (string) $stats['active_users'],
        'badge' => 'Active',
        'accent' => 'green',
        'link' => 'index.php?section=users',
        'desc' => 'Registered users currently in active account status.',
    ],
    [
        'title_en' => 'Total Highway Hazards',
        'title_ta' => 'மொத்த நெடுஞ்சாலை அபாயங்கள்',
        'value' => (string) $stats['total_highway_hazards'],
        'badge' => 'All Records',
        'accent' => 'orange',
        'link' => 'index.php?section=highway-hazards',
        'desc' => 'Total road hazard locations recorded across Tamil Nadu highways.',
    ],
    [
        'title_en' => 'Active Highway Hazards',
        'title_ta' => 'செயலில் உள்ள நெடுஞ்சாலை அபாயங்கள்',
        'value' => (string) $stats['active_highway_hazards'],
        'badge' => '1 km Alert Ready',
        'accent' => 'orange',
        'link' => 'index.php?section=highway-hazards',
        'desc' => 'Currently active hazard alerts ready for 1 km driver warnings.',
    ],
    [
        'title_en' => 'Total Market Price Records',
        'title_ta' => 'மொத்த சந்தை விலை பதிவுகள்',
        'value' => (string) $stats['total_market_price_records'],
        'badge' => 'Active Prices',
        'accent' => 'green',
        'link' => 'index.php?section=market-prices',
        'desc' => 'Verified price entries for Goat, Cow, Chicken, Paddy, and Red Chilli.',
    ],
    [
        'title_en' => 'Total Veterinary Hospitals',
        'title_ta' => 'கால்நடை மருத்துவமனைகள்',
        'value' => (string) $stats['total_veterinary_hospitals'],
        'badge' => 'Directory',
        'accent' => 'navy',
        'link' => 'index.php?section=hospitals',
        'desc' => 'Government and regional veterinary hospitals across 38 districts.',
    ],
    [
        'title_en' => 'Total Mechanics',
        'title_ta' => 'வாகன பழுதுபார்ப்போர் & கடைகள்',
        'value' => (string) $stats['total_mechanics'],
        'badge' => 'Roadside Help',
        'accent' => 'navy',
        'link' => 'index.php?section=mechanics',
        'desc' => 'Verified mechanics, puncture shops, towing, and fuel stations.',
    ],
    [
        'title_en' => 'Total Government Schemes',
        'title_ta' => 'அரசு நலத்திட்டங்கள்',
        'value' => (string) $stats['total_government_schemes'],
        'badge' => 'Verified Sources',
        'accent' => 'green',
        'link' => 'index.php?section=government-schemes',
        'desc' => 'Agricultural, livestock, and rural welfare schemes.',
    ],
    [
        'title_en' => 'Total Vaccination Camps',
        'title_ta' => 'தடுப்பூசி முகாம்கள்',
        'value' => (string) $stats['total_vaccination_camps'],
        'badge' => 'Scheduled',
        'accent' => 'green',
        'link' => 'index.php?section=vaccination-camps',
        'desc' => 'District-wise livestock vaccination camps.',
    ],
    [
        'title_en' => 'Pending Marketplace Listings',
        'title_ta' => 'நிலுவையில் உள்ள சந்தை பட்டியல்கள்',
        'value' => (string) $stats['pending_marketplace_listings'],
        'badge' => 'Moderation Queue',
        'accent' => 'orange',
        'link' => 'index.php?section=marketplace',
        'desc' => 'Goat and cow listings awaiting admin approval or rejection.',
    ],
    [
        'title_en' => 'Pending User Reports',
        'title_ta' => 'நிலுவையில் உள்ள பயனர் புகார்கள்',
        'value' => (string) $stats['pending_user_reports'],
        'badge' => 'Action Required',
        'accent' => 'orange',
        'link' => 'index.php?section=user-reports',
        'desc' => 'Community feedback and data accuracy reports awaiting review.',
    ],
];
?>

<section class="dashboard-welcome-banner">
    <div class="welcome-content">
        <span class="welcome-kicker">ADMINISTRATION &amp; DATA MANAGEMENT PORTAL</span>
        <h2>Welcome, <?php echo e((string) ($adminUser['full_name'] ?? 'Administrator')); ?> (உங்களின் நண்பன் நிர்வாக மையம்)</h2>
        <p>
            All 12 statistics below are queried live from the MySQL database. Use the sidebar or module cards to add, edit, moderate, and audit statewide records.
        </p>
    </div>
    <div class="welcome-meta">
        <div class="meta-stat">
            <span class="meta-stat-value">38</span>
            <span class="meta-stat-label">Tamil Nadu Districts / தமிழ்நாடு மாவட்டங்கள்</span>
        </div>
    </div>
</section>

<section class="summary-grid" aria-label="12 Real MySQL Dashboard Statistics">
    <?php foreach ($dashboardCards as $card): ?>
        <article class="summary-card accent-<?php echo e($card['accent']); ?>">
            <div class="summary-card-header">
                <div>
                    <h3 class="summary-title-en"><?php echo e($card['title_en']); ?></h3>
                    <p class="summary-title-ta"><?php echo e($card['title_ta']); ?></p>
                </div>
                <span class="summary-badge badge-<?php echo e($card['accent']); ?>">
                    <?php echo e($card['badge']); ?>
                </span>
            </div>
            <div class="summary-value">
                <?php echo e($card['value']); ?>
            </div>
            <p class="summary-desc"><?php echo e($card['desc']); ?></p>
            <div class="summary-card-footer">
                <a href="<?php echo e($card['link']); ?>" class="summary-link">
                    Manage Module / பிரிவைத் திற &rarr;
                </a>
            </div>
        </article>
    <?php endforeach; ?>
</section>

<section class="dashboard-panels">
    <div class="panel-card">
        <div class="panel-header">
            <div>
                <h3>Recent Admin Audit Activity (சமீபத்திய தணிக்கை பதிவுகள்)</h3>
                <p class="panel-subtitle">Last 10 actions recorded in <code>audit_logs</code></p>
            </div>
            <a href="index.php?section=audit-logs" class="btn-secondary">View All Audit Logs &rarr;</a>
        </div>
        <div class="table-responsive">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th>Log ID</th>
                        <th>Admin</th>
                        <th>Action</th>
                        <th>Module</th>
                        <th>Record ID</th>
                        <th>IP Address</th>
                        <th>Timestamp</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (count($recentLogs) === 0): ?>
                        <tr>
                            <td colspan="7" style="text-align:center;color:var(--text-muted);">No audit log entries recorded yet.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($recentLogs as $log): ?>
                            <tr>
                                <td><code>#<?php echo e((string) $log['id']); ?></code></td>
                                <td><strong><?php echo e((string) ($log['admin_name'] ?? 'System')); ?></strong></td>
                                <td><span class="status-pill status-ready"><?php echo e((string) $log['action']); ?></span></td>
                                <td><?php echo e((string) ($log['module'] ?? '—')); ?></td>
                                <td><?php echo e((string) ($log['entity_id'] ?? '—')); ?></td>
                                <td><code><?php echo e((string) ($log['ip_address'] ?? '—')); ?></code></td>
                                <td><?php echo e((string) $log['created_at']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
