<?php
/**
 * Real Estate Module - View one contract template (read only), in its own page.
 */

if (session_status() !== PHP_SESSION_ACTIVE) session_start();
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/db_connect.php';
require_once __DIR__ . '/../../includes/company_helper.php';
require_once __DIR__ . '/../../includes/module_access.php';

require_login();
require_module_access($conn, MODULE_REALESTATE);

$currentCompanyId = current_company_id($conn) ?: 1;
$id = (int)($_GET['id'] ?? 0);
$stmt = $conn->prepare("SELECT t.*, u.username AS created_by_name FROM re_contract_templates t LEFT JOIN user u ON u.id = t.created_by WHERE t.id = ? AND t.company_id = ?");
$stmt->execute([$id, $currentCompanyId]);
$tpl = $stmt->fetch(PDO::FETCH_ASSOC);

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

$isHtml = $tpl && (($tpl['template_format'] ?? 'text') === 'html') && trim((string)($tpl['template_html'] ?? '')) !== '';
$body = '';
if ($tpl) {
    if ($isHtml) {
        $body = (string)$tpl['template_html'];
    } else {
        require_once __DIR__ . '/includes/contract_generator.php';
        $body = format_contract_bilingual((string)($tpl['template_content'] ?? ''));
    }
}

$pageTitle = $tpl ? 'Template: ' . $tpl['template_name'] : 'Template not found';
require_once __DIR__ . '/includes/re_layout_header.php';
?>

<?php if (!$tpl): ?>
    <div class="alert alert-warning">This template was not found.</div>
    <a href="lease_templates.php" class="btn btn-light border"><i class="bi bi-arrow-left"></i> Back to Contract Templates</a>
<?php else: ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <div class="page-header-label"><?= h($tpl['template_name']) ?></div>
            <div class="text-muted small">
                <?= h(ucfirst(str_replace('_', ' ', (string)$tpl['template_type']))) ?> ·
                <?= !empty($tpl['is_active']) ? 'Active' : 'Inactive' ?><?= !empty($tpl['is_default']) ? ' · Default' : '' ?> ·
                Created <?= h(date('Y-m-d', strtotime((string)$tpl['created_at']))) ?><?= !empty($tpl['created_by_name']) ? ' by ' . h($tpl['created_by_name']) : '' ?>
            </div>
            <?php if (trim((string)$tpl['description']) !== ''): ?><div class="small mt-1"><?= h($tpl['description']) ?></div><?php endif; ?>
        </div>
        <div class="d-flex gap-2">
            <button type="button" class="btn btn-light border" onclick="window.print()"><i class="bi bi-printer"></i> Print</button>
            <a href="lease_templates.php?edit=<?= (int)$tpl['id'] ?>" class="btn btn-primary"><i class="bi bi-pencil"></i> Edit</a>
            <form method="POST" action="lease_templates.php" class="m-0" onsubmit="return confirm('Make a new template from this one?');">
                <?php csrf_field(); ?>
                <input type="hidden" name="action" value="duplicate">
                <input type="hidden" name="template_id" value="<?= (int)$tpl['id'] ?>">
                <button type="submit" class="btn btn-outline-success"><i class="bi bi-files"></i> New template from this</button>
            </form>
        </div>
    </div>
    <div class="alert alert-info py-2 small">Read only. Placeholders such as {{TENANT_NAME}} stay as written; they are filled in when a contract is made.</div>
    <div class="card card-round"><div class="card-body">
        <?php if ($isHtml): ?>
            <iframe srcdoc="<?= h($body) ?>" sandbox="" style="width:100%;height:80vh;border:0"></iframe>
        <?php else: ?>
            <div style="max-width:900px;margin:0 auto"><?= $body ?></div>
        <?php endif; ?>
    </div></div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/re_layout_footer.php'; ?>
