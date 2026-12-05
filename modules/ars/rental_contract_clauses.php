<?php
/**
 * ARS Rental Contract: the standard clauses (Owner / Admin). New contracts start with the clauses switched on here.
 * A contract keeps its own copy once one of its clauses is changed or it is confirmed, so changes here never alter a
 * final contract. See includes/ars_contract_clauses.php.
 */
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/db_connect.php';
require_once __DIR__ . '/includes/ars_helpers.php';
require_once __DIR__ . '/includes/ars_shell.php';
require_once __DIR__ . '/includes/ars_rental_contract.php';

$arsCompanyId = arsPageAuth($conn);
$userId = current_user_id();
$self = 'rental_contract_clauses.php';

if (!(function_exists('has_role') && (has_role('Owner', $conn) || has_role('Admin', $conn)))) {
    http_response_code(403);
    exit('Only Owner or Admin can change the standard clauses.');
}
arc_ensure_tables($conn);

$error = '';
$messages = ['Clause saved.', 'Clause added.', 'Clause switched on.', 'Clause switched off.', 'Clause moved.'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $do = (string)($_POST['do'] ?? '');
    $ckey = (string)($_POST['ckey'] ?? '');
    try {
        $wasOn = null;
        if ($do === 'toggle') {
            foreach (acl_standard($conn, $arsCompanyId, false) as $c) {
                if ($c['ckey'] === $ckey) {
                    $wasOn = (int)$c['is_active'] === 1;
                }
            }
        }
        $show = acl_standard_change($conn, $arsCompanyId, $do, $ckey,
            array_intersect_key($_POST, array_flip(['title_en', 'body_en', 'title_ar', 'body_ar'])), $userId);
        $msg = $do === 'save' ? ($ckey === 'new' ? 'Clause added.' : 'Clause saved.')
            : ($do === 'toggle' ? ($wasOn ? 'Clause switched off.' : 'Clause switched on.') : 'Clause moved.');
        header('Location: ' . $self . '?clause=' . urlencode($show) . '&msg=' . urlencode($msg));
        exit;
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}
$success = !$error && in_array($_GET['msg'] ?? '', $messages, true) ? $_GET['msg'] : '';

$all = acl_standard($conn, $arsCompanyId, false);
$byKey = [];
foreach ($all as $c) {
    $byKey[$c['ckey']] = $c;
}

ars_shell_begin([
    'title' => 'Edit clauses for standard template',
    'subtitle' => 'The clauses new rental contracts start with',
    'breadcrumbs' => [['label' => 'ARS', 'href' => 'index.php'], ['label' => 'Rental Contract', 'href' => 'rental_contract.php'], ['label' => 'Standard template clauses']],
    'actions_html' => '<a href="rental_contract.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left"></i> Rental Contract</a>',
    'legacy_bootstrap' => true,
]);
?>
<?php if ($success): ?>
    <div class="alert alert-success alert-dismissible fade show py-2"><?= h($success) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="alert alert-danger alert-dismissible fade show py-2"><?= h($error) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
<?php endif; ?>

<div class="alert alert-warning py-2">
    <strong>NB: You are editing the template, not a single contract.</strong>
    Changes will apply to all future contracts made from this template.
    <div class="small mt-1">Final contracts, and drafts whose clauses were already changed, keep their own wording. Drafts nobody has changed will also get the new wording.
        To change one contract only, open its draft and use <em>Edit … contract clauses</em>.</div>
</div>
<div class="card">
    <div class="card-header">
        <strong>Standard template clauses</strong>
    </div>
    <div class="card-body">
        <?php
        $ce = ['mode' => 'standard', 'list' => $all, 'std' => $byKey, 'editable' => true, 'post' => [], 'missing' => [],
            'show' => (string)($_GET['clause'] ?? '')];
        require __DIR__ . '/includes/ars_clause_editor.php';
        ?>
    </div>
</div>
<script>
if (window.location.search.indexOf('msg=') !== -1) {
    var url = new URL(window.location);
    url.searchParams.delete('msg');
    window.history.replaceState({}, '', url);
}
</script>
<?php ars_shell_end(); ?>
