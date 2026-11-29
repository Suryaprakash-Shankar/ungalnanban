<?php
declare(strict_types=1);

use App\Config\Database;
use App\Models\AdminUser;

$sections = get_admin_sections();
$sectionMeta = $sections[$currentSection] ?? $sections['dashboard'];
$moduleKey = $sectionMeta['module_key'];

$canCreate = AdminUser::hasPermission($adminUser, $moduleKey, 'create');
$canEdit = AdminUser::hasPermission($adminUser, $moduleKey, 'edit');
$canDelete = AdminUser::hasPermission($adminUser, $moduleKey, 'delete');

$districtsList = [];
try {
    $pdo = Database::getConnection();
    $dStmt = $pdo->query('SELECT id, district_code, name_en, name_ta, region FROM districts WHERE is_active = 1 ORDER BY name_en ASC');
    if ($dStmt !== false) {
        $districtsList = $dStmt->fetchAll();
    }
} catch (Throwable) {
    $districtsList = [];
}

$jsContext = [
    'currentSection' => $currentSection,
    'moduleKey' => $moduleKey,
    'csrfToken' => csrf_token(),
    'adminRole' => $adminUser['role'] ?? 'data_entry_staff',
    'adminId' => (int) ($adminUser['id'] ?? 0),
    'permissions' => [
        'can_view' => true,
        'can_create' => $canCreate,
        'can_edit' => $canEdit,
        'can_delete' => $canDelete,
    ],
    'districts' => $districtsList,
    'assignableModules' => AdminUser::DATA_ENTRY_ASSIGNABLE_MODULES,
];
?>
<script>
window.UNGALIN_ADMIN_CONTEXT = <?php echo json_encode($jsContext, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>;
</script>

<?php if ($currentSection === 'settings'): ?>
    <section class="module-foundation-card">
        <div class="module-header">
            <div>
                <span class="phase-tag">Super Admin Settings</span>
                <h2><?php echo e($sectionMeta['title_en']); ?> — <?php echo e($sectionMeta['title_ta']); ?></h2>
                <p class="module-description"><?php echo e($sectionMeta['description']); ?></p>
            </div>
        </div>
        <div class="table-responsive">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th>Setting Parameter</th>
                        <th>Configured Value</th>
                        <th>Security Status</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td><strong>Production Admin Domain</strong></td>
                        <td><code>https://admin.ungalinanban.in</code></td>
                        <td><span class="status-pill status-ready">Configured</span></td>
                    </tr>
                    <tr>
                        <td><strong>Session Cookie Policy</strong></td>
                        <td><code>HttpOnly; SameSite=Strict; Session Regeneration Enabled</code></td>
                        <td><span class="status-pill status-ready">Active</span></td>
                    </tr>
                    <tr>
                        <td><strong>Password Hashing Algorithm</strong></td>
                        <td><code>password_hash(PASSWORD_DEFAULT) / bcrypt</code></td>
                        <td><span class="status-pill status-ready">Enforced</span></td>
                    </tr>
                    <tr>
                        <td><strong>Highway Alert Default Radius</strong></td>
                        <td><code>1000 meters (1 km)</code></td>
                        <td><span class="status-pill status-ready">Prepared for Phase 4</span></td>
                    </tr>
                    <tr>
                        <td><strong>Tamil Nadu Districts</strong></td>
                        <td><code><?php echo count($districtsList); ?> Active Districts</code></td>
                        <td><span class="status-pill status-ready">Verified (utf8mb4)</span></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>
<?php else: ?>
    <section class="module-foundation-card" id="crudModuleContainer">
        <div class="module-header">
            <div>
                <span class="phase-tag">Phase 3 Live MySQL CRUD</span>
                <h2><?php echo e($sectionMeta['title_en']); ?> — <?php echo e($sectionMeta['title_ta']); ?></h2>
                <p class="module-description"><?php echo e($sectionMeta['description']); ?></p>
            </div>
            <div class="module-header-actions">
                <?php if ($canCreate && !in_array($currentSection, ['audit-logs', 'districts'], true)): ?>
                    <button type="button" class="btn-primary-action" id="btnOpenCreateModal">
                        + Add New Record / புதிய பதிவு சேர்
                    </button>
                <?php endif; ?>
            </div>
        </div>

        <!-- Status / Alert Banner -->
        <div id="crudAlertBanner" class="crud-alert" style="display:none;" role="alert"></div>

        <?php if ($currentSection === 'map-landmarks'): ?>
            <div class="table-responsive" style="margin-bottom: 18px; border: 1px solid var(--border-color); border-radius: 12px; padding: 12px;">
                <h3 style="margin-bottom: 8px; font-size: 1rem;">Ramanathapuram 3D Map Layers, Data Sources &amp; Last Updated Timestamps</h3>
                <table class="admin-table" id="adminMapLayersTable">
                    <thead>
                        <tr>
                            <th>Layer Key</th>
                            <th>Layer Name (TA / EN)</th>
                            <th>Verified Data Source &amp; Attribution</th>
                            <th>License</th>
                            <th>Last Updated</th>
                            <th>Layer Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody id="adminMapLayersBody">
                        <tr><td colspan="7">Loading map layers...</td></tr>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

        <!-- Dynamic Search & Filter Bar -->
        <div class="crud-filter-bar" id="crudFilterBar"></div>

        <!-- Loading Indicator -->
        <div id="crudLoadingState" class="crud-loading" style="display:none;">
            Loading records from MySQL database... / தரவுத்தளத்திலிருந்து தகவல்கள் ஏற்றப்படுகின்றன...
        </div>

        <!-- Responsive Data Table -->
        <div class="table-responsive">
            <table class="admin-table" id="crudDataTable">
                <thead id="crudTableHead"></thead>
                <tbody id="crudTableBody"></tbody>
            </table>
        </div>

        <!-- Pagination Bar -->
        <div class="crud-pagination-bar" id="crudPaginationBar"></div>
    </section>

    <!-- Add / Edit Record Modal -->
    <div class="admin-modal-backdrop" id="crudFormModal" role="dialog" aria-modal="true" style="display:none;">
        <div class="admin-modal-card">
            <div class="admin-modal-header">
                <h3 id="crudFormModalTitle">Add Record</h3>
                <button type="button" class="modal-close-x" id="btnCloseFormModal">&times;</button>
            </div>
            <div id="crudModalError" class="alert-error" style="display:none;"></div>
            <form id="crudRecordForm" autocomplete="off">
                <div class="admin-modal-body" id="crudFormFieldsContainer"></div>
                <div class="admin-modal-footer">
                    <button type="button" class="btn-secondary" id="btnCancelFormModal">Cancel / ரத்துசெய்</button>
                    <button type="submit" class="btn-primary-action" id="btnSubmitFormModal">Save to Database / சேமி</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Map Coordinate Preview Modal -->
    <div class="admin-modal-backdrop" id="mapPreviewModal" role="dialog" aria-modal="true" style="display:none;">
        <div class="admin-modal-card">
            <div class="admin-modal-header">
                <h3 id="mapPreviewTitle">Location Coordinates Map Preview</h3>
                <button type="button" class="modal-close-x" id="btnCloseMapModal">&times;</button>
            </div>
            <div class="admin-modal-body">
                <p id="mapPreviewCoordsText" style="margin-bottom:10px;font-weight:600;"></p>
                <div id="mapIframeContainer" style="width:100%;height:340px;border-radius:12px;overflow:hidden;border:1px solid var(--border-color);"></div>
            </div>
            <div class="admin-modal-footer">
                <a id="mapExternalLink" href="#" target="_blank" rel="noopener noreferrer" class="btn-primary-action" style="text-decoration:none;">
                    Open in OpenStreetMap &nearr;
                </a>
                <button type="button" class="btn-secondary" id="btnCloseMapFooter">Close</button>
            </div>
        </div>
    </div>

    <!-- Confirmation Dialog Modal -->
    <div class="admin-modal-backdrop" id="confirmDialogModal" role="dialog" aria-modal="true" style="display:none;">
        <div class="admin-modal-card" style="max-width:460px;">
            <div class="admin-modal-header">
                <h3 id="confirmDialogTitle">Confirm Action</h3>
                <button type="button" class="modal-close-x" id="btnCloseConfirmModal">&times;</button>
            </div>
            <div class="admin-modal-body">
                <p id="confirmDialogMessage" style="margin-bottom:12px;"></p>
                <div id="confirmReasonContainer" style="display:none;">
                    <label for="confirmReasonInput" style="font-weight:600;font-size:0.86rem;display:block;margin-bottom:6px;">
                        Reason / காரணம் *
                    </label>
                    <textarea id="confirmReasonInput" rows="3" style="width:100%;padding:10px;border-radius:8px;border:1px solid #CBD5E1;font-family:inherit;"></textarea>
                </div>
            </div>
            <div class="admin-modal-footer">
                <button type="button" class="btn-secondary" id="btnCancelConfirmModal">Cancel</button>
                <button type="button" class="btn-danger-action" id="btnExecuteConfirmModal">Confirm</button>
            </div>
        </div>
    </div>
<?php endif; ?>
