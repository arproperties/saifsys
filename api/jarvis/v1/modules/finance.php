<?php
/**
 * Jarvis API v1 — the Finance module: the read-only door Ledgerly (the books of record)
 * syncs leases, cheques, receipts, vendor bills, vendor payments and expenses through.
 *
 * Loaded only by ../index.php, after the key has been checked; opened directly it
 * answers nothing. $conn, $action and the jarvis_api_* helpers come from there.
 * Ledgerly calls with X-Ledgerly-Key, which index.php limits to this module.
 *
 * View only: every action reads, none writes. Every query is scoped by `company`, and
 * money is returned as strings with 2 decimals, as stored.
 *
 *   ?module=finance&action=leases&company=N&from=YYYY-MM-DD&offset=0&limit=100
 *        leases (not deleted, not draft, ending on/after `from`) with tenant, unit,
 *        building, fees, installments, cheques (re_post_dated_cheques, photo from
 *        re_lease_cheques), payments (re_payments) and their allocations. `ids` lists
 *        every matching lease id across all pages, for delete detection.
 *   ?module=finance&action=bills&company=N&from=…            vendor bills (not draft)
 *   ?module=finance&action=vendor_payments&company=N&from=…  vendor payments (posted|void)
 *   ?module=finance&action=expenses&company=N&from=…         expenses (posted|cancelled)
 *        each with offset/limit/total/ids like leases.
 *   ?module=finance&action=vouchers&company=N&from=…[&to=…]   finance module vouchers (fin_vouchers) with lines,
 *        where each came from (link) and the operational bill/payment it repeats, if any
 *   ?module=finance&action=bank_accounts&company=N
 *   ?module=finance&action=suppliers&company=N        construction suppliers (co_suppliers), subcontractor flag
 *   ?module=finance&action=file&ref=<kind>:<id>[&company=N]
 *        streams one attachment's bytes (not JSON). Kinds: cheque_photo (cheque id),
 *        vendor_bill (attachment id), vendor_bill_doc (bill id), expense (attachment id),
 *        journal (attachment id). The file must sit inside uploads/.
 */

declare(strict_types=1);

if (!defined('JARVIS_API')) {
    http_response_code(404);
    exit;
}

/** saifsys root (api/jarvis/v1/modules → four levels up). */
function fin_api_root(): string
{
    return dirname(__DIR__, 4);
}

function fin_api_has_table(PDO $conn, string $table): bool
{
    static $cache = [];
    if (!array_key_exists($table, $cache)) {
        $st = $conn->prepare("SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1");
        $st->execute([$table]);
        $cache[$table] = (bool)$st->fetchColumn();
    }
    return $cache[$table];
}

function fin_api_has_column(PDO $conn, string $table, string $column): bool
{
    static $cache = [];
    $k = $table . '.' . $column;
    if (!array_key_exists($k, $cache)) {
        $st = $conn->prepare("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1");
        $st->execute([$table, $column]);
        $cache[$k] = (bool)$st->fetchColumn();
    }
    return $cache[$k];
}

/** `t.col` when the column exists, else NULL — for SELECT lists. */
function fin_api_col(PDO $conn, string $table, string $alias, string $column): string
{
    return fin_api_has_column($conn, $table, $column) ? "$alias.`$column`" : 'NULL';
}

/** Money as a 2-decimal string; null stays null. */
function fin_api_money($v): ?string
{
    if ($v === null || $v === '') {
        return null;
    }
    return number_format((float)$v, 2, '.', '');
}

/** Money where null means 0 (fees). */
function fin_api_money0($v): string
{
    return fin_api_money($v) ?? '0.00';
}

function fin_api_int($v): ?int
{
    return ($v === null || $v === '') ? null : (int)$v;
}

function fin_api_str($v): ?string
{
    return $v === null ? null : (string)$v;
}

/** Only real dates; MySQL zero dates become null. */
function fin_api_date($v): ?string
{
    if ($v === null || $v === '' || strncmp((string)$v, '0000-00-00', 10) === 0) {
        return null;
    }
    return (string)$v;
}

/** Integer list → "1,2,3" for an IN (…) clause; "0" for an empty list. */
function fin_api_in(array $ids): string
{
    $ids = array_values(array_unique(array_map('intval', $ids)));
    return $ids ? implode(',', $ids) : '0';
}

/**
 * Where a stored relative path really is, or null when it is missing or outside uploads/.
 * Paths are stored as "uploads/…" (sometimes with a leading "/" or "../../").
 */
