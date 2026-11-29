<?php
declare(strict_types=1);

use App\Config\Database;

$sections = get_admin_sections();
$sectionMeta = $sections[$currentSection] ?? $sections['dashboard'];

$dbDistricts = [];
$dbConnected = false;

if ($currentSection === 'districts') {
    try {
        $pdo = Database::getConnection();
        $stmt = $pdo->query('SELECT district_code, name_en, name_ta, headquarters_en, headquarters_ta, region FROM districts ORDER BY name_en ASC');
        if ($stmt !== false) {
            $dbDistricts = $stmt->fetchAll();
            $dbConnected = true;
        }
    } catch (Throwable) {
        $dbConnected = false;
    }
}
?>

<section class="module-foundation-card">
    <div class="module-header">
        <div>
            <span class="phase-tag"><?php echo e($sectionMeta['phase']); ?></span>
            <h2><?php echo e($sectionMeta['title_en']); ?> — <?php echo e($sectionMeta['title_ta']); ?></h2>
            <p class="module-description"><?php echo e($sectionMeta['description']); ?></p>
        </div>
        <a href="index.php?section=dashboard" class="btn-secondary">&larr; Back to Dashboard</a>
    </div>

    <?php if ($currentSection === 'districts' && $dbConnected && count($dbDistricts) > 0): ?>
        <div class="table-responsive">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th>Code</th>
                        <th>District Name (English)</th>
                        <th>மாவட்டம் (Tamil)</th>
                        <th>Headquarters</th>
                        <th>Region</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($dbDistricts as $district): ?>
                        <tr>
                            <td><code><?php echo e((string) $district['district_code']); ?></code></td>
                            <td><strong><?php echo e((string) $district['name_en']); ?></strong></td>
                            <td><?php echo e((string) $district['name_ta']); ?></td>
                            <td><?php echo e((string) $district['headquarters_en']); ?> (<?php echo e((string) $district['headquarters_ta']); ?>)</td>
                            <td><span class="status-pill status-ready"><?php echo e((string) $district['region']); ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <div class="empty-state-box">
            <div class="empty-state-badge">Phase 1 Foundation Ready</div>
            <h3><?php echo e($sectionMeta['title_en']); ?> Management Module</h3>
            <p class="empty-state-ta"><?php echo e($sectionMeta['title_ta']); ?> மேலாண்மைப் பிரிவு</p>
            <p class="empty-state-text">
                The UI navigation and layout foundation for <strong><?php echo e($sectionMeta['title_en']); ?></strong> are configured.
                Database CRUD forms, filtering, and role-based moderation actions are scheduled for <strong><?php echo e($sectionMeta['phase']); ?></strong>.
                No fabricated or mock records are displayed.
            </p>
        </div>
    <?php endif; ?>
</section>
