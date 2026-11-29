<?php
declare(strict_types=1);

$sections = get_admin_sections();
$activeSection = $currentSection ?? 'dashboard';
?>
<aside class="admin-sidebar" id="adminSidebar" aria-label="Admin Navigation">
    <div class="sidebar-brand">
        <div class="brand-logo" aria-hidden="true">உ</div>
        <div class="brand-text">
            <span class="brand-title">Ungalin Nanban</span>
            <span class="brand-subtitle">உங்களின் நண்பன் • நிர்வாகம்</span>
        </div>
        <button type="button" class="sidebar-close-btn" id="sidebarCloseBtn" aria-label="Close Menu">✕</button>
    </div>

    <nav class="sidebar-nav">
        <div class="nav-group-label">MAIN NAVIGATION / முதன்மை பட்டியல்</div>
        <ul class="nav-list">
            <?php foreach ($sections as $slug => $item): ?>
                <?php
                if (!can_access_admin_section($adminUser, $slug)) {
                    continue;
                }
                $isActive = ($slug === $activeSection);
                ?>
                <li class="nav-item">
                    <a href="index.php?section=<?php echo e($slug); ?>"
                       class="nav-link <?php echo $isActive ? 'active' : ''; ?>"
                       <?php echo $isActive ? 'aria-current="page"' : ''; ?>>
                        <span class="nav-dot" aria-hidden="true"></span>
                        <span class="nav-labels">
                            <span class="nav-label-en"><?php echo e($item['title_en']); ?></span>
                            <span class="nav-label-ta"><?php echo e($item['title_ta']); ?></span>
                        </span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    </nav>

    <div class="sidebar-footer">
        <div class="phase-pill">
            <?php echo e(($adminUser['role'] ?? '') === 'super_admin' ? 'Super Admin • தலைமை நிர்வாகி' : 'Data Entry Staff • பணியாளர்'); ?>
        </div>
        <a href="logout.php" class="btn-logout-sidebar">Logout / வெளியேறு</a>
    </div>
</aside>
