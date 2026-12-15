<?php
/**
 * ARS renewal flow by Gmail (new, separate from Reem's lease renewals).
 *
 *   Not started -> 1st email (question, no contract) -> no reply in N days: one reminder
 *   -> tenant says yes: contract email with the PDF -> signed -> paid        (no: declined)
 *
 * Each booking has one row in ars_renewal_case, so the same email is never made twice. Tenants ticked on the screen
 * (ars_renewal_auto) get their 1st email and reminder sent by the daily run; the contract is always a draft for staff.
 * "Send test mail" on a tenant sends the same email to the ARS inbox only and changes no case.
 * Settings are in ars_renewal_setting; every action is written to ars_renewal_log (see ars_gmail.php).
 */
require_once __DIR__ . '/ars_gmail.php';
require_once __DIR__ . '/ars_rental_contract.php';

const ARF_STAGES = [
    'first_draft' => '1st email drafted', 'first_sent' => '1st email sent', 'reminder_draft' => 'Reminder drafted',
    'reminded' => 'Reminder sent', 'renew' => 'Will renew', 'contract_draft' => 'Contract drafted',
    'contract_sent' => 'Contract sent', 'signed' => 'Signed', 'paid' => 'Paid', 'declined' => 'Not renewing',
];

function arf_ensure(PDO $conn): void
{
    agm_ensure_tables($conn);
    $conn->exec("CREATE TABLE IF NOT EXISTS ars_renewal_setting (
        company_id INT NOT NULL, name VARCHAR(40) NOT NULL, value TEXT NOT NULL,
        PRIMARY KEY (company_id, name)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $col = $conn->query("SHOW COLUMNS FROM ars_renewal_setting LIKE 'value'")->fetch(PDO::FETCH_ASSOC);
    if ($col && stripos((string)$col['Type'], 'text') === false) {
        $conn->exec('ALTER TABLE ars_renewal_setting MODIFY value TEXT NOT NULL');
    }
    $conn->exec("CREATE TABLE IF NOT EXISTS ars_renewal_auto (
        company_id INT NOT NULL, booking_id INT NOT NULL, PRIMARY KEY (company_id, booking_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $conn->exec("CREATE TABLE IF NOT EXISTS ars_renewal_pause (
        company_id INT NOT NULL, booking_id INT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (company_id, booking_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $conn->exec("CREATE TABLE IF NOT EXISTS ars_renewal_terms (
        company_id INT NOT NULL, booking_id INT NOT NULL, terms TEXT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (company_id, booking_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $conn->exec("CREATE TABLE IF NOT EXISTS ars_renewal_unit (
        company_id INT NOT NULL, unit_id INT NOT NULL, PRIMARY KEY (company_id, unit_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $conn->exec("CREATE TABLE IF NOT EXISTS ars_renewal_case (
        id INT AUTO_INCREMENT PRIMARY KEY,
        company_id INT NOT NULL,
        booking_id INT NOT NULL,
        stage VARCHAR(20) NOT NULL,
        to_email VARCHAR(190) NOT NULL,
        draft_id VARCHAR(100) NULL,
        first_at DATETIME NULL, reminder_at DATETIME NULL, renew_at DATETIME NULL, contract_at DATETIME NULL,
        signed_at DATETIME NULL, paid_at DATETIME NULL, declined_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        replied_at DATETIME NULL,
        thread_id VARCHAR(100) NULL,
        UNIQUE KEY uq_booking (booking_id),
        KEY idx_company_stage (company_id, stage)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Tables made before the Gmail sync existed get the two new columns.
    if (!$conn->query("SHOW COLUMNS FROM ars_renewal_case LIKE 'replied_at'")->fetch()) {
        $conn->exec('ALTER TABLE ars_renewal_case ADD COLUMN replied_at DATETIME NULL, ADD COLUMN thread_id VARCHAR(100) NULL');
    }
    // Reem's reading of the guest's latest reply (kept so each reply is read once).
    if (!$conn->query("SHOW COLUMNS FROM ars_renewal_case LIKE 'reply_intent'")->fetch()) {
        $conn->exec('ALTER TABLE ars_renewal_case ADD COLUMN reply_intent VARCHAR(20) NULL, ADD COLUMN reply_summary VARCHAR(255) NULL,
            ADD COLUMN reply_suggestion TEXT NULL, ADD COLUMN reply_new_end DATE NULL, ADD COLUMN reply_msg_at INT NULL');
    }
    if (!$conn->query("SHOW COLUMNS FROM ars_renewal_case LIKE 'reply_acted'")->fetch()) {
        $conn->exec('ALTER TABLE ars_renewal_case ADD COLUMN reply_acted INT NULL');
    }
    // A renewal contract waiting for the next run: the figures and the day it goes out (so the report can show them first).
    if (!$conn->query("SHOW COLUMNS FROM ars_renewal_case LIKE 'queued_for'")->fetch()) {
        $conn->exec('ALTER TABLE ars_renewal_case ADD COLUMN queued_for DATE NULL, ADD COLUMN queued_contract TEXT NULL');
    }
}

const ARF_DEFAULTS = ['auto_on' => '0', 'auto_by' => '', 'days_before' => '10', 'reminder_days' => '5', 'last_run_at' => '', 'last_run_note' => '', 'last_run_rep' => ''];

function arf_setting(PDO $conn, int $cid, string $name): string
{
    arf_ensure($conn);
    $st = $conn->prepare('SELECT value FROM ars_renewal_setting WHERE company_id = ? AND name = ?');
    $st->execute([$cid, $name]);
    $v = $st->fetchColumn();
    return $v === false ? (ARF_DEFAULTS[$name] ?? '') : (string)$v;
}

function arf_set_setting(PDO $conn, int $cid, string $name, string $value): void
{
    if (!isset(ARF_DEFAULTS[$name]) && strncmp($name, 'tpl_', 4) !== 0) {
        return;
    }
    $conn->prepare('INSERT INTO ars_renewal_setting (company_id, name, value) VALUES (?,?,?) ON DUPLICATE KEY UPDATE value = VALUES(value)')
        ->execute([$cid, $name, $value]);
}

/** SQL for "only the tenants ticked for automatic emails". $b is the alias of ars_bookings. */
function arf_scope_sql(PDO $conn, int $cid, string $b = 'b'): string
{
    return " AND {$b}.id IN (SELECT booking_id FROM ars_renewal_auto WHERE company_id = " . (int)$cid . ')'
        . " AND {$b}.id NOT IN (SELECT booking_id FROM ars_renewal_pause WHERE company_id = " . (int)$cid . ')';
}

/** Bookings being negotiated: no automatic email goes to them until staff resume. */
function arf_paused_ids(PDO $conn, int $cid): array
{
    arf_ensure($conn);
    $st = $conn->prepare('SELECT booking_id FROM ars_renewal_pause WHERE company_id = ?');
    $st->execute([$cid]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

function arf_set_pause(PDO $conn, int $cid, int $bookingId, bool $pause): void
{
    if ($pause) {
        $conn->prepare('INSERT IGNORE INTO ars_renewal_pause (company_id, booking_id) VALUES (?,?)')->execute([$cid, $bookingId]);
    } else {
        $conn->prepare('DELETE FROM ars_renewal_pause WHERE company_id = ? AND booking_id = ?')->execute([$cid, $bookingId]);
    }
}

/** The price and dates staff agreed after a negotiation. The next "wants to renew" reply is queued with these, not the booking's own figures. */
function arf_all_terms(PDO $conn, int $cid): array
{
    arf_ensure($conn);
    $st = $conn->prepare('SELECT booking_id, terms FROM ars_renewal_terms WHERE company_id = ?');
    $st->execute([$cid]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['booking_id']] = (array)json_decode((string)$r['terms'], true);
    }
    return $out;
}

function arf_set_terms(PDO $conn, int $cid, int $bookingId, ?array $terms): void
{
    arf_ensure($conn);
    if ($terms === null) {
        $conn->prepare('DELETE FROM ars_renewal_terms WHERE company_id = ? AND booking_id = ?')->execute([$cid, $bookingId]);
        return;
    }
    $conn->prepare('REPLACE INTO ars_renewal_terms (company_id, booking_id, terms) VALUES (?,?,?)')->execute([$cid, $bookingId, json_encode($terms)]);
}

function arf_selected(PDO $conn, int $cid): array
{
    arf_ensure($conn);
    $st = $conn->prepare('SELECT booking_id FROM ars_renewal_auto WHERE company_id = ?');
    $st->execute([$cid]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

function arf_save_selected(PDO $conn, int $cid, array $bookingIds): void
{
    $conn->prepare('DELETE FROM ars_renewal_auto WHERE company_id = ?')->execute([$cid]);
    $ins = $conn->prepare('INSERT IGNORE INTO ars_renewal_auto (company_id, booking_id) VALUES (?,?)');
    foreach (array_unique(array_map('intval', $bookingIds)) as $id) {
        if ($id > 0) {
            $ins->execute([$cid, $id]);
        }
    }
}

/**
 * What the agent will send next to one stay, and when. $case: its ars_renewal_case row or null.
 * Returns ['kind' => first|reminder|null, 'date' => Y-m-d|null, 'text' => sentence for the screen].
 */
function arf_next_email(PDO $conn, int $cid, array $stay, ?array $case, bool $auto): array
{
    if (!$auto) {
        return ['kind' => null, 'date' => null, 'text' => 'Not automatic'];
    }
    $today = date('Y-m-d');
    if (!$case) {
        $d = date('Y-m-d', strtotime($stay['check_out'] . ' -' . (int)arf_setting($conn, $cid, 'days_before') . ' days'));
        return ['kind' => 'first', 'date' => max($d, $today), 'text' => '1st email'];
    }
    if ($case['stage'] === 'first_sent' && !$case['replied_at']) {
        $d = date('Y-m-d', strtotime($case['first_at'] . ' +' . (int)arf_setting($conn, $cid, 'reminder_days') . ' days'));
        return ['kind' => 'reminder', 'date' => max($d, $today), 'text' => 'Reminder'];
    }
    if ($case['replied_at'] && in_array($case['stage'], ['first_sent', 'reminded'], true)) {
        return ['kind' => null, 'date' => null, 'text' => 'Replied: waiting for you'];
    }
    return ['kind' => null, 'date' => null, 'text' => 'No more automatic emails'];
}

function arf_booking(PDO $conn, int $cid, int $bookingId): ?array
{
    $st = $conn->prepare("SELECT b.id, b.booking_number, b.check_in, b.check_out, b.status, b.total_amount, b.deposit_amount, g.first_name, g.last_name, g.email, u.unit_number
        FROM ars_bookings b LEFT JOIN ars_guests g ON g.id = b.guest_id LEFT JOIN re_units u ON u.id = b.unit_id
        WHERE b.id = ? AND b.company_id = ?");
    $st->execute([$bookingId, $cid]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Active stays ending within $days days (counted from $offset days from today: 1 = tomorrow's run) that have no case yet and were not already extended. */
function arf_candidates(PDO $conn, int $cid, int $days, int $offset = 0): array
{
    arf_ensure($conn);
    $st = $conn->prepare("SELECT b.id, b.booking_number, b.check_in, b.check_out, g.first_name, g.last_name, g.email, u.unit_number
        FROM ars_bookings b LEFT JOIN ars_guests g ON g.id = b.guest_id LEFT JOIN re_units u ON u.id = b.unit_id
        WHERE b.company_id = ? AND b.status IN ('confirmed','checked_in')
          AND b.check_out >= CURDATE() + INTERVAL ? DAY AND b.check_out <= CURDATE() + INTERVAL ? DAY
          AND NOT EXISTS (SELECT 1 FROM ars_renewal_case c WHERE c.booking_id = b.id)
          AND NOT EXISTS (SELECT 1 FROM ars_bookings n WHERE n.company_id = b.company_id AND n.unit_id = b.unit_id
              AND n.guest_id = b.guest_id AND n.id <> b.id AND n.status NOT IN ('cancelled','expired') AND n.check_in >= b.check_out)
        " . arf_scope_sql($conn, $cid) . "
        ORDER BY b.check_out ASC");
    $st->execute([$cid, $offset, $days + $offset]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Bookings that will start within the next 30 days of the window, for the "coming up" list. */
function arf_upcoming(PDO $conn, int $cid, int $limit = 5): array
{
    $st = $conn->prepare("SELECT b.id, b.check_out, g.first_name, g.last_name, g.email, u.unit_number
        FROM ars_bookings b LEFT JOIN ars_guests g ON g.id = b.guest_id LEFT JOIN re_units u ON u.id = b.unit_id
        WHERE b.company_id = ? AND b.status IN ('confirmed','checked_in') AND b.check_out >= CURDATE()
          AND NOT EXISTS (SELECT 1 FROM ars_renewal_case c WHERE c.booking_id = b.id)
        " . arf_scope_sql($conn, $cid) . "
        ORDER BY b.check_out ASC LIMIT " . (int)$limit);
    $st->execute([$cid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function arf_due_reminders(PDO $conn, int $cid, int $days): array
{
    $st = $conn->prepare("SELECT c.* FROM ars_renewal_case c JOIN ars_bookings b ON b.id = c.booking_id
        WHERE c.company_id = ? AND c.stage = 'first_sent' AND c.first_at <= NOW() - INTERVAL ? DAY" . arf_scope_sql($conn, $cid) . " AND c.replied_at IS NULL");
    $st->execute([$cid, $days]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function arf_d(string $ymd): string
{
    return date('j F Y', strtotime($ymd));
}

const ARF_PLACEHOLDERS = ['{name}' => 'tenant first name', '{unit}' => 'unit number', '{end_date}' => 'current check-out date', '{reply_by}' => 'date to reply by'];

/** The standard wording: kind => [subject, body]. Blank line = new paragraph. */
function arf_default_templates(): array
{
    $sign = "Best regards,\nAdmin Department\nARS Vacation Homes Rental L.L.C";
    $ask = "We would like to confirm whether you wish to extend your stay in Unit {unit} beyond the current expiry date of {end_date}.\n\n"
        . "Kindly confirm your preference regarding the upcoming extension, whether you intend to renew or vacate, at your earliest convenience. We kindly request your response by {reply_by}.\n\n"
        . "Thank you, and we look forward to hearing from you.\n\n" . $sign;
    return [
        'first' => ['Your stay in Unit {unit} - extend or vacate?', "Dear {name},\n\nI hope you are doing well.\n\n" . $ask],
        'reminder' => ['Reminder: Your stay in Unit {unit} - extend or vacate?', "Dear {name},\n\nThis is a gentle reminder of our earlier email. We have not yet received your reply.\n\n" . $ask],
        'contract' => ['Your renewal contract - Unit {unit}', "Dear {name},\n\nThank you for confirming that you wish to extend your stay in Unit {unit}.\n\n"
            . "Please find the renewal contract attached. Kindly sign it and send it back to us, and let us know the date on which you will make the payment.\n\n"
            . "Thank you, and we look forward to hearing from you.\n\n" . $sign],
    ];
}

/** The wording in use for a kind: [subject, body] (the edited one, or the standard one). */
function arf_template(PDO $conn, int $cid, string $kind): array
{
    $d = arf_default_templates()[$kind];
    $subj = arf_setting($conn, $cid, 'tpl_' . $kind . '_subject');
    $body = arf_setting($conn, $cid, 'tpl_' . $kind . '_body');
    return [$subj !== '' ? $subj : $d[0], $body !== '' ? $body : $d[1]];
}

/** [subject, html] for kind first | reminder | contract, from the wording in use. */
function arf_email(PDO $conn, int $cid, string $kind, array $b, string $replyBy): array
{
    [$subject, $body] = arf_template($conn, $cid, $kind);
    $vals = ['{name}' => trim((string)$b['first_name']) ?: 'Guest', '{unit}' => (string)$b['unit_number'],
        '{end_date}' => arf_d($b['check_out']), '{reply_by}' => arf_d($replyBy)];
    $subject = strtr($subject, $vals);
    $html = '';
    foreach (preg_split('/\R{2,}/', trim(strtr(str_replace("\r", '', $body), $vals))) as $para) {
        $html .= '<p>' . nl2br(htmlspecialchars($para, ENT_QUOTES, 'UTF-8')) . '</p>';
    }
    return [$subject, $html];
}

/** What the renewal contract would say if nothing is changed: the current rent and deposit, from the old check-out for the same nights. */
function arf_contract_defaults(array $b): array
{
    $nights = max(1, (int)round((strtotime($b['check_out']) - strtotime($b['check_in'])) / 86400));
    return [
        'rent' => $b['total_amount'] !== null ? number_format((float)$b['total_amount'], 2, '.', '') : '',
        'deposit' => (float)($b['deposit_amount'] ?? 0) > 0 ? number_format((float)$b['deposit_amount'], 2, '.', '') : '',
        'start' => $b['check_out'],
        'end' => date('Y-m-d', strtotime($b['check_out'] . " +{$nights} days")),
    ];
}

/** The figures typed on the "Tenant said yes" form, checked. Throws a sentence fit for the screen. */
function arf_contract_input(array $src): array
{
    $num = static function ($v): string {
        $v = str_replace(',', '', trim((string)$v));
        return $v === '' ? '' : (is_numeric($v) && (float)$v >= 0 ? number_format((float)$v, 2, '.', '') : 'bad');
    };
    $rent = $num($src['rent'] ?? '');
    $dep = $num($src['deposit'] ?? '');
    $start = (string)($src['start'] ?? '');
    $end = (string)($src['end'] ?? '');
    if ($rent === 'bad' || $dep === 'bad') {
        throw new RuntimeException('The rent and the deposit must be numbers.');
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end) || $end <= $start) {
        throw new RuntimeException('Give a start date and an end date after it.');
    }
    return ['rent' => $rent, 'deposit' => $dep, 'start' => $start, 'end' => $end];
}

/** The renewal contract as a PDF file. $over: the agreed figures (see arf_contract_input), else the defaults. Caller deletes the file. */
function arf_contract_pdf(PDO $conn, int $cid, array $b, array $over = []): string
{
    $data = arc_values_from_booking($conn, $cid, (int)$b['id']);
    if (!$data) {
        throw new RuntimeException('Booking not found for the contract.');
    }
    $v = $over ?: arf_contract_defaults($b);
    $data['rent'] = $v['rent'];
    $data['security_deposit'] = $v['deposit'];
    $data['start_date'] = $v['start'];
    $data['end_date'] = $v['end'];
    $data['contract_date'] = date('Y-m-d');
    $data['booking_id'] = (int)$b['id'];
    $data = arc_input($data);
    $rel = arc_generate_pdf(arc_contract_html($conn, $cid, $data, null, false), arc_letterhead($conn, $cid, null), (int)$b['id']);
    return bsc_base_path() . '/' . $rel;
}

/** The same email a tenant would get, sent (or drafted) to the ARS inbox only, marked [TEST]. Changes no case. */
function arf_test_mail(PDO $conn, int $cid, array $b, string $kind, bool $send, ?int $userId): string
{
    $by = min(date('Y-m-d', strtotime('+' . (int)arf_setting($conn, $cid, 'reminder_days') . ' days')), $b['check_out']);
    [$subject, $html] = arf_email($conn, $cid, $kind, $b, max($by, date('Y-m-d')));
    $subject = '[TEST for ' . trim((string)$b['email']) . '] ' . $subject;
    $action = $send ? 'test_send' : 'test_draft';
    try {
        $id = $send ? agm_send(AGM_TEST_TO, $subject, $html) : agm_draft(AGM_TEST_TO, $subject, $html);
        agm_log($conn, $cid, (int)$b['id'], $action, AGM_TEST_TO, $subject, null, $id, null, $userId);
    } catch (Throwable $e) {
        agm_log($conn, $cid, (int)$b['id'], $action, AGM_TEST_TO, $subject, null, null, $e->getMessage(), $userId);
        throw $e;
    }
    return 'Test mail ' . ($send ? 'sent' : 'saved as a draft') . ' in ' . AGM_TEST_TO . '.';
}

/**
 * One email of the flow: first | reminder | contract. Sends it when $send, otherwise leaves a Gmail draft.
 * Creates or advances the booking's case. Returns a short sentence for the screen.
 */
function arf_dispatch(PDO $conn, int $cid, array $b, string $kind, bool $send, ?int $userId, array $contractOver = []): string
{
    arf_ensure($conn);
    $to = trim((string)$b['email']);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('No valid email for ' . trim($b['first_name'] . ' ' . $b['last_name']) . ' (Unit ' . $b['unit_number'] . ').');
    }
    $case = $conn->prepare('SELECT * FROM ars_renewal_case WHERE booking_id = ?');
    $case->execute([(int)$b['id']]);
    $case = $case->fetch(PDO::FETCH_ASSOC) ?: null;
    // The guard against doubles: each kind is allowed from one stage only.
    $from = ['first' => [null], 'reminder' => ['first_sent'], 'contract' => ['first_sent', 'reminded', 'renew', 'first_draft', 'reminder_draft']][$kind];
    if (!in_array($case['stage'] ?? null, $from, true)) {
        throw new RuntimeException('Not allowed now: this booking is at "' . (ARF_STAGES[$case['stage'] ?? ''] ?? 'not started') . '".');
    }
    $replyBy = min(date('Y-m-d', strtotime('+' . (int)arf_setting($conn, $cid, 'reminder_days') . ' days')), $b['check_out']);
    if ($replyBy < date('Y-m-d')) {
        $replyBy = date('Y-m-d');
    }
    [$subject, $html] = arf_email($conn, $cid, $kind, $b, $replyBy);
    $realTo = $to;
    $pdf = '';
    $attach = [];
    $name = null;
    $action = $send ? 'send' : 'draft';
    try {
        if ($kind === 'contract') {
            $pdf = arf_contract_pdf($conn, $cid, $b, $contractOver);
            $name = 'ARS_renewal_contract_Unit_' . preg_replace('/[^A-Za-z0-9]+/', '_', (string)$b['unit_number']) . '.pdf';
            $attach = [['path' => $pdf, 'name' => $name]];
        }
        $id = $send ? agm_send($to, $subject, $html, $attach) : agm_draft($to, $subject, $html, $attach);
        $threadId = agm_last_thread();
        agm_log($conn, $cid, (int)$b['id'], $action, $to, $subject, $name, $id, null, $userId);
    } catch (Throwable $e) {
        agm_log($conn, $cid, (int)$b['id'], $action, $to, $subject, $name, null, $e->getMessage(), $userId);
        throw $e;
    } finally {
        if ($pdf && is_file($pdf)) {
            @unlink($pdf);
        }
    }
    $stage = ['first' => [$send ? 'first_sent' : 'first_draft', 'first_at'],
        'reminder' => [$send ? 'reminded' : 'reminder_draft', 'reminder_at'],
        'contract' => [$send ? 'contract_sent' : 'contract_draft', 'contract_at']][$kind];
    if ($case) {
        $conn->prepare("UPDATE ars_renewal_case SET stage = ?, {$stage[1]} = NOW(), draft_id = ?, to_email = ?, thread_id = COALESCE(thread_id, NULLIF(?, '')) WHERE id = ?")
            ->execute([$stage[0], $send ? null : $id, $realTo, $threadId, $case['id']]);
    } else {
        $conn->prepare("INSERT INTO ars_renewal_case (company_id, booking_id, stage, to_email, draft_id, thread_id, {$stage[1]}) VALUES (?,?,?,?,?,NULLIF(?, ''),NOW())")
            ->execute([$cid, (int)$b['id'], $stage[0], $realTo, $send ? null : $id, $threadId]);
    }
    return ($send ? 'Sent' : 'Draft saved') . ': ' . $subject . ' → ' . $to;
}

/** A drafted email went out (staff pressed send in Gmail, or "Send now" here). */
function arf_mark_sent(PDO $conn, int $caseId, int $cid): void
{
    $map = ['first_draft' => ['first_sent', 'first_at'], 'reminder_draft' => ['reminded', 'reminder_at'], 'contract_draft' => ['contract_sent', 'contract_at']];
    $st = $conn->prepare('SELECT stage FROM ars_renewal_case WHERE id = ? AND company_id = ?');
    $st->execute([$caseId, $cid]);
    $m = $map[(string)$st->fetchColumn()] ?? null;
    if ($m) {
        $conn->prepare("UPDATE ars_renewal_case SET stage = ?, {$m[1]} = NOW(), draft_id = NULL WHERE id = ?")->execute([$m[0], $caseId]);
    }
}

/** Staff or the reply reader set a plain stage: renew | signed | paid | declined. */
/**
 * Opens the same stay as a case in Reem (ARS renewals), where the renewal is priced and paid, or the move-out is recorded.
 * Never throws: the Gmail side has already done its part, so a Reem problem comes back as a line to show.
 */
function arf_open_reem_case(PDO $conn, int $userId, int $bookingId): string
{
    require_once __DIR__ . '/ars_renewal_agent.php';
    if (!ara_configured()) {
        return 'Not opened in Reem: the line to Reem is not set up (ARS_REEM_URL, ARS_REEM_DOOR_KEY).';
    }
    try {
        $r = ara_reem(ara_employee_code($conn, $userId), 'POST', '/start', ['booking_id' => $bookingId]);
        return !empty($r['existing']) ? 'Already open in Reem (ARS renewals).' : 'Opened in Reem (ARS renewals): price the renewal or record the move-out there.';
    } catch (Throwable $e) {
        return 'Not opened in Reem: ' . $e->getMessage();
    }
}

/**
 * Reem reads the guest's latest reply and suggests an answer. Reem only returns text: nothing is sent from Reem, and nothing
 * is sent from here either; staff decide and send through the Gmail flow. Read once per reply, then kept on the case.
 * $messages is the Gmail thread (agm_thread_messages). Returns the reading, or null when there is no guest reply.
 * Throws with a sentence fit to show when Reem cannot read it.
 */
function arf_read_reply(PDO $conn, int $cid, int $userId, int $bookingId, array $messages): ?array
{
    arf_ensure($conn);
    $guest = null;
    $ours = '';
    foreach ($messages as $m) {
        if (stripos((string)$m['from'], AGM_FROM) !== false) {
            $ours = (string)$m['text'];
        } else {
            $guest = $m;
        }
    }
    if (!$guest || trim((string)$guest['text']) === '') {
        return null;
    }
    $st = $conn->prepare('SELECT id, reply_intent, reply_summary, reply_suggestion, reply_new_end, reply_msg_at FROM ars_renewal_case WHERE booking_id = ? AND company_id = ?');
    $st->execute([$bookingId, $cid]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) {
        return null;
    }
    if ($c['reply_intent'] && (int)$c['reply_msg_at'] === (int)$guest['at']) {
        return ['intent' => $c['reply_intent'], 'summary' => (string)$c['reply_summary'], 'suggestion' => (string)$c['reply_suggestion'], 'new_end' => (string)$c['reply_new_end']];
    }
    require_once __DIR__ . '/ars_renewal_agent.php';
    $b = arf_booking($conn, $cid, $bookingId);
    if (!$b) {
        return null;
    }
    $r = ara_reem(ara_employee_code($conn, $userId), 'POST', '/read-reply', [
        'text' => $guest['text'], 'ours' => $ours, 'unit' => (string)($b['unit_number'] ?? ''),
        'guest' => trim(($b['first_name'] ?? '') . ' ' . ($b['last_name'] ?? '')), 'check_out' => (string)($b['check_out'] ?? ''),
    ], 60);
    $intent = in_array($r['intent'] ?? '', ['renew', 'move_out', 'negotiating'], true) ? $r['intent'] : 'unclear';
    $newEnd = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($r['new_check_out'] ?? '')) ? $r['new_check_out'] : null;
    $conn->prepare('UPDATE ars_renewal_case SET reply_intent = ?, reply_summary = ?, reply_suggestion = ?, reply_new_end = ?, reply_msg_at = ? WHERE id = ?')
        ->execute([$intent, mb_substr((string)($r['summary'] ?? ''), 0, 250), (string)($r['suggested_reply'] ?? ''), $newEnd, (int)$guest['at'], $c['id']]);
    return ['intent' => $intent, 'summary' => (string)($r['summary'] ?? ''), 'suggestion' => (string)($r['suggested_reply'] ?? ''), 'new_end' => (string)$newEnd];
}

function arf_set_stage(PDO $conn, int $caseId, int $cid, string $stage): void
{
    $col = ['renew' => 'renew_at', 'signed' => 'signed_at', 'paid' => 'paid_at', 'declined' => 'declined_at'][$stage] ?? null;
    if ($col) {
        $conn->prepare("UPDATE ars_renewal_case SET stage = ?, {$col} = NOW() WHERE id = ? AND company_id = ?")->execute([$stage, $caseId, $cid]);
    }
}

/**
 * Reads the ARS Gmail: 1) finds renewal questions already sent (also by hand, before this tool existed) and records the case
 * as "1st email sent" with the real date; 2) marks cases where the guest has answered. Read-only on Gmail. Returns lines.
 */
function arf_sync_gmail(PDO $conn, int $cid): array
{
    arf_ensure($conn);
    if (!agm_can_read()) {
        return ['Gmail read permission is missing: click "Allow reading" in the Gmail box.'];
    }
    $out = [];
    $found = 0;
    $list = agm_get('messages', ['q' => 'in:sent "wish to extend your stay in Unit" newer_than:60d', 'maxResults' => 100]);
    $msgs = [];
    foreach ($list['messages'] ?? [] as $m) {
        $msgs[] = agm_get('messages/' . $m['id'], ['format' => 'full']);
    }
    // Oldest first: the 1st email of a booking is the earliest question sent to that guest and unit.
    usort($msgs, static fn($a, $b) => (int)$a['internalDate'] <=> (int)$b['internalDate']);
    foreach ($msgs as $msg) {
        $subject = agm_header($msg, 'Subject');
        if (stripos($subject, '[TEST') === 0 || !preg_match('/wish to extend your stay in Unit\s+([A-Za-z0-9\-]+)/i', agm_body_text($msg['payload'] ?? []), $um)) {
            continue;
        }
        if (!preg_match('/[\w.+\-]+@[\w.\-]+/', agm_header($msg, 'To'), $em)) {
            continue;
        }
        $st = $conn->prepare("SELECT b.id FROM ars_bookings b JOIN ars_guests g ON g.id = b.guest_id JOIN re_units u ON u.id = b.unit_id
            WHERE b.company_id = ? AND LOWER(g.email) = LOWER(?) AND u.unit_number = ? AND b.status IN ('confirmed','checked_in')
              AND b.check_out >= CURDATE() - INTERVAL 5 DAY AND b.check_in <= ? ORDER BY b.check_out DESC LIMIT 1");
        // check_in <= sent date: the question belongs to the stay running when it was sent, never to the guest's next booking.
        $st->execute([$cid, $em[0], $um[1], date('Y-m-d', (int)round(((int)$msg['internalDate']) / 1000))]);
        $bid = (int)$st->fetchColumn();
        if (!$bid) {
            continue;
        }
        $sentAt = date('Y-m-d H:i:s', (int)round(((int)$msg['internalDate']) / 1000));
        $ins = $conn->prepare("INSERT INTO ars_renewal_case (company_id, booking_id, stage, to_email, first_at, thread_id) VALUES (?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE thread_id = IF(stage = 'first_sent' AND first_at > VALUES(first_at), VALUES(thread_id), thread_id),
                first_at = IF(stage = 'first_sent' AND first_at > VALUES(first_at), VALUES(first_at), first_at)");
        $ins->execute([$cid, $bid, 'first_sent', $em[0], $sentAt, $msg['threadId'] ?? null]);
        if ($ins->rowCount() === 1) {
            $found++;
            $out[] = 'Found in Gmail: question already sent to ' . $em[0] . ' (Unit ' . $um[1] . ') on ' . substr($sentAt, 0, 10) . '.';
        }
    }
    // Contracts already sent (by hand or by this tool): a sent email with an attachment that speaks of the new tenancy / renewal contract.
    $cl = agm_get('messages', ['q' => 'in:sent has:attachment ("new tenancy contract" OR "renewal contract") newer_than:60d', 'maxResults' => 100]);
    $cmsgs = [];
    foreach ($cl['messages'] ?? [] as $m) {
        $cmsgs[] = agm_get('messages/' . $m['id'], ['format' => 'metadata', 'metadataHeaders' => ['To', 'Subject']]);
    }
    usort($cmsgs, static fn($a, $b) => (int)$a['internalDate'] <=> (int)$b['internalDate']);
    foreach ($cmsgs as $msg) {
        if (stripos(agm_header($msg, 'Subject'), '[TEST') === 0 || !preg_match('/[\w.+\-]+@[\w.\-]+/', agm_header($msg, 'To'), $em)) {
            continue;
        }
        $sentAt = date('Y-m-d H:i:s', (int)round(((int)$msg['internalDate']) / 1000));
        $st = $conn->prepare("SELECT c.id, c.stage FROM ars_renewal_case c JOIN ars_bookings b ON b.id = c.booking_id JOIN ars_guests g ON g.id = b.guest_id
            WHERE c.company_id = ? AND LOWER(g.email) = LOWER(?) AND c.stage IN ('first_sent','reminded','renew','contract_draft','first_draft','reminder_draft')
              AND c.first_at <= ? ORDER BY b.check_out DESC LIMIT 1");
        $st->execute([$cid, $em[0], $sentAt]);
        if ($c = $st->fetch(PDO::FETCH_ASSOC)) {
            $conn->prepare("UPDATE ars_renewal_case SET stage = 'contract_sent', contract_at = ?, renew_at = COALESCE(renew_at, ?) WHERE id = ?")->execute([$sentAt, $sentAt, $c['id']]);
            $out[] = 'Found in Gmail: contract already sent to ' . $em[0] . ' on ' . substr($sentAt, 0, 10) . '.';
        }
    }
    // Replies: any message in the thread that is not from ARS itself.
    $open = $conn->prepare("SELECT id, thread_id, first_at FROM ars_renewal_case WHERE company_id = ? AND thread_id IS NOT NULL AND replied_at IS NULL
        AND stage IN ('first_sent','reminded','first_draft','reminder_draft')");
    $open->execute([$cid]);
    foreach ($open->fetchAll(PDO::FETCH_ASSOC) as $c) {
        try {
            $th = agm_get('threads/' . $c['thread_id'], ['format' => 'metadata', 'metadataHeaders' => 'From']);
        } catch (Throwable $e) {
            continue;
        }
        foreach ($th['messages'] ?? [] as $tm) {
            if (stripos(agm_header($tm, 'From'), AGM_FROM) === false) {
                $conn->prepare('UPDATE ars_renewal_case SET replied_at = ? WHERE id = ?')
                    ->execute([date('Y-m-d H:i:s', (int)round(((int)$tm['internalDate']) / 1000)), $c['id']]);
                $out[] = 'A guest reply was found for case #' . $c['id'] . '.';
                break;
            }
        }
    }
    return $out ?: ['Gmail checked: nothing new.'];
}

/** The daily run, for the ticked tenants only. Returns lines for the screen or the cron log. */
function arf_run(PDO $conn, int $cid, bool $force, ?int $userId): array
{
    if (!$force && arf_setting($conn, $cid, 'auto_on') !== '1') {
        return ['Automatic is off.'];
    }
    $rep = ['sent' => [], 'review' => [], 'stopped' => ''];
    $lines = arf_run_inner($conn, $cid, $force, $userId, $rep);
    arf_set_setting($conn, $cid, 'last_run_at', date('Y-m-d H:i:s'));
    arf_set_setting($conn, $cid, 'last_run_note', mb_substr(implode(' | ', $lines), 0, 95));
    // The 5 pm report (cron/ars_renewal_report.php) shows what this run did.
    arf_set_setting($conn, $cid, 'last_run_rep', json_encode(['date' => date('Y-m-d'), 'rep' => $rep]));
    return $lines;
}
function arf_run_inner(PDO $conn, int $cid, bool $force, ?int $userId, array &$rep): array
{
    $out = [];
    // Look at Gmail first, so a question that was already sent is never sent again.
    try {
        $out = array_merge($out, arf_sync_gmail($conn, $cid));
    } catch (Throwable $e) {
        $rep['stopped'] = 'Could not read Gmail (' . $e->getMessage() . '). Nothing was sent.';
        return ['Stopped: ' . $rep['stopped']];
    }
    foreach (arf_candidates($conn, $cid, (int)arf_setting($conn, $cid, 'days_before')) as $b) {
        try {
            $out[] = arf_dispatch($conn, $cid, $b, 'first', true, $userId);
            $rep['sent'][] = ['What' => '1st email', 'unit' => $b['unit_number'], 'who' => trim($b['first_name'] . ' ' . $b['last_name']), 'to' => $b['email'],
                'why' => arf_ends_text($b['check_out']) . '. Asked whether they want to extend or leave.'];
        } catch (Throwable $e) {
            $out[] = 'Skipped Unit ' . $b['unit_number'] . ': ' . $e->getMessage();
            $rep['review'][] = ['unit' => $b['unit_number'], 'who' => trim($b['first_name'] . ' ' . $b['last_name']), 'why' => '1st email not sent: ' . $e->getMessage()];
        }
    }
    foreach (arf_due_reminders($conn, $cid, (int)arf_setting($conn, $cid, 'reminder_days')) as $c) {
        try {
            $b = arf_booking($conn, $cid, (int)$c['booking_id']);
            $out[] = arf_dispatch($conn, $cid, $b, 'reminder', true, $userId);
            $rep['sent'][] = ['What' => 'Reminder', 'unit' => $b['unit_number'], 'who' => trim($b['first_name'] . ' ' . $b['last_name']), 'to' => $b['email'],
                'why' => arf_ends_text($b['check_out']) . '. No reply to the 1st email (sent ' . substr((string)$c['first_at'], 0, 10) . ').'];
        } catch (Throwable $e) {
            $out[] = 'Reminder skipped: ' . $e->getMessage();
            $rep['review'][] = ['unit' => $b['unit_number'] ?? '?', 'who' => '', 'why' => 'Reminder not sent: ' . $e->getMessage()];
        }
    }
    $actor = $userId ?: (int)arf_setting($conn, $cid, 'auto_by');
    // Contracts queued by an earlier run go out first; a contract queued by this run waits for the next one (the report shows it).
    $out = array_merge($out, arf_send_queued($conn, $cid, $actor, $rep));
    $out = array_merge($out, arf_follow_replies($conn, $cid, $actor, false, $rep));
    return $out ?: ['Nothing to do today.'];
}

/** The label and colour for Reem's reading of a reply. */
function arf_intent_badge(?string $intent): string
{
    $m = ['renew' => ['Wants to renew', 'success'], 'move_out' => ['Leaving', 'secondary'], 'negotiating' => ['Negotiating', 'warning text-dark'], 'unclear' => ['Unclear', 'dark']];
    if (!$intent || !isset($m[$intent])) {
        return '';
    }
    return '<span class="badge bg-' . $m[$intent][1] . '" title="Reem\'s reading of the reply">' . $m[$intent][0] . '</span>';
}

/**
 * The day after a guest replies (the daily run): Reem reads the reply and the next step happens by itself, for the ticked,
 * not-paused tenants only. Everything is sent through the Gmail API from ars.holidayhomes@gmail.com.
 *   wants to renew -> the renewal contract is QUEUED for the next run, and today's report shows its rent and dates; the next run
 *                     sends it through the Gmail API (rent and dates as booked; the end date the guest asked for, if any)
 *   negotiating    -> automatic emails for that tenant are paused; staff take over
 *   leaving        -> the case opens in Reem; staff confirm with "Not renewing"
 *   unclear        -> nothing; staff read the thread
 * Each reply is acted on once. $dry only reports what it would do. Returns lines for the screen or the cron log.
 */
function arf_follow_replies(PDO $conn, int $cid, int $actor, bool $dry, ?array &$rep = null): array
{
    arf_ensure($conn);
    $rep = $rep ?? ['sent' => [], 'review' => [], 'stopped' => ''];
    $st = $conn->prepare("SELECT c.id, c.booking_id, c.thread_id, c.reply_acted, c.reply_msg_at FROM ars_renewal_case c JOIN ars_bookings b ON b.id = c.booking_id
        WHERE c.company_id = ? AND c.stage IN ('first_sent','reminded') AND c.replied_at IS NOT NULL AND c.thread_id IS NOT NULL" . arf_scope_sql($conn, $cid));
    $st->execute([$cid]);
    $cases = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$cases) {
        return [];
    }
    if ($actor <= 0) {
        $rep['review'][] = ['unit' => '', 'who' => '', 'why' => 'Replies were not read: turn Automatic ON from your own login so Reem knows who is asking.'];
        return ['Replies were not read: turn Automatic ON from your own login so Reem knows who is asking.'];
    }
    $out = [];
    foreach ($cases as $c) {
        $bid = (int)$c['booking_id'];
        $b = arf_booking($conn, $cid, $bid);
        $unit = 'Unit ' . ($b['unit_number'] ?? $bid);
        $who = trim(($b['first_name'] ?? '') . ' ' . ($b['last_name'] ?? ''));
        try {
            $msgs = agm_thread_messages((string)$c['thread_id']);
            $rd = arf_read_reply($conn, $cid, $actor, $bid, $msgs);
            if (!$rd) {
                continue;
            }
            $now = $conn->prepare('SELECT reply_msg_at, reply_acted FROM ars_renewal_case WHERE id = ?');
            $now->execute([$c['id']]);
            $row = $now->fetch(PDO::FETCH_ASSOC);
            if ((int)$row['reply_acted'] === (int)$row['reply_msg_at']) {
                continue; // this reply was already acted on
            }
            if ($rd['intent'] === 'renew') {
                $agreed = arf_all_terms($conn, $cid)[$bid] ?? null;
                $over = $agreed ?: arf_contract_defaults($b);
                if (!$agreed && $rd['new_end'] !== '' && $rd['new_end'] > $over['start']) {
                    $over['end'] = $rd['new_end'];
                }
                $over = arf_contract_input($over);
                if ($dry) {
                    $out[] = $unit . ': wants to renew, would queue the contract (' . $over['start'] . ' to ' . $over['end'] . ($agreed ? ', at the agreed price' : '') . ').';
                    continue;
                }
                $due = date('Y-m-d', strtotime('+1 day'));
                $conn->prepare('UPDATE ars_renewal_case SET queued_for = ?, queued_contract = ? WHERE id = ?')->execute([$due, json_encode($over), $c['id']]);
                if ($agreed) {
                    arf_set_terms($conn, $cid, $bid, null); // used once
                }
                $out[] = $unit . ': wants to renew. The contract is queued for the next run (' . $due . ')' . ($agreed ? ' at the agreed price' : '') . '.';
            } elseif ($rd['intent'] === 'negotiating') {
                $out[] = $unit . ': negotiating, ' . ($dry ? 'would pause' : 'automatic emails paused') . '. Staff take over.';
                $rep['review'][] = ['bid' => $bid, 'unit' => $b['unit_number'], 'who' => $who, 'ends' => arf_ends_text($b['check_out']), 'why' => 'Negotiating: ' . $rd['summary'] . ' (automatic emails paused; reply from Gmail)'];
                if (!$dry) {
                    arf_set_pause($conn, $cid, $bid, true);
                }
            } elseif ($rd['intent'] === 'move_out') {
                $out[] = $unit . ': leaving, ' . ($dry ? 'would open' : 'opened') . ' in Reem. Staff confirm with "Not renewing".';
                $rep['review'][] = ['bid' => $bid, 'unit' => $b['unit_number'], 'who' => $who, 'ends' => arf_ends_text($b['check_out']), 'why' => 'Leaving: ' . $rd['summary'] . ' (click "Not renewing" to confirm)'];
                if (!$dry) {
                    arf_open_reem_case($conn, $actor, $bid);
                }
            } else {
                $out[] = $unit . ': the reply is unclear. Staff please read the thread.';
                $rep['review'][] = ['bid' => $bid, 'unit' => $b['unit_number'], 'who' => $who, 'ends' => arf_ends_text($b['check_out']), 'why' => 'Unclear reply: ' . $rd['summary'] . ' (read the thread)'];
            }
            if (!$dry) {
                $conn->prepare('UPDATE ars_renewal_case SET reply_acted = reply_msg_at WHERE id = ?')->execute([$c['id']]);
            }
        } catch (Throwable $e) {
            $out[] = $unit . ': reply not handled (' . $e->getMessage() . ').';
            $rep['review'][] = ['bid' => $bid, 'unit' => $b['unit_number'] ?? '', 'who' => $who, 'why' => 'Reply not handled: ' . $e->getMessage()];
        }
    }
    return $out;
}

/** "ends Fri 25 Dec 2026, in 10 days" for a check-out date. */
function arf_ends_text(?string $checkOut): string
{
    if (!$checkOut) {
        return '';
    }
    $n = (int)round((strtotime($checkOut) - strtotime(date('Y-m-d'))) / 86400);
    return 'ends ' . date('D j M Y', strtotime($checkOut)) . ($n > 0 ? ', in ' . $n . ' day' . ($n === 1 ? '' : 's') : ($n === 0 ? ', today' : ', ' . (-$n) . ' day' . ($n === -1 ? '' : 's') . ' ago'));
}

/** "Mon 14 Dec" (Dubai time) for the moment the guest's reply came in, or ''. */
function arf_agreed_on($epoch): string
{
    if (!$epoch) {
        return '';
    }
    $d = new DateTime('@' . (int)$epoch);
    $d->setTimezone(new DateTimeZone('Asia/Dubai'));
    return $d->format('D j M');
}

const ARF_PAGE_URL = 'https://sys.saifholdinggroup.com/modules/ars/renewal_cases.php';

/** The run report is sent from the live site only: a copy on a PC (REEM_READ_ONLY is on there) never sends it. */
function arf_report_live(): bool
{
    return !(defined('REEM_READ_ONLY') && REEM_READ_ONLY);
}

/** What tomorrow's 09:00 run will do: 1st emails, reminders, queued contracts, and the replies it will read. */
function arf_plan_tomorrow(PDO $conn, int $cid): array
{
    arf_ensure($conn);
    $plan = ['first' => [], 'reminder' => [], 'contract' => arf_queued($conn, $cid), 'read' => []];
    foreach (arf_candidates($conn, $cid, (int)arf_setting($conn, $cid, 'days_before'), 1) as $b) {
        $plan['first'][] = $b;
    }
    $q = $conn->prepare("SELECT c.first_at, b.check_out, g.first_name, g.last_name, g.email, u.unit_number
        FROM ars_renewal_case c JOIN ars_bookings b ON b.id = c.booking_id LEFT JOIN ars_guests g ON g.id = b.guest_id LEFT JOIN re_units u ON u.id = b.unit_id
        WHERE c.company_id = ? AND c.stage = 'first_sent' AND c.replied_at IS NULL AND DATE(c.first_at) + INTERVAL ? DAY <= CURDATE() + INTERVAL 1 DAY"
        . arf_scope_sql($conn, $cid) . ' ORDER BY u.unit_number');
    $q->execute([$cid, (int)arf_setting($conn, $cid, 'reminder_days')]);
    $plan['reminder'] = $q->fetchAll(PDO::FETCH_ASSOC);
    $q = $conn->prepare("SELECT c.replied_at, b.check_out, g.first_name, g.last_name, u.unit_number
        FROM ars_renewal_case c JOIN ars_bookings b ON b.id = c.booking_id LEFT JOIN ars_guests g ON g.id = b.guest_id LEFT JOIN re_units u ON u.id = b.unit_id
        WHERE c.company_id = ? AND c.stage IN ('first_sent','reminded') AND c.replied_at IS NOT NULL AND c.thread_id IS NOT NULL
          AND (c.reply_acted IS NULL OR c.reply_acted <> c.reply_msg_at)" . arf_scope_sql($conn, $cid) . ' ORDER BY u.unit_number');
    $q->execute([$cid]);
    $plan['read'] = $q->fetchAll(PDO::FETCH_ASSOC);
    return $plan;
}

/**
 * Everything that still waits for a person from earlier days, so a negotiation cannot be forgotten: tenants paused as
 * negotiating, and replies read as leaving or unclear that nobody has dealt with. $skip = booking ids already listed today.
 */
function arf_open_items(PDO $conn, int $cid, array $skip = []): array
{
    arf_ensure($conn);
    $items = [];
    $name = static fn(array $r) => trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''));
    $q = $conn->prepare("SELECT p.booking_id, UNIX_TIMESTAMP(p.created_at) AS since, b.check_out, g.first_name, g.last_name, u.unit_number, c.reply_summary
        FROM ars_renewal_pause p JOIN ars_bookings b ON b.id = p.booking_id AND b.status IN ('confirmed','checked_in') AND b.check_out >= CURDATE()
        LEFT JOIN ars_guests g ON g.id = b.guest_id LEFT JOIN re_units u ON u.id = b.unit_id LEFT JOIN ars_renewal_case c ON c.booking_id = b.id
        WHERE p.company_id = ? AND (c.id IS NULL OR c.stage IN ('first_sent','reminded'))");
    $q->execute([$cid]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $items[(int)$r['booking_id']] = ['unit' => $r['unit_number'], 'who' => $name($r), 'ends' => arf_ends_text($r['check_out']), 'since' => (int)$r['since'],
            'why' => 'Negotiating, automatic emails paused' . ($r['reply_summary'] ? ': ' . $r['reply_summary'] : '') . '.'];
    }
    $q = $conn->prepare("SELECT c.booking_id, c.reply_intent, c.reply_summary, c.reply_msg_at, b.check_out, g.first_name, g.last_name, u.unit_number
        FROM ars_renewal_case c JOIN ars_bookings b ON b.id = c.booking_id AND b.status IN ('confirmed','checked_in') AND b.check_out >= CURDATE()
        LEFT JOIN ars_guests g ON g.id = b.guest_id LEFT JOIN re_units u ON u.id = b.unit_id
        WHERE c.company_id = ? AND c.stage IN ('first_sent','reminded') AND c.reply_acted IS NOT NULL AND c.reply_intent IN ('move_out','unclear')");
    $q->execute([$cid]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $items[(int)$r['booking_id']] ??= ['unit' => $r['unit_number'], 'who' => $name($r), 'ends' => arf_ends_text($r['check_out']), 'since' => (int)$r['reply_msg_at'],
            'why' => ($r['reply_intent'] === 'move_out' ? 'Leaving: click "Not renewing" to confirm' : 'Unclear reply: read the thread') . ($r['reply_summary'] ? ' (' . $r['reply_summary'] . ')' : '') . '.'];
    }
    foreach ($skip as $bid) {
        unset($items[(int)$bid]);
    }
    uasort($items, static fn($a, $b) => $a['since'] <=> $b['since']);
    return array_values($items);
}

/**
 * The 5 pm report for tomorrow's 09:00 run: what today's run did, what tomorrow's run will send (so it can be stopped),
 * what needs a person. Returns [subject, html]. Reads only; sends nothing.
 */
function arf_report_build(PDO $conn, int $cid): array
{
    $h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $saved = (array)json_decode((string)arf_setting($conn, $cid, 'last_run_rep'), true);
    $ranToday = ($saved['date'] ?? '') === date('Y-m-d');
    $rep = $ranToday ? (array)($saved['rep'] ?? []) : [];
    $sent = $rep['sent'] ?? [];
    $review = $rep['review'] ?? [];
    $plan = arf_plan_tomorrow($conn, $cid);
    $openN = count(arf_open_items($conn, $cid, array_filter(array_column($review, 'bid'))));
    $nSend = count($plan['first']) + count($plan['reminder']) + count($plan['contract']);
    $tom = date('D j M', strtotime('+1 day'));
    $subject = 'ARS renewals, tomorrow\'s 09:00 run (' . $tom . '): ' . ($nSend ? $nSend . ' to send' : 'nothing to send')
        . ($plan['read'] ? ', ' . count($plan['read']) . ' repl' . (count($plan['read']) === 1 ? 'y' : 'ies') . ' to read' : '') . ($review ? ', ' . count($review) . ' to review' : '') . ($openN ? ', ' . $openN . ' still waiting' : '');
    $row = static fn(string $a, string $b, string $c, string $d = '') => '<tr style="vertical-align:top"><td style="padding:3px 10px 3px 0"><b>' . $a . '</b></td><td style="padding:3px 10px 3px 0">' . $b . '</td><td style="padding:3px 10px 3px 0;color:#555">' . $c . '</td><td style="padding:3px 0">' . $d . '</td></tr>';
    $head = static fn(string $t) => '<h3 style="margin:14px 0 4px">' . $t . '</h3>';
    $who = static fn(array $r) => trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''));
    $html = '<div style="font-family:Arial,sans-serif;font-size:14px;color:#222"><p>ARS renewals, report of ' . $h(date('D j M Y')) . ' for tomorrow\'s run at 09:00.</p>';

    $html .= $head('Tomorrow at 09:00 the run will send');
    if ($nSend) {
        $html .= '<table>';
        foreach ($plan['contract'] as $q) {
            $o = (array)json_decode((string)$q['queued_contract'], true);
            $html .= $row('Renewal contract', 'Unit ' . $h($q['unit_number']) . ', ' . $h($who($q)) . ' (' . $h($q['email']) . ')', $h(arf_ends_text($q['check_out'])),
                ($q['reply_msg_at'] ? 'Agreed by email on ' . $h(arf_agreed_on($q['reply_msg_at'])) . ($q['reply_summary'] ? ' (' . $h($q['reply_summary']) . ')' : '') . '. ' : '')
                . 'Rent AED ' . $h($o['rent'] ?? '') . (($o['deposit'] ?? '') ? ', deposit AED ' . $h($o['deposit']) : '') . ', ' . $h($o['start'] ?? '') . ' to ' . $h($o['end'] ?? '') . '.');
        }
        foreach ($plan['reminder'] as $r) {
            $html .= $row('Reminder', 'Unit ' . $h($r['unit_number']) . ', ' . $h($who($r)) . ' (' . $h($r['email']) . ')', $h(arf_ends_text($r['check_out'])), 'No reply to the 1st email (sent ' . $h(substr((string)$r['first_at'], 0, 10)) . ').');
        }
        foreach ($plan['first'] as $b) {
            $html .= $row('1st email', 'Unit ' . $h($b['unit_number']) . ', ' . $h($who($b)) . ' (' . $h($b['email']) . ')', $h(arf_ends_text($b['check_out'])), 'Asks whether they want to extend or leave.');
        }
        $html .= '</table><p style="color:#555;margin:4px 0">To stop one: untick the tenant, press Negotiating, or click Not renewing on the page.</p>';
    } else {
        $html .= '<p>Nothing will be sent tomorrow.</p>';
    }
    if ($plan['read']) {
        $html .= $head('Tomorrow the run will also read these replies');
        $html .= '<table>';
        foreach ($plan['read'] as $r) {
            $html .= $row('Unit ' . $h($r['unit_number']), $h($who($r)), $h(arf_ends_text($r['check_out'])), 'Replied ' . $h(substr((string)$r['replied_at'], 0, 10)) . '. If they agree to renew, the contract is queued and goes out the day after.');
        }
        $html .= '</table>';
    }

    $html .= $head('Today\'s run');
    if (!$ranToday) {
        $html .= '<p style="color:#b00">The run did not report today. Check that the 09:00 job is running' . (arf_setting($conn, $cid, 'auto_on') === '1' ? '' : ' (Automatic is OFF)') . '.</p>';
    } else {
        if (($rep['stopped'] ?? '') !== '') {
            $html .= '<p style="color:#b00"><b>The run stopped:</b> ' . $h($rep['stopped']) . '</p>';
        }
        if ($sent) {
            $html .= '<table>';
            foreach ($sent as $x) {
                $html .= $row($h($x['What']), 'Unit ' . $h($x['unit']) . ', ' . $h($x['who']), $h($x['to']), $h($x['why'] ?? ''));
            }
            $html .= '</table>';
        } else {
            $html .= '<p>Nothing was sent today.</p>';
        }
    }
    $html .= $head('Needs your review');
    if ($review) {
        $html .= '<table>';
        foreach ($review as $x) {
            $html .= $row($x['unit'] !== '' ? 'Unit ' . $h($x['unit']) : '', $h($x['who']), $h($x['ends'] ?? ''), $h($x['why']));
        }
        $html .= '</table>';
    } else {
        $html .= '<p>Nothing to review.</p>';
    }
    $open = arf_open_items($conn, $cid, array_filter(array_column($review, 'bid')));
    $html .= $head('Still waiting for you (from earlier days)');
    if ($open) {
        $html .= '<table>';
        foreach ($open as $x) {
            $days = $x['since'] ? max(0, (int)floor((time() - $x['since']) / 86400)) : 0;
            $html .= $row('Unit ' . $h($x['unit']), $h($x['who']), $h($x['ends']), $h($x['why']) . ($x['since'] ? ' <span style="color:#b45309">Waiting ' . $days . ' day' . ($days === 1 ? '' : 's') . ' (since ' . $h(arf_agreed_on($x['since'])) . ').</span>' : ''));
        }
        $html .= '</table>';
    } else {
        $html .= '<p>Nothing is waiting from earlier days.</p>';
    }
    $html .= '<p style="margin-top:16px">To review, open <a href="' . ARF_PAGE_URL . '">ARS &rarr; Settings &rarr; Renewals by Gmail</a> (Show thread, Negotiating, Tenant said yes, Not renewing).</p>'
        . '<p style="color:#888;font-size:12px">Sent automatically at 5 pm. Replies to tenants are never sent from this report.</p></div>';
    return [$subject, $html];
}

/** The contracts queued by an earlier run, due today or before: sent now, through the Gmail API, as queued. */
function arf_send_queued(PDO $conn, int $cid, int $actor, array &$rep): array
{
    arf_ensure($conn);
    $st = $conn->prepare("SELECT c.id, c.booking_id, c.queued_contract, c.reply_msg_at, c.reply_summary FROM ars_renewal_case c JOIN ars_bookings b ON b.id = c.booking_id
        WHERE c.company_id = ? AND c.queued_for IS NOT NULL AND c.queued_for <= CURDATE() AND c.queued_contract IS NOT NULL
          AND c.stage IN ('first_sent','reminded')" . arf_scope_sql($conn, $cid));
    $st->execute([$cid]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $bid = (int)$c['booking_id'];
        $b = arf_booking($conn, $cid, $bid);
        $unit = 'Unit ' . ($b['unit_number'] ?? $bid);
        try {
            $over = arf_contract_input((array)json_decode((string)$c['queued_contract'], true));
            $out[] = $unit . ': ' . arf_dispatch($conn, $cid, $b, 'contract', true, $actor ?: null, $over);
            $conn->prepare('UPDATE ars_renewal_case SET queued_for = NULL, queued_contract = NULL WHERE id = ?')->execute([$c['id']]);
            $rep['sent'][] = ['What' => 'Renewal contract (' . $over['start'] . ' to ' . $over['end'] . ')', 'unit' => $b['unit_number'], 'who' => trim($b['first_name'] . ' ' . $b['last_name']), 'to' => $b['email'],
                'why' => arf_ends_text($b['check_out']) . '. The tenant agreed to renew' . ($c['reply_msg_at'] ? ' on ' . arf_agreed_on($c['reply_msg_at']) : '') . ($c['reply_summary'] ? ' (' . $c['reply_summary'] . ')' : '') . '; the contract was listed in the previous report.'];
            if ($actor > 0) {
                $out[] = arf_open_reem_case($conn, $actor, $bid);
            }
        } catch (Throwable $e) {
            $out[] = $unit . ': queued contract not sent (' . $e->getMessage() . ').';
            $rep['review'][] = ['unit' => $b['unit_number'] ?? '', 'who' => trim(($b['first_name'] ?? '') . ' ' . ($b['last_name'] ?? '')), 'ends' => arf_ends_text($b['check_out'] ?? null), 'why' => 'Queued contract not sent: ' . $e->getMessage()];
        }
    }
    return $out;
}

/** Contracts waiting for the next run (shown in the report and on the page). */
function arf_queued(PDO $conn, int $cid): array
{
    arf_ensure($conn);
    $st = $conn->prepare("SELECT c.queued_for, c.queued_contract, c.reply_msg_at, c.reply_summary, b.check_out, g.first_name, g.last_name, g.email, u.unit_number
        FROM ars_renewal_case c JOIN ars_bookings b ON b.id = c.booking_id LEFT JOIN ars_guests g ON g.id = b.guest_id LEFT JOIN re_units u ON u.id = b.unit_id
        WHERE c.company_id = ? AND c.queued_for IS NOT NULL AND c.queued_contract IS NOT NULL AND c.stage IN ('first_sent','reminded')" . arf_scope_sql($conn, $cid) . ' ORDER BY c.queued_for, u.unit_number');
    $st->execute([$cid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
