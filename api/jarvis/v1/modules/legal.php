<?php
/**
 * Jarvis API v1 — the Legal module: a lease as a lawyer needs to see it.
 *
 * Loaded only by ../index.php, after the key has been checked; opened directly it
 * answers nothing. $conn, $action and the jarvis_api_* helpers come from there.
 *
 * View only: every action reads, none writes. Reem's Legal cases link each case to its
 * lease here, show the lease file on the case, and check it (rent owed, bounced cheques,
 * Ejari, notices) so the lawyer sees what is wrong and what is missing.
 *
 *   ?module=legal&action=leases&q=ali
 *        up to 30 leases (any status but draft) whose lease number, tenant, building or
 *        unit matches q (2+ characters), newest first, for picking the lease of a case.
 *
 *   ?module=legal&action=lease&id=123
 *        one lease's whole file: the lease and its terms, the landlord company, the tenant's
 *        contacts, what is owed (saifsys's own lease financial summary, the same one the
 *        tenant app shows) with the open charges and what of it is overdue, the payments,
 *        the cheques (bounced ones with their reason), the security deposit, Ejari,
 *        violations and complaints, move-out notices, an open renewal, the tenant's other
 *        leases, and what saifsys's own legal desk has on the lease: its cases, notices,
 *        hearings, costs and cheque escalations.
 *
 *   ?module=legal&action=at_risk&days=30
 *        leases that may need a legal case: a cheque bounced or escalated to legal and not
 *        replaced, or rent overdue more than `days` (1-365). Every one, worst first (Reem pages
 *        them). Test leases are left out, as on saifsys's own Leases page: a building named
 *        "... test building ..." or a lease number starting TESTDEV-.
 *
 *   ?module=legal&action=lease_documents&id=123
 *        the papers on the lease's Documents tab, as saifsys's own page lists them: what was
 *        uploaded on the lease (contract, Ejari, passport, Emirates ID, visa, cheque copies,
 *        ...), the tenant's own papers still current on their earlier lease, and the signed
 *        contract scans the tenant uploaded in the portal. Details only, never the files.
 *
 *   ?module=legal&action=lease_document_file&lease_id=123&id=456   (or id=tscan_7 for a portal scan)
 *        one of those files itself, for Reem to open or read; 404 when it is not on that
 *        lease's list or its path leaves uploads/.
 *
 * Left out of lease: ID, passport and visa numbers, bank account details. The papers
 * themselves are behind lease_documents (Francis, 2026-12-08: everyone who reads leases
 * in Reem may open them).
 * Money comes from modules/realestate/includes/lease_financial_summary_service.php and
 * the deposit from security_deposit_helper.php, so the figures are the screens' figures.
 */

declare(strict_types=1);

if (!defined('JARVIS_API')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../../../modules/realestate/includes/lease_financial_summary_service.php';
require_once __DIR__ . '/../../../../modules/realestate/includes/document_watch_helper.php';

$today = (new DateTime('now', new DateTimeZone('Asia/Dubai')))->format('Y-m-d');

/** Whether a table is there: the legal desk's tables are not on every saifsys. */
function jarvis_legal_has(PDO $conn, string $table): bool
{
    static $seen = [];
    if (!array_key_exists($table, $seen)) {
        $st = $conn->prepare("SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1");
        $st->execute([$table]);
        $seen[$table] = (bool)$st->fetchColumn();
    }
    return $seen[$table];
}

function jarvis_legal_money($v): float
{
    return round((float)($v ?? 0), 2);
}

function jarvis_legal_tenant_name(array $r): string
{
    $company = trim((string)($r['company_name'] ?? ''));
    return $company !== '' ? $company : trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''));
}

