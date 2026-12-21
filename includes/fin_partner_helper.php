<?php
/**
 * Finance > Partners: the tenants and suppliers a ledger line can belong to.
 *
 * All tenants post to one account (Sundry Debtors) and suppliers to another, so
 * the account alone cannot say who owes what. A line therefore carries its
 * partner (fin_ledger_entries.partner_type and partner_id), and the lines of one
 * partner add up to that partner's balance.
 *
 * A partner is written as "type:id" ("tenant:12") wherever it is passed around.
 * Balances are debit-positive: Dr is owed to the company, Cr is owed by it.
 */

/** Partner type => where it is kept, what it counts as and the SQL of its name (row alias p). */
const FIN_PARTNER_SOURCES = [
    'tenant'      => ['kind' => 'tenant', 'table' => 're_tenants',
                      'name' => "COALESCE(NULLIF(TRIM(IF(p.tenant_type = 'company', p.company_name, '')), ''), NULLIF(TRIM(CONCAT_WS(' ', p.first_name, p.last_name)), ''), NULLIF(TRIM(p.company_name), ''), CONCAT('Tenant #', p.id))"],
    're_vendor'   => ['kind' => 'supplier', 'table' => 're_vendors', 'name' => 'TRIM(p.vendor_name)'],
    'co_supplier' => ['kind' => 'supplier', 'table' => 'co_suppliers', 'name' => 'TRIM(p.supplier_name)'],
    'vendor'      => ['kind' => 'supplier', 'table' => 'vendors', 'name' => 'TRIM(p.name)'],
    // Partners added on Finance > Partner Ledger. They live only in Finance and
    // never show in the Real Estate or Construction lists.
    'fin_customer' => ['kind' => 'customer', 'table' => 'fin_partner_list', 'name' => 'TRIM(p.name)', 'where' => "p.kind = 'customer'", 'own' => true],
    'fin_supplier' => ['kind' => 'supplier', 'table' => 'fin_partner_list', 'name' => 'TRIM(p.name)', 'where' => "p.kind = 'supplier'", 'own' => true],
];

const FIN_PARTNER_KINDS = ['tenant' => 'Tenants', 'customer' => 'Customers', 'supplier' => 'Suppliers'];
/** One partner's kind, as a label. */
const FIN_PARTNER_KIND_ONE = ['tenant' => 'Tenant', 'customer' => 'Customer', 'supplier' => 'Supplier'];

/**
 * Makes sure Finance's own partner list exists. Until it is checked in this
 * request, its partners are left out of every lookup (so a page that never
 * checks it still works before the table exists).
 */
