<?php
/**
 * Daily Work Schedule — one day: sites, teams and tasks, the advice, and the
 * WhatsApp message to send.
 */
require_once __DIR__ . '/includes/ws_helper.php';
ws_require_access($conn);

$date = ws_clean_date($_GET['date'] ?? $_POST['date'] ?? null);
$userId = (int)current_user_id();
$places = ws_places($conn);
$employees = ws_employees($conn);
$travel = ws_travel_map($conn);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'save') {
            $raw = json_decode((string)($_POST['state'] ?? ''), true);
            $blocks = ws_clean_blocks($raw['blocks'] ?? [], $places, $employees);
            $greeting = mb_substr(trim((string)($raw['greeting'] ?? '')), 0, 255);
            ws_save_day($conn, $date, $greeting, $blocks, $userId);
            header('Location: day.php?date=' . urlencode($date) . '&saved=1');
            exit;
        }
        if ($action === 'mark_sent') {
            $conn->prepare("UPDATE ws_days SET status = 'sent', sent_at = ?, updated_by = ? WHERE work_date = ?")
                ->execute([date('Y-m-d H:i:s'), $userId, $date]);
            header('Location: day.php?date=' . urlencode($date) . '&sent=1');
            exit;
        }
        if ($action === 'mark_draft') {
            $conn->prepare("UPDATE ws_days SET status = 'draft', sent_at = NULL, updated_by = ? WHERE work_date = ?")
                ->execute([$userId, $date]);
            header('Location: day.php?date=' . urlencode($date));
            exit;
        }
    } catch (Throwable $e) {
        error_log('work_schedule save: ' . $e->getMessage());
        $error = 'Could not save. Nothing was changed. Try again.';
    }
}

$loaded = ws_load_day($conn, $date);
$day = $loaded['day'];
$blocks = $loaded['blocks'];
$greeting = $day ? (string)$day['greeting'] : 'Hi sir, good evening.';

// "Copy previous day": fill the page from the last saved day; nothing is saved until Save.
$copiedFrom = null;
if (!$blocks && !empty($_GET['copy'])) {
    $prev = ws_previous_day($conn, $date);
    if ($prev) {
        $blocks = ws_load_blocks($conn, (int)$prev['id']);
        $copiedFrom = $prev['work_date'];
        if ($prev['greeting'] !== null) $greeting = (string)$prev['greeting'];
    }
}

$insights = $day && !$copiedFrom ? ws_insights($blocks, $employees, $travel, $places) : [];
$message = $day && !$copiedFrom ? ws_message_text($date, $greeting, $blocks) : '';
$prevDay = ws_previous_day($conn, $date);

// What the page script needs.
$jsPlaces = [];
foreach ($places as $p) {
    if (!$p['is_active'] && !in_array($p['id'], array_column($blocks, 'place_id'), true)) continue;
    if ($p['kind'] === 'home') continue;
    $jsPlaces[] = ['id' => $p['id'], 'name' => $p['name']];
}
$jsEmployees = [];
foreach ($employees as $e) {
    $jsEmployees[] = [
        'id' => $e['id'],
        'short' => $e['short_name'],
        'label' => $e['full_name'] . ($e['position_title'] !== '' ? ' — ' . $e['position_title'] : ''),
        'home' => $e['home_place_id'],
    ];
}
$homeNames = [];
foreach ($places as $p) $homeNames[$p['id']] = $p['name'];

$ts = strtotime($date);
$pageTitle = 'Daily schedule';
$pageStyles = '
.ws-block { border:1px solid var(--co-border); border-radius:14px; background:var(--co-bg-card); padding:14px; margin-bottom:14px; }
.ws-block-num { width:30px; height:30px; border-radius:8px; display:grid; place-items:center; font-weight:700; background:color-mix(in srgb, var(--construction-primary) 18%, transparent); color:var(--construction-primary); flex-shrink:0; }
.ws-line { border-top:1px dashed var(--co-border); padding-top:10px; margin-top:10px; }
.ws-chip { display:inline-flex; align-items:center; gap:6px; padding:3px 6px 3px 10px; border-radius:999px; background:color-mix(in srgb, var(--construction-primary) 14%, transparent); border:1px solid color-mix(in srgb, var(--construction-primary) 35%, transparent); margin:0 6px 6px 0; font-size:.85rem; }
.ws-chip.typed { background:rgba(148,163,184,.12); border-color:rgba(148,163,184,.35); }
.ws-chip .min { font-size:.72rem; padding:1px 6px; border-radius:999px; background:rgba(52,211,153,.15); color:var(--construction-success); }
.ws-chip .min.far { background:rgba(251,191,36,.15); color:var(--construction-warning); }
.ws-chip .min.unknown { background:rgba(148,163,184,.15); color:var(--construction-muted-text); }
.ws-chip button { border:0; background:transparent; color:inherit; opacity:.6; padding:0 4px; line-height:1; }
.ws-chip button:hover { opacity:1; }
.ws-msg { white-space:pre-wrap; font-family:ui-monospace, Menlo, monospace; font-size:.82rem; background:var(--co-bg-elevated); border:1px solid var(--co-border); border-radius:10px; padding:12px; max-height:520px; overflow:auto; color:var(--construction-body-text); }
.ws-sticky { position:sticky; top:16px; }
.ws-icon-btn { padding:.2rem .45rem; }
';
require __DIR__ . '/includes/ws_layout_header.php';