function jarvis_legal_all(PDO $conn, string $sql, array $params = []): array
{
    $st = $conn->prepare($sql);
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** In-list placeholders for ids, never empty. */
function jarvis_legal_in(array $ids): array
{
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (!$ids) {
        $ids = [0];
    }
    return [implode(',', array_fill(0, count($ids), '?')), $ids];
}

/** What is owed, from saifsys's own summary, and the part of it already past its due date. */
function jarvis_legal_money_of(PDO $conn, int $companyId, int $leaseId, string $today): array
{
    $s = re_lease_financial_summary($conn, $companyId, $leaseId);
    $open = re_lease_outstanding_items($conn, $companyId, $leaseId, ['open_only' => true, 'limit' => 200]);
    $overdue = 0.0;
    $count = 0;
    $oldest = null;
    $items = [];
    foreach ($open['items'] ?? [] as $it) {
        $out = (float)($it['outstanding_amount'] ?? 0);
        if ($out <= 0.005) {
            continue;
        }
        $due = (string)($it['due_date'] ?? '');
        if ($due !== '' && $due < $today) {
            $overdue += $out;
            $count++;
            if ($oldest === null || $due < $oldest) {
                $oldest = $due;
            }
        }
        if (count($items) < 40) {
            $items[] = [
                'number' => (string)($it['document_number'] ?? ''),
                'kind' => (string)($it['class'] ?? ''),
                'description' => (string)($it['description'] ?? ''),
                'due_date' => $due,
                'total' => jarvis_legal_money($it['total_amount'] ?? 0),
                'paid' => jarvis_legal_money($it['paid_amount'] ?? 0),
                'outstanding' => jarvis_legal_money($out),
            ];
        }
    }
    $last = $s['last_payment'] ?? null;
    return [
        'as_of' => $today,
        'accounting_mode' => (string)($s['accounting_mode'] ?? ($open['accounting_mode'] ?? '')),
        'outstanding' => jarvis_legal_money($s['outstanding_total'] ?? 0),
        'rent_outstanding' => jarvis_legal_money($s['rent_outstanding'] ?? 0),
        'service_charge_outstanding' => jarvis_legal_money($s['service_charge_outstanding'] ?? 0),
        'penalties' => jarvis_legal_money($s['penalty_outstanding'] ?? 0),
        // Worked out here from the open charges: the summary's own overdue figure is the
        // whole outstanding on older (legacy) leases.
        'overdue' => jarvis_legal_money($overdue),
        'overdue_count' => $count,
        'oldest_overdue_date' => $oldest,
        'paid_total' => jarvis_legal_money($s['paid_total'] ?? 0),
        'tenant_credit' => jarvis_legal_money($s['tenant_credit'] ?? 0),
        'last_payment' => is_array($last) ? $last : null,
        'open_charges' => $items,
    ];
}

// ---------- leases: find one ----------

if ($action === 'leases') {
    $q = trim((string)($_GET['q'] ?? ''));
    if (mb_strlen($q) < 2) {
        jarvis_api_error('bad_request', 'Type at least 2 characters to search leases.', 400);
    }
    $like = '%' . $q . '%';
    $rows = jarvis_legal_all($conn, "
        SELECT l.id, l.company_id, l.lease_number, l.status, l.start_date, l.end_date,
               b.name AS building, u.unit_number AS unit,
               t.first_name, t.last_name, t.company_name
        FROM re_leases l
        JOIN re_units u ON u.id = l.unit_id
        JOIN re_buildings b ON b.id = u.building_id
        JOIN re_tenants t ON t.id = l.tenant_id
        WHERE l.status <> 'draft'
          AND (l.lease_number LIKE ? OR u.unit_number LIKE ? OR b.name LIKE ? OR t.company_name LIKE ?
               OR CONCAT(t.first_name, ' ', t.last_name) LIKE ? OR CONCAT(b.name, ' ', u.unit_number) LIKE ?)
        ORDER BY (l.status = 'active') DESC, l.end_date DESC
        LIMIT 30", [$like, $like, $like, $like, $like, $like]);
    jarvis_api_send(['ok' => true, 'leases' => array_map(static fn($r) => [
        'lease_id' => (int)$r['id'],
        'company_id' => (int)$r['company_id'],
        'lease_number' => (string)($r['lease_number'] ?? ''),
        'status' => (string)$r['status'],
        'start_date' => (string)$r['start_date'],
        'end_date' => (string)$r['end_date'],
        'building' => (string)$r['building'],
        'unit' => (string)$r['unit'],
        'tenant' => jarvis_legal_tenant_name($r),
    ], $rows)]);
}

// ---------- lease: the whole file ----------

if ($action === 'lease') {
    $id = (int)($_GET['id'] ?? 0);
    $st = $conn->prepare("
        SELECT l.*, b.name AS building, u.unit_number AS unit, u.unit_type, c.name AS landlord,
               t.id AS t_id, t.tenant_type, t.first_name, t.last_name, t.company_name, t.email AS t_email,
               t.phone AS t_phone, t.phone_alt AS t_phone_alt, t.id_type, t.visa_expiry_date
        FROM re_leases l
        JOIN re_units u ON u.id = l.unit_id
        JOIN re_buildings b ON b.id = u.building_id
        JOIN re_tenants t ON t.id = l.tenant_id
        LEFT JOIN companies c ON c.id = l.company_id
        WHERE l.id = ?");
    $st->execute([$id]);
    $l = $st->fetch(PDO::FETCH_ASSOC);
    if (!$l) {
        jarvis_api_error('not_found', 'No lease with that id in saifsys.', 404);
    }
    $companyId = (int)$l['company_id'];
    $tenantId = (int)$l['t_id'];

    $cheques = jarvis_legal_all($conn, "
        SELECT id, cheque_number, bank_name, cheque_date, cheque_amount, status, deposited_date, cleared_date, bounced_date, bounced_reason
        FROM re_post_dated_cheques WHERE lease_id = ? ORDER BY cheque_date, id LIMIT 80", [$id]);
    $chequeIds = array_map(static fn($c) => (int)$c['id'], $cheques);

    $sd = null;
    if (function_exists('re_sd_summary')) {
        try {
            $d = re_sd_summary($conn, $companyId, $id);
            $sd = [
                'amount' => jarvis_legal_money($d['expected'] ?? $l['security_deposit']),
                'received' => jarvis_legal_money($d['received'] ?? 0),
                'refundable' => jarvis_legal_money($d['refundable'] ?? 0),
                'deductions' => jarvis_legal_money($d['deductions'] ?? 0),
                'status' => (string)($d['status'] ?? ''),
                'settled_at' => in_array((string)($d['status'] ?? ''), ['refunded', 'deducted'], true) ? 'yes' : null,
            ];
        } catch (Throwable $e) {
            $sd = null;
        }
    }
    if ($sd === null) {
        $sd = ['amount' => jarvis_legal_money($l['security_deposit']), 'received' => null, 'refundable' => null, 'deductions' => null, 'status' => '', 'settled_at' => null];
    }

    $ejari = null;
    if (jarvis_legal_has($conn, 're_ejari_tracking')) {
        $e = jarvis_legal_all($conn, "SELECT ejari_number, registration_date, expiry_date, registration_status
            FROM re_ejari_tracking WHERE lease_id = ? ORDER BY id DESC LIMIT 1", [$id])[0] ?? null;
        if ($e) {
            $ejari = ['number' => (string)$e['ejari_number'], 'registration_date' => $e['registration_date'], 'expiry_date' => $e['expiry_date'], 'status' => (string)$e['registration_status']];
        }
    }
    if ($ejari === null && trim((string)($l['ejari_registration_number'] ?? '')) !== '') {
        $ejari = ['number' => (string)$l['ejari_registration_number'], 'registration_date' => $l['ejari_issue_date'], 'expiry_date' => null, 'status' => 'registered'];
    }

    $violations = jarvis_legal_has($conn, 're_tenant_issues_violations') ? jarvis_legal_all($conn, "
        SELECT reported_date, issue_type, severity, title, description, status, resolved_date
        FROM re_tenant_issues_violations WHERE lease_id = ? OR (lease_id IS NULL AND tenant_id = ?)
        ORDER BY reported_date DESC LIMIT 20", [$id, $tenantId]) : [];

    $moveOuts = jarvis_legal_has($conn, 're_move_out_notices') ? jarvis_legal_all($conn, "
        SELECT notice_date, intended_move_out_date, notice_type, notice_reason, status
        FROM re_move_out_notices WHERE lease_id = ? ORDER BY notice_date DESC LIMIT 5", [$id]) : [];

    $renewal = null;
    if (jarvis_legal_has($conn, 're_lease_renewal_workflows')) {
        $renewal = jarvis_legal_all($conn, "SELECT status FROM re_lease_renewal_workflows
            WHERE lease_id = ? AND status NOT IN ('rejected', 'cancelled', 'completed', 'converted') ORDER BY id DESC LIMIT 1", [$id])[0]['status'] ?? null;
    }

    $others = jarvis_legal_all($conn, "
        SELECT l.id, l.lease_number, l.status, l.end_date, b.name AS building, u.unit_number AS unit
        FROM re_leases l JOIN re_units u ON u.id = l.unit_id JOIN re_buildings b ON b.id = u.building_id
        WHERE l.tenant_id = ? AND l.id <> ? AND l.status IN ('active', 'has_legal_case', 'expired')
        ORDER BY l.end_date DESC LIMIT 10", [$tenantId, $id]);

    $payments = re_lease_payment_history($conn, $companyId, $id, 30)['receipts'] ?? [];

    // saifsys's own legal desk on this lease.
    $legal = ['cases' => [], 'notices' => [], 'hearings' => [], 'escalations' => []];
    if (jarvis_legal_has($conn, 're_legal_cases')) {
        [$inCheques, $chequeParams] = jarvis_legal_in($chequeIds);
        $linked = jarvis_legal_has($conn, 're_legal_case_links')
            ? " OR id IN (SELECT case_id FROM re_legal_case_links WHERE link_type = 'lease' AND link_id = ?)" : '';
        $cases = jarvis_legal_all($conn, "
            SELECT id, case_number, title, case_type, status, claim_amount, recovered_amount, external_reference,
                   jurisdiction, opened_date, filed_date, closed_date, next_action_date, deadline_date
            FROM re_legal_cases
            WHERE deleted_at IS NULL AND (lease_id = ? OR primary_cheque_id IN ($inCheques)$linked)
            ORDER BY id DESC LIMIT 10",
            array_merge([$id], $chequeParams, $linked ? [$id] : []));
        $caseIds = array_map(static fn($c) => (int)$c['id'], $cases);
        [$inCases, $caseParams] = jarvis_legal_in($caseIds);
        $costs = [];
        if (jarvis_legal_has($conn, 're_legal_case_costs')) {
            foreach (jarvis_legal_all($conn, "SELECT case_id, SUM(amount) AS total, SUM(CASE WHEN is_recoverable = 1 THEN amount ELSE 0 END) AS recoverable
                FROM re_legal_case_costs WHERE case_id IN ($inCases) GROUP BY case_id", $caseParams) as $r) {
                $costs[(int)$r['case_id']] = $r;
            }
        }
        $legal['cases'] = array_map(static fn($c) => [
            'number' => (string)$c['case_number'],
            'title' => (string)$c['title'],
            'type' => (string)$c['case_type'],
            'status' => (string)$c['status'],
            'claim' => jarvis_legal_money($c['claim_amount']),
            'recovered' => jarvis_legal_money($c['recovered_amount']),
            'court_reference' => (string)($c['external_reference'] ?? ''),
            'jurisdiction' => (string)($c['jurisdiction'] ?? ''),
            'opened' => $c['opened_date'], 'filed' => $c['filed_date'], 'closed' => $c['closed_date'],
            'next_action' => $c['next_action_date'], 'deadline' => $c['deadline_date'],
            'costs' => jarvis_legal_money($costs[(int)$c['id']]['total'] ?? 0),
            'costs_recoverable' => jarvis_legal_money($costs[(int)$c['id']]['recoverable'] ?? 0),
        ], $cases);
        if (jarvis_legal_has($conn, 're_legal_notices')) {
            $legal['notices'] = array_map(static fn($n) => [
                'type' => (string)$n['notice_type'], 'reference' => (string)($n['reference_number'] ?? ''), 'subject' => (string)($n['subject'] ?? ''),
                'issue_date' => $n['issue_date'], 'response_deadline' => $n['response_deadline'],
                'delivery_method' => (string)($n['delivery_method'] ?? ''), 'delivery_status' => (string)($n['delivery_status'] ?? ''), 'delivered_at' => $n['delivered_at'],
            ], jarvis_legal_all($conn, "SELECT notice_type, reference_number, subject, issue_date, response_deadline, delivery_method, delivery_status, delivered_at
                FROM re_legal_notices WHERE lease_id = ? OR case_id IN ($inCases) ORDER BY issue_date DESC, id DESC LIMIT 15", array_merge([$id], $caseParams)));
        }
        if (jarvis_legal_has($conn, 're_legal_hearings')) {
            $legal['hearings'] = array_map(static fn($h) => [
                'type' => (string)$h['event_type'], 'title' => (string)$h['title'], 'date' => $h['scheduled_date'], 'time' => $h['scheduled_time'],
                'location' => (string)($h['location'] ?? ''), 'status' => (string)$h['status'], 'outcome' => (string)($h['outcome'] ?? ''),
            ], jarvis_legal_all($conn, "SELECT event_type, title, scheduled_date, scheduled_time, location, status, outcome
                FROM re_legal_hearings WHERE case_id IN ($inCases) ORDER BY scheduled_date DESC LIMIT 15", $caseParams));
        }
    }
    if (jarvis_legal_has($conn, 're_legal_cheque_escalations')) {
        $legal['escalations'] = array_map(static fn($e) => [
            'type' => (string)$e['type'], 'cheque_number' => (string)$e['cheque_number'], 'amount' => jarvis_legal_money($e['cheque_amount']),
            'cheque_date' => $e['cheque_date'], 'reason' => (string)($e['reason'] ?? ''), 'status' => (string)$e['status'], 'at' => $e['created_at'],
        ], jarvis_legal_all($conn, "SELECT type, cheque_number, cheque_amount, cheque_date, reason, status, created_at
            FROM re_legal_cheque_escalations WHERE lease_id = ? ORDER BY id DESC LIMIT 20", [$id]));
    }

    jarvis_api_send(['ok' => true, 'lease' => [
        'lease' => [
            'id' => $id,
            'company_id' => $companyId,
            'number' => (string)($l['lease_number'] ?? ''),
            'status' => (string)$l['status'],
            'start_date' => (string)$l['start_date'],
            'end_date' => (string)$l['end_date'],
            'annual_rent' => jarvis_legal_money(((float)($l['annual_rent'] ?? 0)) ?: (float)$l['monthly_rent'] * 12),
            'service_charge_monthly' => jarvis_legal_money($l['monthly_service_charge'] ?? 0),
            // The contract's own charges, so a dispute over one (e.g. the chiller fee) is checked against the lease, not the tenant's word.
            'chiller_fee' => jarvis_legal_money($l['chiller_fees'] ?? 0),
            'admin_fee' => jarvis_legal_money($l['admin_fees'] ?? 0),
            'parking_fee' => !empty($l['has_additional_parking']) ? jarvis_legal_money($l['additional_parking_fee'] ?? 0) : 0.0,
            'store_fee' => !empty($l['has_additional_store']) ? jarvis_legal_money($l['additional_store_fee'] ?? 0) : 0.0,
            'security_deposit' => jarvis_legal_money($l['security_deposit']),
            'installments' => (int)($l['number_of_installments'] ?? 0),
            'payment_method' => (string)($l['payment_method'] ?? ''),
            'grace_period_days' => (int)($l['grace_period_days'] ?? 0),
            'penalty_rate_percent' => jarvis_legal_money($l['penalty_rate_percent'] ?? 0),
            'move_in_date' => $l['move_in_date'],
            'move_out_date' => $l['move_out_date'],
            'termination_date' => $l['termination_date'] ?? null,
            'termination_reason' => $l['termination_reason'] ?? null,
            'ejari_number' => (string)($l['ejari_registration_number'] ?? ''),
            'renewal_terms' => (string)($l['renewal_terms'] ?? ''),
            'notes' => mb_substr((string)($l['notes'] ?? ''), 0, 1500),
            'landlord' => (string)($l['landlord'] ?? ''),
        ],
        'building' => (string)$l['building'],
        'unit' => (string)$l['unit'],
        'unit_type' => (string)($l['unit_type'] ?? ''),
        'tenant' => [
            'name' => jarvis_legal_tenant_name($l),
            'type' => (string)($l['tenant_type'] ?? ''),
            'email' => strtolower(trim((string)($l['t_email'] ?? ''))),
            'phone' => (string)($l['t_phone'] ?? ''),
            'phone_alt' => (string)($l['t_phone_alt'] ?? ''),
            'id_type' => (string)($l['id_type'] ?? ''),
            'visa_expiry' => $l['visa_expiry_date'],
        ],
        'money' => jarvis_legal_money_of($conn, $companyId, $id, $today),
        'payments' => array_map(static fn($p) => [
            'date' => $p['payment_date'] ?? null, 'amount' => jarvis_legal_money($p['amount'] ?? 0), 'method' => (string)($p['payment_method'] ?? ''),
            'receipt' => $p['receipt_number'] ?? null, 'reference' => $p['reference_number'] ?? null,
        ], $payments),
        'cheques' => array_map(static fn($c) => [
            'number' => (string)$c['cheque_number'], 'bank' => (string)($c['bank_name'] ?? ''), 'date' => $c['cheque_date'],
            'amount' => jarvis_legal_money($c['cheque_amount']), 'status' => (string)$c['status'],
            'cleared_date' => $c['cleared_date'], 'bounced_date' => $c['bounced_date'], 'bounced_reason' => $c['bounced_reason'],
        ], $cheques),
        'deposit' => $sd,
        'ejari' => $ejari,
        'violations' => array_map(static fn($v) => [
            'date' => $v['reported_date'], 'type' => (string)$v['issue_type'], 'severity' => (string)$v['severity'], 'title' => (string)$v['title'],
            'description' => mb_substr((string)$v['description'], 0, 500), 'status' => (string)$v['status'], 'resolved_date' => $v['resolved_date'],
        ], $violations),
        'move_out_notices' => array_map(static fn($n) => [
            'notice_date' => $n['notice_date'], 'move_out_date' => $n['intended_move_out_date'], 'type' => (string)$n['notice_type'],
            'reason' => (string)($n['notice_reason'] ?? ''), 'status' => (string)$n['status'],
        ], $moveOuts),
        'renewal' => $renewal,
        'other_leases' => array_map(static fn($o) => [
            'lease_id' => (int)$o['id'], 'lease_number' => (string)($o['lease_number'] ?? ''), 'status' => (string)$o['status'],
            'end_date' => $o['end_date'], 'building' => (string)$o['building'], 'unit' => (string)$o['unit'],
        ], $others),
        'saifsys_legal' => $legal,
    ]]);
}

// ---------- at_risk: leases that may need a case ----------

if ($action === 'at_risk') {
    $days = max(1, min(365, (int)($_GET['days'] ?? 30)));
    $cutoff = (new DateTime($today))->modify("-$days days")->format('Y-m-d');

    // Candidates cheaply first: a bounced or escalated cheque, or a charge unpaid since before the cutoff.
    $ids = [];
    foreach (jarvis_legal_all($conn, "SELECT DISTINCT lease_id FROM re_post_dated_cheques WHERE status IN ('bounced', 'legal_escalated') LIMIT 2000") as $r) {
        $ids[(int)$r['lease_id']] = true;
    }
    foreach (jarvis_legal_all($conn, "SELECT DISTINCT lease_id FROM re_invoices WHERE status <> 'cancelled' AND outstanding_amount > 0.005 AND due_date < ? LIMIT 2000", [$cutoff]) as $r) {
        $ids[(int)$r['lease_id']] = true;
    }
    foreach (jarvis_legal_all($conn, "SELECT DISTINCT lease_id FROM re_lease_installments WHERE status IN ('pending', 'overdue') AND installment_date < ? LIMIT 2000", [$cutoff]) as $r) {
        $ids[(int)$r['lease_id']] = true;
    }
    [$in, $params] = jarvis_legal_in(array_keys($ids));
    $leases = jarvis_legal_all($conn, "
        SELECT l.id, l.company_id, l.lease_number, l.status, l.end_date, b.name AS building, u.unit_number AS unit,
               t.first_name, t.last_name, t.company_name,
               (SELECT COUNT(*) FROM re_post_dated_cheques c WHERE c.lease_id = l.id AND c.status IN ('bounced', 'legal_escalated')) AS bounced,
               (SELECT COALESCE(SUM(c.cheque_amount), 0) FROM re_post_dated_cheques c WHERE c.lease_id = l.id AND c.status IN ('bounced', 'legal_escalated')) AS bounced_amount
        FROM re_leases l
        JOIN re_units u ON u.id = l.unit_id
        JOIN re_buildings b ON b.id = u.building_id
        JOIN re_tenants t ON t.id = l.tenant_id
        WHERE l.id IN ($in) AND l.status IN ('active', 'expired', 'terminated', 'has_legal_case')
          AND b.name NOT LIKE '%test building%' AND COALESCE(l.lease_number, '') NOT LIKE 'TESTDEV-%'", $params);

    $out = [];
    foreach ($leases as $r) {
        $m = jarvis_legal_money_of($conn, (int)$r['company_id'], (int)$r['id'], $today);
        $late = $m['oldest_overdue_date'] !== null && $m['oldest_overdue_date'] < $cutoff;
        if ((int)$r['bounced'] === 0 && !$late) {
            continue; // paid since, or the old charge was settled by allocation
        }
        $out[] = [
            'lease_id' => (int)$r['id'],
            'lease_number' => (string)($r['lease_number'] ?? ''),
            'status' => (string)$r['status'],
            'end_date' => $r['end_date'],
            'building' => (string)$r['building'],
            'unit' => (string)$r['unit'],
            'tenant' => jarvis_legal_tenant_name($r),
            'bounced' => (int)$r['bounced'],
            'bounced_amount' => jarvis_legal_money($r['bounced_amount']),
            'overdue' => $m['overdue'],
            'oldest_overdue_date' => $m['oldest_overdue_date'],
            'outstanding' => $m['outstanding'],
        ];
    }
    usort($out, static fn($a, $b) => [$b['bounced'] > 0, $b['overdue'] + $b['bounced_amount']] <=> [$a['bounced'] > 0, $a['overdue'] + $a['bounced_amount']]);
    jarvis_api_send(['ok' => true, 'days' => $days, 'leases' => $out]);
}

// ---------- lease_documents: the Documents tab ----------

/**
 * Every paper on a lease's Documents tab, the same list modules/realestate/ajax_get_documents.php
 * gives the page: the lease's own uploads, the tenant's papers still current on their other
 * lease (carried over on a renewal), and the tenant's signed contract scans from the portal.
 * Each with `path`, kept here only to serve the file; it is taken out before sending.
 */
function jarvis_legal_lease_documents(PDO $conn, int $leaseId): ?array
{
    $st = $conn->prepare("SELECT id, company_id FROM re_leases WHERE id = ?");
    $st->execute([$leaseId]);
    $lease = $st->fetch(PDO::FETCH_ASSOC);
    if (!$lease) {
        return null;
    }
    $companyId = (int)$lease['company_id'];
    $out = [];
    $add = static function (array $d, string $id, ?string $from = null) use (&$out): void {
        $type = trim((string)($d['document_type_name'] ?? '')) !== ''
            ? (string)$d['document_type_name']
            : ucwords(str_replace('_', ' ', (string)($d['document_type'] ?? 'other')));
        $out[] = [
            'id' => $id,
            'type' => $type,
            'name' => (string)($d['document_name'] ?? ''),
            'file_name' => (string)($d['file_name'] ?? ''),
            'size' => (int)($d['file_size'] ?? 0),
            'mime' => (string)($d['mime_type'] ?? ''),
            'uploaded_at' => $d['created_at'] ?? null,
            'uploaded_by' => (string)($d['uploaded_by_name'] ?? ''),
            'expires' => !empty($d['expiry_date']) ? substr((string)$d['expiry_date'], 0, 10) : null,
            'from_lease' => $from,
            'path' => (string)($d['file_path'] ?? ''),
        ];
    };

    foreach (jarvis_legal_all($conn, "
        SELECT d.*, u.username AS uploaded_by_name, dt.document_type_name
        FROM re_documents d
        LEFT JOIN user u ON u.id = d.uploaded_by
        LEFT JOIN re_document_types dt ON dt.id = d.document_type_id
        WHERE d.company_id = ? AND d.related_type = 'lease' AND d.related_id = ?", [$companyId, $leaseId]) as $d) {
        $add($d, (string)(int)$d['id']);
    }

    // The tenant's own papers (Emirates ID, visa, passport) often sit on the lease before a
    // renewal only; saifsys's page shows them here while they are still the current copy.
    try {
        $personTypes = re_doc_sql_list(RE_DOC_PERSON_TYPES);
        foreach (jarvis_legal_all($conn, "
            SELECT d.*, u.username AS uploaded_by_name, dt.document_type_name, ol.lease_number AS from_lease_number
            FROM re_documents d
            JOIN re_leases ol ON ol.id = d.related_id AND d.related_type = 'lease'
            JOIN re_leases cur ON cur.id = ? AND cur.company_id = d.company_id
                 AND cur.status IN (" . re_doc_sql_list(RE_DOC_WATCH_LEASE_STATUSES) . ")
            LEFT JOIN user u ON u.id = d.uploaded_by
            LEFT JOIN re_document_types dt ON dt.id = d.document_type_id
            WHERE d.company_id = ? AND ol.tenant_id = cur.tenant_id AND ol.id <> cur.id AND ol.deleted_at IS NULL
              AND d.document_type IN ({$personTypes}) AND " . re_doc_watched_sql('d'), [$leaseId, $companyId]) as $d) {
            $add($d, (string)(int)$d['id'], (string)($d['from_lease_number'] ?? ''));
        }
    } catch (Throwable $e) {
        // an older saifsys without the watch columns: the lease's own papers are enough
    }

    if (jarvis_legal_has($conn, 're_tenancy_contract_tenant_uploads')) {
        foreach (jarvis_legal_all($conn, "
            SELECT id, stored_path AS file_path, original_filename AS file_name, file_size, mime_type, uploaded_at AS created_at
            FROM re_tenancy_contract_tenant_uploads
            WHERE company_id = ? AND lease_id = ? AND superseded_at IS NULL", [$companyId, $leaseId]) as $d) {
            $d['document_type_name'] = 'Tenant signed tenancy scan';
            $d['uploaded_by_name'] = 'Tenant (portal)';
            $add($d, 'tscan_' . (int)$d['id']);
        }
    }

    usort($out, static fn($a, $b) => strcmp((string)$b['uploaded_at'], (string)$a['uploaded_at']));
    return $out;
}

/** The file on disk for a stored path, only when it is under uploads/ (as documents_file.php). */
function jarvis_legal_upload_file(string $appRoot, string $path): ?string
{
    $rel = ltrim($path, '/');
    $uploads = realpath($appRoot . '/uploads');
    foreach ([$appRoot . '/' . $rel, $appRoot . '/modules/realestate/' . $rel] as $candidate) {
        $real = realpath($candidate);
        if ($real && $uploads && is_file($real) && strpos($real, $uploads . DIRECTORY_SEPARATOR) === 0) {
            return $real;
        }
    }
    return null;
}

if ($action === 'lease_documents') {
    $docs = jarvis_legal_lease_documents($conn, (int)($_GET['id'] ?? 0));
    if ($docs === null) {
        jarvis_api_error('not_found', 'No lease with that id in saifsys.', 404);
    }
    jarvis_api_send(['ok' => true, 'documents' => array_map(static function (array $d): array {
        $d['has_file'] = $d['path'] !== '';
        unset($d['path']);
        return $d;
    }, $docs)]);
}

if ($action === 'lease_document_file') {
    $want = (string)($_GET['id'] ?? '');
    $hit = null;
    foreach (jarvis_legal_lease_documents($conn, (int)($_GET['lease_id'] ?? 0)) ?? [] as $d) {
        if ($d['id'] === $want) {
            $hit = $d;
            break;
        }
    }
    $file = $hit && $hit['path'] !== '' ? jarvis_legal_upload_file(dirname(__DIR__, 4), $hit['path']) : null;
    if ($file === null) {
        jarvis_api_error('not_found', 'That document has no file.', 404);
    }
    $type = $hit['mime'] ?: ((new finfo(FILEINFO_MIME_TYPE))->file($file) ?: 'application/octet-stream');
    header('Content-Type: ' . $type);
    header('Content-Length: ' . filesize($file));
    header('Content-Disposition: attachment; filename="' . rawurlencode($hit['file_name'] ?: basename($file)) . '"');
    readfile($file);
    exit;
}

jarvis_api_error('not_found', 'Unknown Legal action.', 404);