function fin_api_resolve_upload(?string $stored): ?string
{
    $stored = trim(str_replace('\\', '/', (string)$stored));
    if ($stored === '' || strpos($stored, "\0") !== false) {
        return null;
    }
    $root = fin_api_root();
    $uploads = realpath($root . '/uploads');
    if ($uploads === false) {
        return null;
    }
    $pos = strpos($stored, 'uploads/');
    $rel = $pos !== false ? substr($stored, $pos) : ltrim($stored, '/');
    $real = realpath($root . '/' . $rel);
    if ($real === false || !is_file($real)) {
        return null;
    }
    $prefix = rtrim($uploads, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    $cmp = DIRECTORY_SEPARATOR === '\\' ? 'strncasecmp' : 'strncmp';
    if ($cmp($real, $prefix, strlen($prefix)) !== 0) {
        return null;
    }
    return $real;
}

function fin_api_file_entry(string $ref, ?string $name, ?string $path, $mime = null, $size = null): array
{
    $real = fin_api_resolve_upload($path);
    return [
        'file' => $ref,
        'name' => (string)($name !== null && $name !== '' ? $name : basename((string)$path)),
        'mime' => $mime !== null && $mime !== '' ? (string)$mime : null,
        'size' => $real !== null ? (int)filesize($real) : fin_api_int($size),
        'exists' => $real !== null,
    ];
}

function fin_api_tenant_name(array $r): string
{
    $company = trim((string)($r['t_company_name'] ?? ''));
    if ($company !== '') {
        return $company;
    }
    return trim(trim((string)($r['t_first_name'] ?? '')) . ' ' . trim((string)($r['t_last_name'] ?? '')));
}

/** id => {id, code, name} for re_chart_of_accounts ids in one company. */
function fin_api_accounts(PDO $conn, int $company, array $ids): array
{
    $ids = array_filter(array_map('intval', $ids));
    if (!$ids || !fin_api_has_table($conn, 're_chart_of_accounts')) {
        return [];
    }
    $st = $conn->prepare("SELECT id, account_code, account_name FROM re_chart_of_accounts
        WHERE company_id = ? AND id IN (" . fin_api_in($ids) . ")");
    $st->execute([$company]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $out[(int)$a['id']] = ['id' => (int)$a['id'], 'code' => (string)$a['account_code'], 'name' => (string)$a['account_name']];
    }
    return $out;
}

/** id => {id, account_number, name} for re_bank_accounts ids in one company. */
function fin_api_banks(PDO $conn, int $company, array $ids): array
{
    $ids = array_filter(array_map('intval', $ids));
    if (!$ids) {
        return [];
    }
    $st = $conn->prepare("SELECT id, account_name, account_number, gl_account_id FROM re_bank_accounts
        WHERE company_id = ? AND id IN (" . fin_api_in($ids) . ")");
    $st->execute([$company]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $b) {
        $out[(int)$b['id']] = [
            'id' => (int)$b['id'],
            'account_number' => fin_api_str($b['account_number']),
            'name' => fin_api_str($b['account_name']),
            'gl_account_id' => fin_api_int($b['gl_account_id']),
        ];
    }
    return $out;
}

/** id => {id, name, trn} for re_vendors ids in one company. */
function fin_api_vendors(PDO $conn, int $company, array $ids): array
{
    $ids = array_filter(array_map('intval', $ids));
    if (!$ids || !fin_api_has_table($conn, 're_vendors')) {
        return [];
    }
    $st = $conn->prepare("SELECT id, vendor_name, tax_id FROM re_vendors WHERE company_id = ? AND id IN (" . fin_api_in($ids) . ")");
    $st->execute([$company]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $v) {
        $out[(int)$v['id']] = ['id' => (int)$v['id'], 'name' => (string)$v['vendor_name'], 'trn' => fin_api_str($v['tax_id'])];
    }
    return $out;
}

/** company / from / offset / limit from the query string. */
function fin_api_params(bool $needFrom): array
{
    $company = (int)($_GET['company'] ?? 0);
    if ($company <= 0) {
        jarvis_api_error('bad_request', 'company (the saifsys company id) is required.', 400);
    }
    $from = (string)($_GET['from'] ?? '2026-01-01');
    if ($needFrom) {
        $d = DateTime::createFromFormat('!Y-m-d', $from);
        if (!$d || $d->format('Y-m-d') !== $from) {
            jarvis_api_error('bad_request', 'from must be YYYY-MM-DD.', 400);
        }
    }
    $offset = max(0, (int)($_GET['offset'] ?? 0));
    $limit = max(1, min(500, (int)($_GET['limit'] ?? 100)));
    return [$company, $from, $offset, $limit];
}

/** All matching ids (every page) + total for a WHERE clause. */
function fin_api_ids(PDO $conn, string $sql, array $params): array
{
    $st = $conn->prepare($sql);
    $st->execute($params);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

// ------------------------------------------------------------------------------------------

if ($action === 'bank_accounts') {
    [$company] = fin_api_params(false);
    $iban = fin_api_col($conn, 're_bank_accounts', 'b', 'iban');
    $st = $conn->prepare("SELECT b.id, b.account_name, b.bank_name, b.account_number, $iban AS iban, b.currency,
            b.gl_account_id, b.is_active, coa.account_code, coa.account_name AS gl_name
        FROM re_bank_accounts b
        LEFT JOIN re_chart_of_accounts coa ON coa.id = b.gl_account_id AND coa.company_id = b.company_id
        WHERE b.company_id = ? ORDER BY b.id");
    $st->execute([$company]);
    jarvis_api_send(['ok' => true, 'bank_accounts' => array_map(static fn($b) => [
        'id' => (int)$b['id'],
        'name' => fin_api_str($b['account_name']),
        'bank_name' => fin_api_str($b['bank_name']),
        'account_number' => fin_api_str($b['account_number']),
        'iban' => fin_api_str($b['iban']),
        'currency' => fin_api_str($b['currency']),
        'is_active' => (int)$b['is_active'],
        'gl_account' => $b['gl_account_id'] ? ['id' => (int)$b['gl_account_id'], 'code' => fin_api_str($b['account_code']), 'name' => fin_api_str($b['gl_name'])] : null,
    ], $st->fetchAll(PDO::FETCH_ASSOC))]);
}

if ($action === 'leases') {
    [$company, $from, $offset, $limit] = fin_api_params(true);

    $where = "l.company_id = ? AND l.deleted_at IS NULL AND l.status <> 'draft' AND l.end_date >= ?";
    $ids = fin_api_ids($conn, "SELECT l.id FROM re_leases l WHERE $where ORDER BY l.id", [$company, $from]);

    $st = $conn->prepare("
        SELECT l.*, t.id AS t_id, t.company_name AS t_company_name, t.first_name AS t_first_name,
               t.last_name AS t_last_name, t.email AS t_email, t.phone AS t_phone,
               u.id AS u_id, u.unit_number AS u_number, b.id AS b_id, b.name AS b_name
        FROM re_leases l
        LEFT JOIN re_tenants t ON t.id = l.tenant_id AND t.company_id = l.company_id
        LEFT JOIN re_units u ON u.id = l.unit_id
        LEFT JOIN re_buildings b ON b.id = u.building_id
        WHERE $where
        ORDER BY l.id
        LIMIT $limit OFFSET $offset");
    $st->execute([$company, $from]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $leaseIds = array_map(static fn($r) => (int)$r['id'], $rows);
    $in = fin_api_in($leaseIds);

    // Children, one query per kind for the whole page (no per-lease queries).
    $installments = [];
    $vatCol = fin_api_col($conn, 're_lease_installments', 'i', 'vat_amount');
    $st = $conn->prepare("SELECT i.id, i.lease_id, i.installment_date, i.amount, $vatCol AS vat_amount, i.installment_type, i.status
        FROM re_lease_installments i WHERE i.company_id = ? AND i.lease_id IN ($in) ORDER BY i.installment_date, i.id");
    $st->execute([$company]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $i) {
        $installments[(int)$i['lease_id']][] = [
            'id' => (int)$i['id'],
            'date' => fin_api_date($i['installment_date']),
            'amount' => fin_api_money0($i['amount']),
            'vat_amount' => fin_api_money0($i['vat_amount']),
            'type' => fin_api_str($i['installment_type']),
            'status' => fin_api_str($i['status']),
        ];
    }

    $units = [];
    if (fin_api_has_table($conn, 're_lease_units')) {
        $st = $conn->prepare("SELECT lu.lease_id, lu.unit_id, lu.annual_rent, u.unit_number, u.building_id, b.name AS building_name
            FROM re_lease_units lu LEFT JOIN re_units u ON u.id = lu.unit_id LEFT JOIN re_buildings b ON b.id = u.building_id
            WHERE lu.company_id = ? AND lu.lease_id IN ($in) ORDER BY lu.lease_id, lu.sort_order, lu.id");
        $st->execute([$company]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $units[(int)$u['lease_id']][] = [
                'id' => (int)$u['unit_id'],
                'unit_number' => fin_api_str($u['unit_number']),
                'building' => $u['building_id'] ? ['id' => (int)$u['building_id'], 'name' => fin_api_str($u['building_name'])] : null,
                'annual_rent' => fin_api_money0($u['annual_rent']),
            ];
        }
    }

    // Cheque photos: re_lease_cheques by installment (newest with a photo), then by lease + cheque number.
    $photoByInst = [];
    $photoByNumber = [];
    if (fin_api_has_table($conn, 're_lease_cheques') && fin_api_has_column($conn, 're_lease_cheques', 'cheque_photo_path')) {
        $st = $conn->prepare("SELECT lease_id, installment_id, cheque_number, cheque_photo_path FROM re_lease_cheques
            WHERE company_id = ? AND lease_id IN ($in) AND cheque_photo_path IS NOT NULL AND cheque_photo_path <> '' ORDER BY id");
        $st->execute([$company]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
            if ($p['installment_id']) {
                $photoByInst[(int)$p['installment_id']] = (string)$p['cheque_photo_path'];
            }
            if (trim((string)$p['cheque_number']) !== '') {
                $photoByNumber[(int)$p['lease_id'] . '|' . trim((string)$p['cheque_number'])] = (string)$p['cheque_photo_path'];
            }
        }
    }

    $chequeRows = [];
    $st = $conn->prepare("SELECT c.* FROM re_post_dated_cheques c WHERE c.company_id = ? AND c.lease_id IN ($in) ORDER BY c.cheque_date, c.id");
    $st->execute([$company]);
    $chequeRows = $st->fetchAll(PDO::FETCH_ASSOC);

    $payRows = [];
    $st = $conn->prepare("SELECT p.* FROM re_payments p WHERE p.company_id = ? AND p.lease_id IN ($in) ORDER BY p.payment_date, p.id");
    $st->execute([$company]);
    $payRows = $st->fetchAll(PDO::FETCH_ASSOC);
    $payIn = fin_api_in(array_map(static fn($p) => (int)$p['id'], $payRows));

    $bankIds = array_merge(
        array_map(static fn($c) => (int)($c['deposit_bank_account_id'] ?? 0), $chequeRows),
        array_map(static fn($p) => (int)($p['bank_account_id'] ?? 0), $payRows)
    );
    $banks = fin_api_banks($conn, $company, $bankIds);
    $bankRef = static fn($id) => $id ? ($banks[(int)$id] ?? ['id' => (int)$id, 'account_number' => null, 'name' => null, 'gl_account_id' => null]) : null;

    // Allocations: installment (re_payment_allocations), invoice/obligation/tenant_credit
    // (re_receipt_allocations), billing item (re_billing_item_payment_allocations).
    $allocs = [];
    if ($payRows) {
        if (fin_api_has_table($conn, 're_payment_allocations')) {
            $st = $conn->prepare("SELECT id, payment_id, installment_id, amount_allocated FROM re_payment_allocations
                WHERE company_id = ? AND payment_id IN ($payIn) ORDER BY id");
            $st->execute([$company]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
                $allocs[(int)$a['payment_id']][] = ['type' => 'installment', 'installment_id' => fin_api_int($a['installment_id']),
                    'amount' => fin_api_money0($a['amount_allocated'])];
            }
        }
        if (fin_api_has_table($conn, 're_receipt_allocations')) {
            $invJoin = fin_api_has_table($conn, 're_invoices');
            $st = $conn->prepare("SELECT ra.id, ra.payment_id, ra.target_type, ra.invoice_id, ra.obligation_id, ra.amount_allocated"
                . ($invJoin ? ", inv.invoice_number, inv.invoice_date" : ", NULL AS invoice_number, NULL AS invoice_date") . "
                FROM re_receipt_allocations ra"
                . ($invJoin ? " LEFT JOIN re_invoices inv ON inv.id = ra.invoice_id AND inv.company_id = ra.company_id" : "") . "
                WHERE ra.company_id = ? AND ra.payment_id IN ($payIn) ORDER BY ra.id");
            $st->execute([$company]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
                $allocs[(int)$a['payment_id']][] = [
                    'type' => (string)$a['target_type'],
                    'installment_id' => null,
                    'invoice_id' => fin_api_int($a['invoice_id']),
                    'invoice_number' => fin_api_str($a['invoice_number']),
                    'invoice_date' => fin_api_date($a['invoice_date']),
                    'obligation_id' => fin_api_int($a['obligation_id']),
                    'amount' => fin_api_money0($a['amount_allocated']),
                ];
            }
        }
        if (fin_api_has_table($conn, 're_billing_item_payment_allocations')) {
            $st = $conn->prepare("SELECT id, payment_id, billing_item_id, amount_allocated FROM re_billing_item_payment_allocations
                WHERE company_id = ? AND payment_id IN ($payIn) ORDER BY id");
            $st->execute([$company]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
                $allocs[(int)$a['payment_id']][] = ['type' => 'billing_item', 'installment_id' => null,
                    'billing_item_id' => fin_api_int($a['billing_item_id']), 'amount' => fin_api_money0($a['amount_allocated'])];
            }
        }
    }

    $cheques = [];
    $chequeIdsByLease = [];
    $chequeByPayment = [];
    foreach ($chequeRows as $c) {
        $lid = (int)$c['lease_id'];
        $cid = (int)$c['id'];
        $chequeIdsByLease[$lid][$cid] = true;
        if (!empty($c['payment_id'])) {
            $chequeByPayment[(int)$c['payment_id']] = $cid;
        }
        $photoPath = null;
        if (!empty($c['installment_id']) && isset($photoByInst[(int)$c['installment_id']])) {
            $photoPath = $photoByInst[(int)$c['installment_id']];
        } elseif (isset($photoByNumber[$lid . '|' . trim((string)$c['cheque_number'])])) {
            $photoPath = $photoByNumber[$lid . '|' . trim((string)$c['cheque_number'])];
        }
        $photo = null;
        if ($photoPath !== null && fin_api_resolve_upload($photoPath) !== null) {
            $photo = ['file' => 'cheque_photo:' . $cid, 'name' => basename(str_replace('\\', '/', $photoPath))];
        }
        $cheques[$lid][] = [
            'id' => $cid,
            'installment_id' => fin_api_int($c['installment_id'] ?? null),
            'cheque_number' => fin_api_str($c['cheque_number']),
            'bank_name' => fin_api_str($c['bank_name']),
            'amount' => fin_api_money0($c['cheque_amount']),
            'cheque_date' => fin_api_date($c['cheque_date']),
            'received_date' => fin_api_date($c['received_date'] ?? null),
            'status' => fin_api_str($c['status']),
            'payment_method' => fin_api_str($c['payment_method'] ?? null),
            'deposited_date' => fin_api_date($c['deposited_date'] ?? null),
            'cleared_date' => fin_api_date($c['cleared_date'] ?? null),
            'bounced_date' => fin_api_date($c['bounced_date'] ?? null),
            'bounced_reason' => fin_api_str($c['bounced_reason'] ?? null),
            'replaced_by_cheque_id' => fin_api_int($c['replaced_by_cheque_id'] ?? null),
            'deposit_bank_account' => $bankRef($c['deposit_bank_account_id'] ?? null),
            'photo' => $photo,
            // additions beyond the design
            'reference_number' => fin_api_str($c['reference_number'] ?? null),
            'replacement_for_cheque_id' => fin_api_int($c['replacement_for_cheque_id'] ?? null),
            'payment_id' => fin_api_int($c['payment_id'] ?? null),
            'billing_item_id' => fin_api_int($c['billing_item_id'] ?? null),
            'updated_at' => fin_api_str($c['updated_at'] ?? null),
        ];
    }

    $payments = [];
    foreach ($payRows as $p) {
        $lid = (int)$p['lease_id'];
        $pid = (int)$p['id'];
        // re_payments.cheque_id usually points at re_post_dated_cheques, but some rows point at an
        // old re_lease_cheques id. Trust the cheque that names this payment, then a cheque of this lease.
        $raw = fin_api_int($p['cheque_id'] ?? null);
        $chequeId = $chequeByPayment[$pid] ?? (($raw !== null && isset($chequeIdsByLease[$lid][$raw])) ? $raw : null);
        $payments[$lid][] = [
            'id' => $pid,
            'receipt_number' => fin_api_str($p['receipt_number']),
            'payment_date' => fin_api_date($p['payment_date']),
            'amount' => fin_api_money0($p['amount']),
            'payment_method' => fin_api_str($p['payment_method']),
            'cheque_id' => $chequeId,
            'reference_number' => fin_api_str($p['reference_number']),
            'bank_account' => $bankRef($p['bank_account_id'] ?? null),
            'allocations' => $allocs[$pid] ?? [],
            // additions beyond the design
            'status' => fin_api_str($p['receipt_status'] ?? null) ?? 'cleared',
            'cheque_id_raw' => $raw,
            'cleared_date' => fin_api_date($p['cleared_date'] ?? null),
            'receipt_account_type' => fin_api_str($p['receipt_account_type'] ?? null),
            'receipt_account_id' => fin_api_int($p['receipt_account_id'] ?? null),
            'installment_id' => fin_api_int($p['installment_id'] ?? null),
            'invoice_id' => fin_api_int($p['invoice_id'] ?? null),
            'tax_amount' => fin_api_money($p['tax_amount'] ?? null),
            'created_at' => fin_api_str($p['created_at'] ?? null),
        ];
    }

    $out = [];
    foreach ($rows as $r) {
        $lid = (int)$r['id'];
        $out[] = [
            'id' => $lid,
            'lease_number' => fin_api_str($r['lease_number']),
            'status' => fin_api_str($r['status']),
            'start_date' => fin_api_date($r['start_date']),
            'end_date' => fin_api_date($r['end_date']),
            'contract_amount' => fin_api_money0($r['contract_amount'] ?? null),
            'annual_rent' => fin_api_money0($r['annual_rent'] ?? null),
            'security_deposit' => fin_api_money0($r['security_deposit'] ?? null),
            'is_renewal_lease' => (int)($r['is_renewal_lease'] ?? 0),
            'vat_applicable_on_rent' => (int)($r['vat_applicable_on_rent'] ?? 0),
            'lease_vat_rate' => fin_api_money($r['lease_vat_rate'] ?? null),
            'termination_date' => fin_api_date($r['termination_date'] ?? null),
            'parent_lease_id' => fin_api_int($r['parent_lease_id'] ?? null),
            'updated_at' => fin_api_str($r['updated_at'] ?? null),
            'fees' => [
                'ejari' => fin_api_money0($r['ejari_fees'] ?? null),
                'admin' => fin_api_money0($r['admin_fees'] ?? null),
                'commission' => fin_api_money0($r['commission_fees'] ?? null),
                'chiller' => fin_api_money0($r['chiller_fees'] ?? null),
                'amc' => fin_api_money0($r['amc_amount'] ?? null),
            ],
            'tenant' => $r['t_id'] ? [
                'id' => (int)$r['t_id'],
                'name' => fin_api_tenant_name($r),
                'email' => fin_api_str($r['t_email']),
                'phone' => fin_api_str($r['t_phone']),
            ] : null,
            'unit' => $r['u_id'] ? ['id' => (int)$r['u_id'], 'unit_number' => fin_api_str($r['u_number'])] : null,
            'building' => $r['b_id'] ? ['id' => (int)$r['b_id'], 'name' => fin_api_str($r['b_name'])] : null,
            'installments' => $installments[$lid] ?? [],
            'cheques' => $cheques[$lid] ?? [],
            'payments' => $payments[$lid] ?? [],
            // additions beyond the design
            'monthly_rent' => fin_api_money($r['monthly_rent'] ?? null),
            'number_of_installments' => fin_api_int($r['number_of_installments'] ?? null),
            'payment_method' => fin_api_str($r['payment_method'] ?? null),
            'move_out_date' => fin_api_date($r['move_out_date'] ?? null),
            'is_multi_unit' => (int)($r['is_multi_unit'] ?? 0),
            'units' => $units[$lid] ?? [],
            'created_at' => fin_api_str($r['created_at'] ?? null),
        ];
    }

    jarvis_api_send(['ok' => true, 'total' => count($ids), 'offset' => $offset, 'limit' => $limit, 'ids' => $ids, 'leases' => $out]);
}

if ($action === 'bills') {
    [$company, $from, $offset, $limit] = fin_api_params(true);
    $where = "v.company_id = ? AND v.invoice_date >= ? AND v.status <> 'draft'";
    $ids = fin_api_ids($conn, "SELECT v.id FROM re_vendor_invoices v WHERE $where ORDER BY v.id", [$company, $from]);
    $st = $conn->prepare("SELECT v.* FROM re_vendor_invoices v WHERE $where ORDER BY v.id LIMIT $limit OFFSET $offset");
    $st->execute([$company, $from]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $in = fin_api_in(array_map(static fn($r) => (int)$r['id'], $rows));

    $items = [];
    $st = $conn->prepare("SELECT * FROM re_vendor_invoice_items WHERE company_id = ? AND invoice_id IN ($in) ORDER BY id");
    $st->execute([$company]);
    $itemRows = $st->fetchAll(PDO::FETCH_ASSOC);
    $accounts = fin_api_accounts($conn, $company, array_map(static fn($i) => (int)($i['expense_account_id'] ?? 0), $itemRows));
    foreach ($itemRows as $i) {
        $aid = (int)($i['expense_account_id'] ?? 0);
        $items[(int)$i['invoice_id']][] = [
            'id' => (int)$i['id'],
            'expense_account' => $aid ? ($accounts[$aid] ?? ['id' => $aid, 'code' => null, 'name' => null]) : null,
            'building_id' => fin_api_int($i['building_id'] ?? null),
            'unit_id' => fin_api_int($i['unit_id'] ?? null),
            'lease_id' => fin_api_int($i['lease_id'] ?? null),
            'service_name' => fin_api_str($i['service_name'] ?? null),
            'description' => fin_api_str(trim((string)($i['line_description'] ?? '')) !== '' ? $i['line_description'] : ($i['description'] ?? null)),
            'quantity' => fin_api_str($i['quantity'] ?? null),
            'unit_price' => fin_api_money($i['unit_price'] ?? null),
            'subtotal' => fin_api_money($i['subtotal'] ?? null),
            'vat_treatment' => fin_api_str($i['vat_treatment'] ?? null),
            'vat_rate' => fin_api_str($i['vat_rate'] ?? null),
            'vat_amount' => fin_api_money0($i['vat_amount'] ?? null),
            'line_total' => fin_api_money($i['line_total'] ?? ($i['total_price'] ?? null)),
        ];
    }

    $files = [];
    if (fin_api_has_table($conn, 're_vendor_bill_attachments')) {
        $st = $conn->prepare("SELECT id, vendor_invoice_id, file_name, file_path, mime_type, file_size FROM re_vendor_bill_attachments
            WHERE company_id = ? AND vendor_invoice_id IN ($in) ORDER BY id");
        $st->execute([$company]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $files[(int)$f['vendor_invoice_id']][] = fin_api_file_entry('vendor_bill:' . (int)$f['id'], $f['file_name'], $f['file_path'], $f['mime_type'], $f['file_size']);
        }
    }

    $vendors = fin_api_vendors($conn, $company, array_map(static fn($r) => (int)$r['vendor_id'], $rows));
    $out = [];
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        $billFiles = $files[$id] ?? [];
        if (trim((string)($r['document_path'] ?? '')) !== '') {
            $billFiles[] = fin_api_file_entry('vendor_bill_doc:' . $id, null, $r['document_path']);
        }
        $vid = (int)$r['vendor_id'];
        $out[] = [
            'id' => $id,
            'invoice_number' => fin_api_str($r['invoice_number']),
            'invoice_date' => fin_api_date($r['invoice_date']),
            'due_date' => fin_api_date($r['due_date'] ?? null),
            'status' => fin_api_str($r['status']),
            'posting_status' => fin_api_str($r['posting_status'] ?? null),
            'vat_treatment' => fin_api_str($r['vat_treatment'] ?? null),
            'subtotal' => fin_api_money0($r['subtotal'] ?? null),
            'tax_amount' => fin_api_money0($r['tax_amount'] ?? null),
            'discount_amount' => fin_api_money0($r['discount_amount'] ?? null),
            'total_amount' => fin_api_money0($r['total_amount'] ?? null),
            'paid_amount' => fin_api_money0($r['paid_amount'] ?? null),
            'balance_due' => fin_api_money0($r['balance_due'] ?? null),
            'currency' => fin_api_str($r['currency'] ?? null),
            'order_number' => fin_api_str($r['order_number'] ?? null),
            'notes' => fin_api_str($r['notes'] ?? null),
            'journal_id' => fin_api_int($r['journal_id'] ?? null),
            'updated_at' => fin_api_str($r['updated_at'] ?? null),
            'vendor' => $vid ? ($vendors[$vid] ?? ['id' => $vid, 'name' => null, 'trn' => null]) : null,
            'items' => $items[$id] ?? [],
            'files' => $billFiles,
        ];
    }
    jarvis_api_send(['ok' => true, 'total' => count($ids), 'offset' => $offset, 'limit' => $limit, 'ids' => $ids, 'bills' => $out]);
}

if ($action === 'vendor_payments') {
    [$company, $from, $offset, $limit] = fin_api_params(true);
    $where = "p.company_id = ? AND p.payment_date >= ? AND p.status IN ('posted', 'void')";
    $ids = fin_api_ids($conn, "SELECT p.id FROM re_vendor_payments p WHERE $where ORDER BY p.id", [$company, $from]);
    $st = $conn->prepare("SELECT p.* FROM re_vendor_payments p WHERE $where ORDER BY p.id LIMIT $limit OFFSET $offset");
    $st->execute([$company, $from]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $in = fin_api_in(array_map(static fn($r) => (int)$r['id'], $rows));

    $allocs = [];
    $st = $conn->prepare("SELECT a.vendor_payment_id, a.vendor_invoice_id, a.amount_allocated, v.invoice_number
        FROM re_vendor_payment_allocations a
        LEFT JOIN re_vendor_invoices v ON v.id = a.vendor_invoice_id AND v.company_id = a.company_id
        WHERE a.company_id = ? AND a.vendor_payment_id IN ($in) ORDER BY a.id");
    $st->execute([$company]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $allocs[(int)$a['vendor_payment_id']][] = [
            'bill_id' => fin_api_int($a['vendor_invoice_id']),
            'invoice_number' => fin_api_str($a['invoice_number']),
            'amount' => fin_api_money0($a['amount_allocated']),
        ];
    }

    $files = [];
    $journalIn = fin_api_in(array_filter(array_map(static fn($r) => (int)($r['journal_id'] ?? 0), $rows)));
    if (fin_api_has_table($conn, 're_journal_attachments')) {
        $st = $conn->prepare("SELECT id, journal_id, file_name, file_path, mime_type, file_size FROM re_journal_attachments
            WHERE company_id = ? AND journal_id IN ($journalIn) ORDER BY id");
        $st->execute([$company]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $files[(int)$f['journal_id']][] = fin_api_file_entry('journal:' . (int)$f['id'], $f['file_name'], $f['file_path'], $f['mime_type'], $f['file_size']);
        }
    }

    $banks = fin_api_banks($conn, $company, array_map(static fn($r) => (int)($r['bank_account_id'] ?? 0), $rows));
    $accounts = fin_api_accounts($conn, $company, array_map(static fn($r) => (int)($r['gl_account_id'] ?? 0), $rows));
    $vendors = fin_api_vendors($conn, $company, array_map(static fn($r) => (int)$r['vendor_id'], $rows));
    $out = [];
    foreach ($rows as $r) {
        $bid = (int)($r['bank_account_id'] ?? 0);
        $gid = (int)($r['gl_account_id'] ?? 0);
        $vid = (int)$r['vendor_id'];
        $out[] = [
            'id' => (int)$r['id'],
            'payment_date' => fin_api_date($r['payment_date']),
            'amount' => fin_api_money0($r['amount']),
            'advance_amount' => fin_api_money0($r['advance_amount'] ?? null),
            'payment_method' => fin_api_str($r['payment_method']),
            'reference_number' => fin_api_str($r['reference_number'] ?? null),
            'notes' => fin_api_str($r['notes'] ?? null),
            'status' => fin_api_str($r['status']),
            'journal_id' => fin_api_int($r['journal_id'] ?? null),
            'updated_at' => fin_api_str($r['updated_at'] ?? null),
            'vendor' => $vid ? ($vendors[$vid] ?? ['id' => $vid, 'name' => null, 'trn' => null]) : null,
            'bank_account' => $bid ? ($banks[$bid] ?? ['id' => $bid, 'account_number' => null, 'name' => null, 'gl_account_id' => null]) : null,
            'gl_account' => $gid ? ($accounts[$gid] ?? ['id' => $gid, 'code' => null, 'name' => null]) : null,
            'allocations' => $allocs[(int)$r['id']] ?? [],
            'files' => !empty($r['journal_id']) ? ($files[(int)$r['journal_id']] ?? []) : [],
        ];
    }
    jarvis_api_send(['ok' => true, 'total' => count($ids), 'offset' => $offset, 'limit' => $limit, 'ids' => $ids, 'vendor_payments' => $out]);
}

if ($action === 'expenses') {
    [$company, $from, $offset, $limit] = fin_api_params(true);
    $where = "h.company_id = ? AND h.expense_date >= ? AND h.status IN ('posted', 'cancelled')";
    $ids = fin_api_ids($conn, "SELECT h.id FROM erp_expense_headers h WHERE $where ORDER BY h.id", [$company, $from]);
    $st = $conn->prepare("SELECT h.* FROM erp_expense_headers h WHERE $where ORDER BY h.id LIMIT $limit OFFSET $offset");
    $st->execute([$company, $from]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $in = fin_api_in(array_map(static fn($r) => (int)$r['id'], $rows));

    // erp_expense_lines / erp_expense_attachments carry no company_id: they are reached only
    // through the company-scoped headers above.
    $st = $conn->prepare("SELECT * FROM erp_expense_lines WHERE expense_id IN ($in) ORDER BY expense_id, line_no, id");
    $st->execute();
    $lineRows = $st->fetchAll(PDO::FETCH_ASSOC);

    $files = [];
    if (fin_api_has_table($conn, 'erp_expense_attachments')) {
        $st = $conn->prepare("SELECT id, expense_id, file_name, file_path, mime_type, file_size FROM erp_expense_attachments
            WHERE expense_id IN ($in) ORDER BY id");
        $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $files[(int)$f['expense_id']][] = fin_api_file_entry('expense:' . (int)$f['id'], $f['file_name'], $f['file_path'], $f['mime_type'], $f['file_size']);
        }
    }

    $accounts = fin_api_accounts($conn, $company, array_merge(
        array_map(static fn($l) => (int)($l['account_id'] ?? 0), $lineRows),
        array_map(static fn($r) => (int)($r['pay_account_id'] ?? 0), $rows)
    ));
    $acct = static fn(int $id) => $id ? ($accounts[$id] ?? ['id' => $id, 'code' => null, 'name' => null]) : null;
    $vendors = fin_api_vendors($conn, $company, array_map(static fn($r) => (int)($r['vendor_id'] ?? 0), $rows));

    $lines = [];
    foreach ($lineRows as $l) {
        $lines[(int)$l['expense_id']][] = [
            'id' => (int)$l['id'],
            'line_no' => fin_api_int($l['line_no'] ?? null),
            'account' => $acct((int)($l['account_id'] ?? 0)),
            'building_id' => fin_api_int($l['building_id'] ?? null),
            'description' => fin_api_str($l['description'] ?? null),
            'qty' => fin_api_str($l['qty'] ?? null),
            'unit_cost' => fin_api_str($l['unit_cost'] ?? null),
            'vat_rate' => fin_api_str($l['vat_rate'] ?? null),
            'subtotal' => fin_api_money0($l['line_subtotal'] ?? null),
            'vat_amount' => fin_api_money0($l['line_vat'] ?? null),
            'line_total' => fin_api_money0($l['line_total'] ?? null),
        ];
    }

    $out = [];
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        $vid = (int)($r['vendor_id'] ?? 0);
        $out[] = [
            'id' => $id,
            'expense_number' => fin_api_str($r['expense_number']),
            'expense_date' => fin_api_date($r['expense_date']),
            'source_module' => fin_api_str($r['source_module'] ?? null),
            'status' => fin_api_str($r['status']),
            'paid_via' => fin_api_str($r['paid_via'] ?? null),
            'pay_account' => $acct((int)($r['pay_account_id'] ?? 0)),
            'reference_no' => fin_api_str($r['reference_no'] ?? null),
            'currency' => fin_api_str($r['currency'] ?? null),
            'vat_mode' => fin_api_str($r['vat_mode'] ?? null),
            'subtotal' => fin_api_money0($r['subtotal'] ?? null),
            'vat_amount' => fin_api_money0($r['vat_amount'] ?? null),
            'total' => fin_api_money0($r['total'] ?? null),
            'notes' => fin_api_str($r['notes'] ?? null),
            'legacy_archive' => (int)($r['legacy_archive'] ?? 0),
            'journal_id' => fin_api_int($r['journal_id'] ?? null),
            'project_id' => fin_api_int($r['project_id'] ?? null),
            'co_supplier_id' => fin_api_int($r['co_supplier_id'] ?? null),
            'updated_at' => fin_api_str($r['updated_at'] ?? null),
            'vendor' => $vid ? ($vendors[$vid] ?? ['id' => $vid, 'name' => null, 'trn' => null]) : null,
            'lines' => $lines[$id] ?? [],
            'files' => $files[$id] ?? [],
        ];
    }
    jarvis_api_send(['ok' => true, 'total' => count($ids), 'offset' => $offset, 'limit' => $limit, 'ids' => $ids, 'expenses' => $out]);
}

// ------------------------------------------------------------------------------------------
// Finance module vouchers (fin_vouchers + fin_ledger_entries), on the 7-digit finance chart (fin_coa_accounts).
// Read only. Each voucher says where it came from, so Ledgerly can skip what Parts 1-4 already book:
//   link        lease (Lease Posting), pdc (a lease cheque into PDC), auto (fin_auto_entries: asset / allocation),
//               supplier_invoice (fin_supplier_invoices), supplier_payment (fin_supplier_payments),
//               transfer (an advance moved onto an invoice), or null (typed in by finance)
//   operational the operational record that is the same thing: a re_vendor_invoices bill (same supplier and
//               invoice number) or a re_vendor_payments payment (same supplier, date and amount), else null
//   ?module=finance&action=vouchers&company=N&from=YYYY-MM-DD[&to=YYYY-MM-DD]&offset=0&limit=100
if ($action === 'vouchers') {
    [$company, $from, $offset, $limit] = fin_api_params(true);
    if (!fin_api_has_table($conn, 'fin_vouchers') || !fin_api_has_table($conn, 'fin_ledger_entries')) {
        jarvis_api_send(['ok' => true, 'total' => 0, 'offset' => $offset, 'limit' => $limit, 'ids' => [], 'vouchers' => []]);
    }
    $to = (string)($_GET['to'] ?? '9999-12-31');
    $d = DateTime::createFromFormat('!Y-m-d', $to);
    if (!$d || $d->format('Y-m-d') !== $to) {
        jarvis_api_error('bad_request', 'to must be YYYY-MM-DD.', 400);
    }
    $where = "v.company_id = ? AND v.voucher_date >= ? AND v.voucher_date <= ?";
    $ids = fin_api_ids($conn, "SELECT v.id FROM fin_vouchers v WHERE $where ORDER BY v.voucher_date, v.id", [$company, $from, $to]);
    $st = $conn->prepare("SELECT v.* FROM fin_vouchers v WHERE $where ORDER BY v.voucher_date, v.id LIMIT $limit OFFSET $offset");
    $st->execute([$company, $from, $to]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $idList = array_map(static fn($r) => (int)$r['id'], $rows);
    $in = fin_api_in($idList);

    // Lines on the finance chart, with the tenant or supplier a line belongs to.
    $hasPartner = fin_api_has_column($conn, 'fin_ledger_entries', 'partner_type');
    $partnerSql = '';
    if ($hasPartner && is_file(fin_api_root() . '/includes/fin_partner_helper.php')) {
        require_once fin_api_root() . '/includes/fin_partner_helper.php';
        if (function_exists('fin_partner_own_ready')) {
            fin_partner_own_ready($conn);
        }
        $partnerSql = ', e.partner_type, e.partner_id, ' . fin_partner_name_sql('e') . ' AS partner_name';
    }
    $lines = [];
    $st = $conn->prepare("SELECT e.voucher_id, e.line_no, e.description, e.debit, e.credit, a.id AS account_id, a.code, a.name$partnerSql
        FROM fin_ledger_entries e JOIN fin_coa_accounts a ON a.id = e.account_id AND a.company_id = e.company_id
        WHERE e.company_id = ? AND e.voucher_id IN ($in) ORDER BY e.voucher_id, e.line_no, e.id");
    $st->execute([$company]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $lines[(int)$l['voucher_id']][] = [
            'line_no' => (int)$l['line_no'],
            'account' => ['id' => (int)$l['account_id'], 'code' => (string)$l['code'], 'name' => (string)$l['name']],
            'description' => fin_api_str($l['description']),
            'debit' => fin_api_money0($l['debit']),
            'credit' => fin_api_money0($l['credit']),
            'partner' => !empty($l['partner_type']) ? ['type' => (string)$l['partner_type'], 'id' => (int)$l['partner_id'], 'name' => fin_api_str($l['partner_name'] ?? null)] : null,
        ];
    }

    // Where each voucher came from.
    $one = static function (string $sql, array $params) use ($conn): array {
        $st = $conn->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    };
    $pdc = $auto = $si = $sp = $transfer = [];
    if (fin_api_has_table($conn, 'fin_pdc_entries')) {
        foreach ($one("SELECT voucher_id, cheque_id, lease_id FROM fin_pdc_entries WHERE company_id = ? AND voucher_id IN ($in)", [$company]) as $r) {
            $pdc[(int)$r['voucher_id']] = ['kind' => 'pdc', 'cheque_id' => (int)$r['cheque_id'], 'lease_id' => fin_api_int($r['lease_id'])];
        }
    }
    if (fin_api_has_table($conn, 'fin_auto_entries')) {
        foreach ($one("SELECT voucher_id, source_type, source_id, period FROM fin_auto_entries WHERE company_id = ? AND voucher_id IN ($in)", [$company]) as $r) {
            $auto[(int)$r['voucher_id']] = ['kind' => 'auto', 'source_type' => (string)$r['source_type'], 'source_id' => (int)$r['source_id'], 'period' => fin_api_date($r['period'])];
        }
    }
    if (fin_api_has_table($conn, 'fin_supplier_invoices')) {
        foreach ($one("SELECT s.voucher_id, s.vendor_id, s.invoice_no, s.total_amount, TRIM(rv.vendor_name) AS vendor_name FROM fin_supplier_invoices s
                LEFT JOIN re_vendors rv ON rv.id = s.vendor_id AND rv.company_id = s.company_id WHERE s.company_id = ? AND s.voucher_id IN ($in)", [$company]) as $r) {
            $si[(int)$r['voucher_id']] = ['kind' => 'supplier_invoice', 'vendor_id' => (int)$r['vendor_id'], 'vendor' => fin_api_str($r['vendor_name']), 'invoice_no' => (string)$r['invoice_no']];
        }
    }
    if (fin_api_has_table($conn, 'fin_supplier_payments')) {
        foreach ($one("SELECT s.voucher_id, s.vendor_id, s.mode, s.amount, TRIM(rv.vendor_name) AS vendor_name FROM fin_supplier_payments s
                LEFT JOIN re_vendors rv ON rv.id = s.vendor_id AND rv.company_id = s.company_id WHERE s.company_id = ? AND s.voucher_id IN ($in)", [$company]) as $r) {
            $sp[(int)$r['voucher_id']] = ['kind' => 'supplier_payment', 'vendor_id' => (int)$r['vendor_id'], 'vendor' => fin_api_str($r['vendor_name']), 'mode' => (string)$r['mode']];
        }
    }
    if (fin_api_has_table($conn, 'fin_payment_allocations')) {
        foreach ($one("SELECT DISTINCT transfer_voucher_id FROM fin_payment_allocations WHERE company_id = ? AND transfer_voucher_id IN ($in)", [$company]) as $r) {
            $transfer[(int)$r['transfer_voucher_id']] = ['kind' => 'transfer'];
        }
    }

    $out = [];
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        $link = !empty($r['lease_id']) ? ['kind' => 'lease', 'lease_id' => (int)$r['lease_id']]
            : ($pdc[$id] ?? $auto[$id] ?? $si[$id] ?? $sp[$id] ?? $transfer[$id] ?? null);
        // The same bill or payment in the operational tables (Parts 3 and 4 book those).
        $operational = null;
        if (($link['kind'] ?? '') === 'supplier_invoice' && fin_api_has_table($conn, 're_vendor_invoices')) {
            $m = $one("SELECT id, invoice_number FROM re_vendor_invoices WHERE company_id = ? AND vendor_id = ? AND TRIM(invoice_number) = TRIM(?) AND status <> 'draft' LIMIT 1",
                [$company, $link['vendor_id'], $link['invoice_no']]);
            if ($m) {
                $operational = ['kind' => 'vendor_invoice', 'id' => (int)$m[0]['id'], 'number' => fin_api_str($m[0]['invoice_number'])];
            }
        }
        if (($link['kind'] ?? '') === 'supplier_payment' && fin_api_has_table($conn, 're_vendor_payments')) {
            $m = $one("SELECT id, reference_number FROM re_vendor_payments WHERE company_id = ? AND vendor_id = ? AND payment_date = ? AND ABS(amount - ?) < 0.005 AND status <> 'void' LIMIT 1",
                [$company, $link['vendor_id'], $r['voucher_date'], $r['amount']]);
            if ($m) {
                $operational = ['kind' => 'vendor_payment', 'id' => (int)$m[0]['id'], 'number' => fin_api_str($m[0]['reference_number'])];
            }
        }
        $out[] = [
            'id' => $id,
            'type' => (string)$r['type'],
            'voucher_no' => (string)$r['voucher_no'],
            'voucher_date' => fin_api_date($r['voucher_date']),
            'party' => fin_api_str($r['party']),
            'reference' => fin_api_str($r['reference']),
            'narration' => fin_api_str($r['narration']),
            'amount' => fin_api_money0($r['amount']),
            'status' => (string)$r['status'],
            'created_at' => fin_api_str($r['created_at'] ?? null),
            'voided_at' => fin_api_str($r['voided_at'] ?? null),
            'link' => $link,
            'operational' => $operational,
            'lines' => $lines[$id] ?? [],
        ];
    }
    jarvis_api_send(['ok' => true, 'total' => count($ids), 'offset' => $offset, 'limit' => $limit, 'ids' => $ids, 'vouchers' => $out]);
}

// Construction module suppliers (co_suppliers), active or not, oldest first. A supplier that is also a
// subcontractor (co_contractors.supplier_id) says so in `subcontractor`.
if ($action === 'suppliers') {
    [$company, , $offset, $limit] = fin_api_params(false);
    if (!fin_api_has_table($conn, 'co_suppliers')) {
        jarvis_api_send(['ok' => true, 'total' => 0, 'offset' => $offset, 'limit' => $limit, 'ids' => [], 'suppliers' => []]);
    }
    $ids = fin_api_ids($conn, "SELECT id FROM co_suppliers WHERE company_id = ? ORDER BY id", [$company]);
    $st = $conn->prepare("SELECT * FROM co_suppliers WHERE company_id = ? ORDER BY id LIMIT $limit OFFSET $offset");
    $st->execute([$company]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $subs = [];
    if ($rows && fin_api_has_table($conn, 'co_contractors')) {
        $sid = array_map(static fn($r) => (int)$r['id'], $rows);
        $st = $conn->prepare("SELECT id, supplier_id, contractor_name FROM co_contractors WHERE company_id = ? AND supplier_id IN (" . fin_api_in($sid) . ")");
        $st->execute([$company]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $subs[(int)$c['supplier_id']] = ['id' => (int)$c['id'], 'name' => fin_api_str($c['contractor_name'])];
        }
    }
    $out = array_map(static fn($r) => [
        'id' => (int)$r['id'],
        'name' => trim((string)$r['supplier_name']),
        'contact_person' => fin_api_str($r['contact_person']),
        'email' => fin_api_str($r['email']),
        'phone' => fin_api_str($r['phone']),
        'address' => fin_api_str($r['address']),
        'vat_number' => fin_api_str($r['vat_number'] ?? null),
        'tax_number' => fin_api_str($r['tax_number']),
        'bank_name' => fin_api_str($r['bank_name']),
        'account_number' => fin_api_str($r['account_number']),
        'iban' => fin_api_str($r['iban']),
        'is_active' => (int)$r['is_active'],
        'subcontractor' => $subs[(int)$r['id']] ?? null,
    ], $rows);
    jarvis_api_send(['ok' => true, 'total' => count($ids), 'offset' => $offset, 'limit' => $limit, 'ids' => $ids, 'suppliers' => $out]);
}

if ($action === 'file') {
    $ref = (string)($_GET['ref'] ?? '');
    if (!preg_match('/^(cheque_photo|vendor_bill|vendor_bill_doc|expense|journal):([1-9][0-9]{0,18})$/', $ref, $m)) {
        jarvis_api_error('bad_request', 'ref must be <kind>:<id> with kind cheque_photo, vendor_bill, vendor_bill_doc, expense or journal.', 400);
    }
    [, $kind, $id] = $m;
    $id = (int)$id;
    $company = (int)($_GET['company'] ?? 0);
    $scope = $company > 0 ? ' AND %s.company_id = ' . $company : '';
    $name = null;
    $mime = null;
    $path = null;

    if ($kind === 'cheque_photo') {
        $st = $conn->prepare("SELECT c.lease_id, c.installment_id, c.cheque_number, c.company_id FROM re_post_dated_cheques c WHERE c.id = ?" . sprintf($scope, 'c'));
        $st->execute([$id]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if ($c) {
            $q = null;
            if (!empty($c['installment_id'])) {
                $q = $conn->prepare("SELECT cheque_photo_path FROM re_lease_cheques WHERE company_id = ? AND installment_id = ?
                    AND cheque_photo_path IS NOT NULL AND cheque_photo_path <> '' ORDER BY id DESC LIMIT 1");
                $q->execute([(int)$c['company_id'], (int)$c['installment_id']]);
                $path = $q->fetchColumn() ?: null;
            }
            if ($path === null && trim((string)$c['cheque_number']) !== '') {
                $q = $conn->prepare("SELECT cheque_photo_path FROM re_lease_cheques WHERE company_id = ? AND lease_id = ? AND TRIM(cheque_number) = ?
                    AND cheque_photo_path IS NOT NULL AND cheque_photo_path <> '' ORDER BY id DESC LIMIT 1");
                $q->execute([(int)$c['company_id'], (int)$c['lease_id'], trim((string)$c['cheque_number'])]);
                $path = $q->fetchColumn() ?: null;
            }
        }
    } elseif ($kind === 'vendor_bill_doc') {
        $st = $conn->prepare("SELECT v.document_path FROM re_vendor_invoices v WHERE v.id = ?" . sprintf($scope, 'v'));
        $st->execute([$id]);
        $path = $st->fetchColumn() ?: null;
    } else {
        $sql = [
            'vendor_bill' => "SELECT a.file_name, a.file_path, a.mime_type FROM re_vendor_bill_attachments a WHERE a.id = ?" . sprintf($scope, 'a'),
            'journal' => "SELECT a.file_name, a.file_path, a.mime_type FROM re_journal_attachments a WHERE a.id = ?" . sprintf($scope, 'a'),
            'expense' => "SELECT a.file_name, a.file_path, a.mime_type FROM erp_expense_attachments a
                JOIN erp_expense_headers h ON h.id = a.expense_id WHERE a.id = ?" . sprintf($scope, 'h'),
        ][$kind];
        $st = $conn->prepare($sql);
        $st->execute([$id]);
        if ($f = $st->fetch(PDO::FETCH_ASSOC)) {
            $path = $f['file_path'];
            $name = $f['file_name'];
            $mime = $f['mime_type'];
        }
    }

    $real = $path !== null ? fin_api_resolve_upload((string)$path) : null;
    if ($real === null) {
        jarvis_api_error('not_found', 'No such file.', 404);
    }
    if ($name === null || trim((string)$name) === '') {
        $name = basename($real);
    }
    if ($mime === null || trim((string)$mime) === '') {
        $mime = function_exists('mime_content_type') ? (mime_content_type($real) ?: null) : null;
    }
    if ($mime === null || !preg_match('#^[\w.+-]+/[\w.+-]+$#', (string)$mime)) {
        $mime = 'application/octet-stream';
    }
    $safeName = preg_replace('/[^\x20-\x7E]|["\\\\]/', '_', (string)$name);

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($real));
    header('X-File-Name: ' . $safeName);
    header('Content-Disposition: attachment; filename="' . $safeName . '"; filename*=UTF-8\'\'' . rawurlencode((string)$name));
    header('X-Content-Type-Options: nosniff');
    http_response_code(200);
    readfile($real);
    exit;
}

jarvis_api_error('not_found', 'Unknown Finance action.', 404);