$statusPill = !$day ? co_ui_status_pill('draft', 'Not made yet')
    : ($day['status'] === 'sent' ? co_ui_status_pill('active', 'Sent ' . date('j M, g:i a', strtotime($day['sent_at']))) : co_ui_status_pill('pending', 'Draft'));
?>

<?= co_ui_page_header(
    date('l, j F Y', $ts),
    'Daily schedule — sites, teams and tasks. Save, then copy the message to WhatsApp.',
    [['label' => 'Work Schedule', 'href' => 'index.php'], ['label' => 'Daily schedule']],
    '<a href="day.php?date=' . h(date('Y-m-d', strtotime('-1 day', $ts))) . '" class="btn btn-outline-secondary btn-sm"><i class="bi bi-chevron-left"></i></a>'
    . '<form method="get" class="d-inline"><input type="date" name="date" value="' . h($date) . '" class="form-control form-control-sm d-inline-block" style="width:auto" onchange="this.form.submit()"></form>'
    . '<a href="day.php?date=' . h(date('Y-m-d', strtotime('+1 day', $ts))) . '" class="btn btn-outline-secondary btn-sm"><i class="bi bi-chevron-right"></i></a>'
    . '<a href="day.php?date=' . h(date('Y-m-d', strtotime('+1 day'))) . '" class="btn btn-outline-secondary btn-sm">Tomorrow</a>'
) ?>

<?php if ($error): ?><?= co_ui_alert(h($error), 'danger') ?><?php endif; ?>
<?php if (!empty($_GET['saved'])): ?><?= co_ui_alert('Saved. Check the advice, then copy the message.', 'success') ?><?php endif; ?>
<?php if (!empty($_GET['sent'])): ?><?= co_ui_alert('Marked as sent.', 'success') ?><?php endif; ?>
<?php if ($copiedFrom): ?><?= co_ui_alert('Copied from ' . h(date('l, j M', strtotime($copiedFrom))) . '. Change what is different and press <strong>Save</strong>. Nothing is saved yet.', 'warning') ?><?php endif; ?>

