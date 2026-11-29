<?php
declare(strict_types=1);

use App\Models\User;

$users = [];
$stats = [
    'total_users' => 0,
    'verified_users' => 0,
    'new_registrations' => 0,
    'active_users' => 0,
];
$dbConnected = false;

try {
    $userModel = new User();
    $stats = $userModel->getAdminStats();
    $users = $userModel->getAdminUserList(200);
    $dbConnected = true;
} catch (Throwable) {
    $dbConnected = false;
}
?>

<section class="summary-grid" aria-label="User Summary Cards">
    <article class="summary-card accent-navy">
        <div class="summary-card-header">
            <div>
                <h3 class="summary-title-en">Total Registered Users</h3>
                <p class="summary-title-ta">மொத்த பதிவுசெய்த பயனர்கள்</p>
            </div>
            <span class="summary-badge badge-navy">Total</span>
        </div>
        <div class="summary-value"><?php echo e($dbConnected ? (string) $stats['total_users'] : '—'); ?></div>
    </article>

    <article class="summary-card accent-green">
        <div class="summary-card-header">
            <div>
                <h3 class="summary-title-en">Verified Email Users</h3>
                <p class="summary-title-ta">மின்னஞ்சல் சரிபார்க்கப்பட்டோர்</p>
            </div>
            <span class="summary-badge badge-green">Verified</span>
        </div>
        <div class="summary-value"><?php echo e($dbConnected ? (string) $stats['verified_users'] : '—'); ?></div>
    </article>

    <article class="summary-card accent-orange">
        <div class="summary-card-header">
            <div>
                <h3 class="summary-title-en">New Registrations</h3>
                <p class="summary-title-ta">புதிய பதிவுகள் (7 நாட்கள்)</p>
            </div>
            <span class="summary-badge badge-orange">Last 7 Days</span>
        </div>
        <div class="summary-value"><?php echo e($dbConnected ? (string) $stats['new_registrations'] : '—'); ?></div>
    </article>

    <article class="summary-card accent-green">
        <div class="summary-card-header">
            <div>
                <h3 class="summary-title-en">Active Users</h3>
                <p class="summary-title-ta">செயலில் உள்ள பயனர்கள்</p>
            </div>
            <span class="summary-badge badge-green">Active</span>
        </div>
        <div class="summary-value"><?php echo e($dbConnected ? (string) $stats['active_users'] : '—'); ?></div>
    </article>
</section>

<section class="module-foundation-card">
    <div class="module-header">
        <div>
            <span class="phase-tag">Phase 2 Active</span>
            <h2>Registered Users Directory — பதிவுசெய்த பயனர்கள் பட்டியல்</h2>
            <p class="module-description">
                Security Policy: Admin staff cannot view OTP codes, OTP hashes, or session authentication tokens.
            </p>
        </div>
        <a href="index.php?section=dashboard" class="btn-secondary">&larr; Back to Dashboard</a>
    </div>

    <?php if (!$dbConnected): ?>
        <div class="empty-state-box">
            <div class="empty-state-badge">Database Connection Pending</div>
            <h3>MySQL Connection Not Active</h3>
            <p class="empty-state-text">
                Start your local MySQL server and ensure <code>backend/.env</code> is configured to view registered users.
            </p>
        </div>
    <?php elseif (count($users) === 0): ?>
        <div class="empty-state-box">
            <div class="empty-state-badge">0 Registered Users</div>
            <h3>No Users Registered Yet</h3>
            <p class="empty-state-ta">இன்னும் பயனர்கள் யாரும் பதிவு செய்யவில்லை</p>
            <p class="empty-state-text">
                Users who verify their email via the 6-digit OTP and complete registration in the Android app will appear here automatically.
            </p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th>User ID</th>
                        <th>Full Name (பெயர்)</th>
                        <th>Email (மின்னஞ்சல்)</th>
                        <th>Email Verification Status</th>
                        <th>District (மாவட்டம்)</th>
                        <th>Account Status</th>
                        <th>Registration Date</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $u): ?>
                        <?php
                        $isVerified = !empty($u['email_verified_at']) || ((int) ($u['is_email_verified'] ?? 0) === 1);
                        $districtDisplay = !empty($u['district_name_en'])
                            ? $u['district_name_en'] . (!empty($u['district_name_ta']) ? ' (' . $u['district_name_ta'] . ')' : '')
                            : '—';
                        ?>
                        <tr>
                            <td><code>#<?php echo e((string) $u['id']); ?></code></td>
                            <td><strong><?php echo e((string) $u['full_name']); ?></strong></td>
                            <td><?php echo e((string) $u['email']); ?></td>
                            <td>
                                <?php if ($isVerified): ?>
                                    <span class="status-pill status-ready">
                                        Verified <?php echo !empty($u['email_verified_at']) ? '(' . e((string) $u['email_verified_at']) . ')' : ''; ?>
                                    </span>
                                <?php else: ?>
                                    <span class="summary-badge badge-orange">Unverified</span>
                                <?php endif; ?>
                            </td>
                            <td><?php echo e($districtDisplay); ?></td>
                            <td>
                                <span class="status-pill status-ready">
                                    <?php echo e(ucfirst((string) ($u['account_status'] ?? 'active'))); ?>
                                </span>
                            </td>
                            <td><?php echo e((string) $u['created_at']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