function fin_partner_own_ready(PDO $conn): bool
{
    if (isset($GLOBALS['fin_partner_own_ok'])) {
        return $GLOBALS['fin_partner_own_ok'];
    }
    try {
        // Look first: creating a table ends any open transaction, even when it exists.
        $chk = $conn->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fin_partner_list'");
        $chk->execute();
        if ((int)$chk->fetchColumn() === 1) {
            return $GLOBALS['fin_partner_own_ok'] = true;
        }
        $conn->exec("CREATE TABLE IF NOT EXISTS `fin_partner_list` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `company_id` int(11) NOT NULL,
            `kind` enum('customer','supplier') NOT NULL,
            `name` varchar(150) NOT NULL,
            `created_by` int(11) DEFAULT NULL,
            `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (`id`),
            KEY `idx_fin_pl_company` (`company_id`,`kind`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $GLOBALS['fin_partner_own_ok'] = true;
    } catch (PDOException $e) {
        $GLOBALS['fin_partner_own_ok'] = false;
    }
    return $GLOBALS['fin_partner_own_ok'];
}

/** The partner sources usable now: Finance's own list only once it is known to exist. */
function fin_partner_sources(): array
{
    $own = !empty($GLOBALS['fin_partner_own_ok']);
    return array_filter(FIN_PARTNER_SOURCES, static fn($src) => $own || empty($src['own']));
}

/**
 * Adds a customer or supplier to Finance's own list for the company and returns
 * its key ("fin_supplier:3"). Refuses an empty name, or one already on the list
 * of that kind.
 */
function fin_partner_create(PDO $conn, int $companyId, string $kind, string $name, int $userId): string
{
    $name = trim(preg_replace('/\s+/u', ' ', $name));
    if (!in_array($kind, ['customer', 'supplier'], true)) {
        throw new InvalidArgumentException('Choose Customer or Supplier.');
    }
    if ($name === '') {
        throw new InvalidArgumentException('Enter the partner name.');
    }
    if (mb_strlen($name) > 150) {
        throw new InvalidArgumentException('The name is too long (150 characters at most).');
    }
    if (!fin_partner_own_ready($conn)) {
        throw new RuntimeException('The partner list could not be set up.');
    }
    $dup = $conn->prepare('SELECT id FROM fin_partner_list WHERE company_id = ? AND kind = ? AND LOWER(TRIM(name)) = LOWER(?) LIMIT 1');
    $dup->execute([$companyId, $kind, $name]);
    if ($dup->fetchColumn()) {
        throw new InvalidArgumentException('A ' . strtolower(FIN_PARTNER_KIND_ONE[$kind]) . ' with this name already exists.');
    }
    $conn->prepare('INSERT INTO fin_partner_list (company_id, kind, name, created_by) VALUES (?, ?, ?, ?)')
        ->execute([$companyId, $kind, $name, $userId ?: null]);
    return 'fin_' . $kind . ':' . (int)$conn->lastInsertId();
}

function fin_partner_ready(PDO $conn): bool
{
    $chk = $conn->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fin_ledger_entries' AND COLUMN_NAME = 'partner_type'");
    $chk->execute();
    return (int)$chk->fetchColumn() === 1;
}

/** SQL giving the name of the partner on a ledger line whose alias is $e. */
function fin_partner_name_sql(string $e): string
{
    $sql = "CASE {$e}.partner_type";
    foreach (fin_partner_sources() as $type => $src) {
        $sql .= " WHEN '{$type}' THEN (SELECT {$src['name']} FROM {$src['table']} p WHERE p.id = {$e}.partner_id)";
    }
    return $sql . ' END';
}

/**
 * Link from a ledger line (partner_type, partner_id, partner_name) to its
 * partner's statement, as HTML; '' when the line has no partner. $badge shows
 * it as a small label after other text, otherwise as a plain link.
 */
function fin_partner_link(array $line, bool $badge = true): string
{
    $key = fin_partner_key($line['partner_type'] ?? null, $line['partner_id'] ?? 0);
    if ($key === '') {
        return '';
    }
    $name = htmlspecialchars((string)($line['partner_name'] ?? '') !== '' ? (string)$line['partner_name'] : $key, ENT_QUOTES, 'UTF-8');
    $class = $badge ? ' class="badge rounded-pill text-bg-light border text-decoration-none ms-2"' : '';
    return '<a href="fin_partner_ledger.php?partner=' . rawurlencode($key) . '"' . $class . '>' . $name . '</a>';
}

/** "tenant:12" from a line's two columns, or '' when the line has no partner. */
function fin_partner_key($type, $id): string
{
    return $type !== null && $type !== '' && (int)$id > 0 ? $type . ':' . (int)$id : '';
}

/** ['tenant', 12] from "tenant:12", or null when it is not a partner key. */
function fin_partner_parse(string $key): ?array
{
    [$type, $id] = array_pad(explode(':', $key, 2), 2, '');
    if (!isset(FIN_PARTNER_SOURCES[$type]) || !ctype_digit($id) || (int)$id === 0) {
        return null;
    }
    return [$type, (int)$id];
}

/**
 * The company's tenants and suppliers: key ("tenant:12") => ['key', 'kind'
 * (tenant or supplier), 'name'], tenants first, each kind by name.
 */
function fin_partners(PDO $conn, int $companyId): array
{
    $out = [];
    fin_partner_own_ready($conn);
    foreach (fin_partner_sources() as $type => $src) {
        $where = isset($src['where']) ? ' AND ' . $src['where'] : '';
        $stmt = $conn->prepare("SELECT p.id, {$src['name']} AS name FROM {$src['table']} p WHERE p.company_id = ?{$where}");
        $stmt->execute([$companyId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $key = $type . ':' . (int)$r['id'];
            $out[$key] = ['key' => $key, 'kind' => $src['kind'], 'name' => (string)$r['name']];
        }
    }
    $order = array_flip(array_keys(FIN_PARTNER_KINDS));
    uasort($out, static fn($a, $b) => [$order[$a['kind']], mb_strtolower($a['name'])] <=> [$order[$b['kind']], mb_strtolower($b['name'])]);
    return $out;
}

/**
 * What every partner with entries stands at on a date (that day included).
 * $kind narrows it to tenants or suppliers. Each row: key, kind, name, debit,
 * credit and balance; rows by kind, then name. 'totals' adds them up.
 */
function fin_partner_balances(PDO $conn, int $companyId, string $asAt, ?string $kind = null): array
{
    $stmt = $conn->prepare("
        SELECT partner_type, partner_id, SUM(debit) AS debit, SUM(credit) AS credit
          FROM fin_ledger_entries
         WHERE company_id = ? AND is_void = 0 AND partner_type IS NOT NULL AND entry_date <= ?
         GROUP BY partner_type, partner_id
    ");
    $stmt->execute([$companyId, $asAt]);
    $sums = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $sums[fin_partner_key($s['partner_type'], $s['partner_id'])] = $s;
    }

    $rows = [];
    $totals = ['debit' => 0.0, 'credit' => 0.0, 'balance' => 0.0];
    foreach (fin_partners($conn, $companyId) as $key => $p) {
        if (!isset($sums[$key]) || ($kind !== null && $p['kind'] !== $kind)) {
            continue;
        }
        $debit = round((float)$sums[$key]['debit'], 2);
        $credit = round((float)$sums[$key]['credit'], 2);
        $rows[] = $p + ['debit' => $debit, 'credit' => $credit, 'balance' => round($debit - $credit, 2)];
        $totals['debit'] = round($totals['debit'] + $debit, 2);
        $totals['credit'] = round($totals['credit'] + $credit, 2);
    }
    $totals['balance'] = round($totals['debit'] - $totals['credit'], 2);
    return ['rows' => $rows, 'totals' => $totals];
}

/**
 * Statement of one partner for a period (both dates included).
 * Returns null when the partner is not this company's, else ['partner' => key,
 * kind and name, 'opening', 'lines' (date, voucher, account, description, debit,
 * credit, running `balance`), 'debit', 'credit' and 'closing'].
 */
function fin_partner_ledger(PDO $conn, int $companyId, string $key, string $from, string $to): ?array
{
    $partner = fin_partners($conn, $companyId)[$key] ?? null;
    if (!$partner) {
        return null;
    }
    [$type, $id] = fin_partner_parse($key);

    $stmt = $conn->prepare("SELECT COALESCE(SUM(debit - credit), 0) FROM fin_ledger_entries WHERE company_id = ? AND partner_type = ? AND partner_id = ? AND is_void = 0 AND entry_date < ?");
    $stmt->execute([$companyId, $type, $id, $from]);
    $opening = round((float)$stmt->fetchColumn(), 2);

    $stmt = $conn->prepare("
        SELECT e.entry_date, e.description, e.debit, e.credit, e.account_id, a.code, a.name AS account_name,
               v.id AS voucher_id, v.voucher_no, v.type, v.reference
          FROM fin_ledger_entries e
          JOIN fin_vouchers v ON v.id = e.voucher_id
          JOIN fin_coa_accounts a ON a.id = e.account_id
         WHERE e.company_id = ? AND e.partner_type = ? AND e.partner_id = ? AND e.is_void = 0 AND e.entry_date BETWEEN ? AND ?
         ORDER BY e.entry_date, e.voucher_id, e.line_no, e.id
    ");
    $stmt->execute([$companyId, $type, $id, $from, $to]);
    $lines = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $balance = $opening;
    $debit = $credit = 0.0;
    foreach ($lines as $i => $l) {
        $balance = round($balance + (float)$l['debit'] - (float)$l['credit'], 2);
        $debit += (float)$l['debit'];
        $credit += (float)$l['credit'];
        $lines[$i]['balance'] = $balance;
    }

    return [
        'partner' => $partner,
        'opening' => $opening,
        'lines'   => $lines,
        'debit'   => round($debit, 2),
        'credit'  => round($credit, 2),
        'closing' => $balance,
    ];
}