<div class="row g-3">
    <div class="col-12 col-xl-8">
        <div class="card card-round mb-3">
            <div class="card-body d-flex flex-wrap align-items-center gap-2">
                <div class="me-auto"><?= $statusPill ?></div>
                <?php if (!$blocks && $prevDay && !$copiedFrom): ?>
                    <a href="day.php?date=<?= h($date) ?>&copy=1" class="btn btn-outline-secondary btn-sm"><i class="bi bi-files me-1"></i>Copy <?= h(date('D j M', strtotime($prevDay['work_date']))) ?></a>
                <?php endif; ?>
                <button type="button" class="btn btn-outline-secondary btn-sm" id="wsAddBlock"><i class="bi bi-plus-lg me-1"></i>Add site</button>
                <button type="button" class="btn btn-primary btn-sm" id="wsSave"><i class="bi bi-check2 me-1"></i>Save</button>
            </div>
        </div>

        <div class="mb-3">
            <label class="form-label small">Greeting (first line of the message)</label>
            <input type="text" class="form-control" id="wsGreeting" maxlength="255">
        </div>

        <div id="wsBlocks"></div>
        <div id="wsEmpty" class="d-none"><?= co_ui_empty('No sites yet. Press “Add site” or copy the previous day.', 'calendar-plus') ?></div>

        <div class="d-flex gap-2 mt-2">
            <button type="button" class="btn btn-outline-secondary btn-sm" id="wsAddBlock2"><i class="bi bi-plus-lg me-1"></i>Add site</button>
            <button type="button" class="btn btn-primary btn-sm ms-auto" id="wsSave2"><i class="bi bi-check2 me-1"></i>Save</button>
        </div>

        <form method="post" id="wsSaveForm" class="d-none">
            <?php csrf_field(); ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="date" value="<?= h($date) ?>">
            <input type="hidden" name="state" id="wsState">
        </form>
        <datalist id="wsEmpList">
            <?php foreach ($jsEmployees as $e): ?><option value="<?= h($e['label']) ?>"></option><?php endforeach; ?>
        </datalist>
    </div>

    <div class="col-12 col-xl-4">
        <div class="ws-sticky">
            <div class="card card-round mb-3">
                <div class="card-header d-flex align-items-center gap-2">
                    <i data-lucide="lightbulb" style="width:18px;height:18px;color:var(--co-gold)"></i>
                    <strong>Advice</strong>
                </div>
                <div class="card-body" id="wsAdvice">
                    <?php if (!$day || $copiedFrom): ?>
                        <p class="small text-muted mb-0">Save the schedule to see advice.</p>
                    <?php elseif (!$insights): ?>
                        <p class="small mb-0"><span class="text-success fw-semibold">Looks good.</span> <span class="text-muted">No closer team found and nobody is booked twice.</span></p>
                    <?php else: foreach ($insights as $k => $ins):
                        $t = in_array($ins['type'], ['danger', 'warning', 'success'], true) ? $ins['type'] : 'info'; ?>
                        <div class="p-3 rounded border mb-2" style="border-color:var(--co-border)!important;background:var(--co-bg-elevated)" data-insight="<?= (int)$k ?>">
                            <strong class="text-<?= h($t) ?> small"><?= h($ins['title']) ?></strong>
                            <p class="mb-1 small text-muted"><?= h($ins['message']) ?></p>
                            <?php if (!empty($ins['swap'])): ?>
                                <button type="button" class="btn btn-outline-warning btn-sm ws-apply-swap"
                                        data-a="<?= h(implode(',', $ins['swap']['a'])) ?>" data-b="<?= h(implode(',', $ins['swap']['b'])) ?>">
                                    Swap them
                                </button>
                            <?php elseif (!empty($ins['link'])): ?>
                                <a href="<?= h($ins['link']) ?>" class="small">Open setup →</a>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; endif; ?>
                </div>
            </div>

            <div class="card card-round">
                <div class="card-header d-flex align-items-center gap-2">
                    <i data-lucide="message-circle" style="width:18px;height:18px;color:var(--co-teal)"></i>
                    <strong>WhatsApp message</strong>
                </div>
                <div class="card-body">
                    <?php if ($message === ''): ?>
                        <p class="small text-muted mb-0">Save the schedule to make the message.</p>
                    <?php else: ?>
                        <div id="wsDirtyNote" class="small text-warning mb-2 d-none">You have changes. Save to update the message.</div>
                        <div class="ws-msg mb-2" id="wsMsg"><?= h($message) ?></div>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-primary btn-sm" id="wsCopy"><i class="bi bi-clipboard me-1"></i>Copy</button>
                            <a class="btn btn-success btn-sm" target="_blank" rel="noopener" href="https://wa.me/?text=<?= h(rawurlencode($message)) ?>"><i class="bi bi-whatsapp me-1"></i>Open WhatsApp</a>
                            <form method="post" class="ms-auto">
                                <?php csrf_field(); ?>
                                <input type="hidden" name="date" value="<?= h($date) ?>">
                                <?php if ($day['status'] === 'sent'): ?>
                                    <input type="hidden" name="action" value="mark_draft">
                                    <button class="btn btn-outline-secondary btn-sm">Back to draft</button>
                                <?php else: ?>
                                    <input type="hidden" name="action" value="mark_sent">
                                    <button class="btn btn-outline-secondary btn-sm"><i class="bi bi-send-check me-1"></i>Mark as sent</button>
                                <?php endif; ?>
                            </form>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
$jsData = [
    'greeting' => $greeting,
    'blocks' => $blocks,
    'places' => $jsPlaces,
    'employees' => $jsEmployees,
    'travel' => (object)$travel,
    'homeNames' => (object)$homeNames,
    'far' => WS_FAR_MINUTES,
    'dirty' => (bool)$copiedFrom,
];
$pageScripts = '<script>window.WS_DATA = ' . json_encode($jsData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>'
    . '<script src="' . h($wsBase) . '/assets/ws_day.js?v=20261231a"></script>';
require __DIR__ . '/includes/ws_layout_footer.php';
