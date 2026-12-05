<?php
declare(strict_types=1);

/**
 * Jarvis API v1 > module=finance: the read-only door Ledgerly syncs through.
 *
 * Talks to a running local saifsys over HTTP (php -S 127.0.0.1:8001 -t . scripts/dev-router.php)
 * and compares what the door answers with the local database. Needs JARVIS_API_KEY and
 * LEDGERLY_API_KEY in includes/config.php.
 *
 * Writes nothing permanent: the file tests add two re_journal_attachments rows and one file
 * under uploads/journal_attachments/, and remove them again at the end.
 *
 *     php tests/finance_api_test.php [company_id=2] [base_url=http://127.0.0.1:8001]
 */

require_once __DIR__ . '/../includes/db_connect.php';

$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$failures = 0;
function check(string $what, $expected, $actual): void
{
    global $failures;
    if ($expected === $actual) {
        echo "ok   - {$what}\n";
        return;
    }
    $failures++;
    echo "FAIL - {$what}\n       expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n";
}

$company = (int)($argv[1] ?? 2);
$base = rtrim((string)($argv[2] ?? (getenv('SAIFSYS_URL') ?: 'http://127.0.0.1:8001')), '/');
$jarvisKey = defined('JARVIS_API_KEY') ? (string)JARVIS_API_KEY : '';
$ledgerlyKey = defined('LEDGERLY_API_KEY') ? (string)LEDGERLY_API_KEY : '';
if ($jarvisKey === '' || $ledgerlyKey === '') {
    echo "Set JARVIS_API_KEY and LEDGERLY_API_KEY in includes/config.php first.\n";
    exit(1);
}

/** GET the door; returns [status, headers (lower-case name => value), body]. */
function door(string $query, array $headers): array
{
    global $base;
    $ch = curl_init($base . '/api/jarvis/v1/index.php?' . $query);
    $respHeaders = [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HEADERFUNCTION => static function ($ch, $line) use (&$respHeaders) {
            $p = strpos($line, ':');
            if ($p !== false) {
                $respHeaders[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
            }
            return strlen($line);
        },
    ]);
    $body = curl_exec($ch);
    if ($body === false) {
        echo "Cannot reach {$base}: " . curl_error($ch) . "\nStart it: php -S 127.0.0.1:8001 -t . scripts/dev-router.php\n";
        exit(1);
    }
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    return [$status, $respHeaders, (string)$body];
}
function ledgerly(string $query): array
{
    global $ledgerlyKey;
    [$s, $h, $b] = door($query, ['X-Ledgerly-Key: ' . $ledgerlyKey]);
    return [$s, json_decode($b, true), $h, $b];
}
function questions(PDO $conn): int
{
    return (int)$conn->query("SHOW GLOBAL STATUS LIKE 'Questions'")->fetch(PDO::FETCH_ASSOC)['Value'];
}
function db_count(PDO $conn, string $sql, array $params): int
{
    $st = $conn->prepare($sql);
    $st->execute($params);
    return (int)$st->fetchColumn();
}
/** Every page of an action; returns [total, ids, rows]. */
function all_pages(string $action, string $key, int $limit): array
{
    global $company;
    $rows = [];
    $total = -1;
    $ids = [];
    for ($offset = 0; $offset < 100000; $offset += $limit) {
        [$s, $j] = ledgerly("module=finance&action={$action}&company={$company}&from=2026-01-01&offset={$offset}&limit={$limit}");
        if ($s !== 200 || !is_array($j)) {
            check("{$action} page at {$offset} answers 200", 200, $s);
            break;
        }
        $total = $j['total'];
        $ids = $j['ids'];
        $rows = array_merge($rows, $j[$key]);
        if (count($j[$key]) < $limit) {
            break;
        }
    }
    return [$total, $ids, $rows];
}

// 1. Keys.
[$s, $h, $b] = door('action=health', ['X-Ledgerly-Key: ' . $ledgerlyKey]);
check('health with the Ledgerly key', 200, $s);
check('Ledgerly health lists only finance', ['finance'], json_decode($b, true)['modules'] ?? null);
[$s, $h, $b] = door('action=health', ['X-Jarvis-Key: ' . $jarvisKey]);
check('health with the Jarvis key', 200, $s);
check('Jarvis health lists finance too', true, in_array('finance', json_decode($b, true)['modules'] ?? [], true));
[$s] = door('module=ars&action=checkouts&date=2026-12-01', ['X-Ledgerly-Key: ' . $ledgerlyKey]);
check('Ledgerly key refused on module=ars', 403, $s);
[$s] = door('action=checkouts&date=2026-12-01', ['X-Ledgerly-Key: ' . $ledgerlyKey]);
check('Ledgerly key refused on the old ARS address', 403, $s);
[$s] = door('module=realestate&action=directory', ['X-Ledgerly-Key: ' . $ledgerlyKey]);
check('Ledgerly key refused on module=realestate', 403, $s);
[$s] = door('module=finance&action=bank_accounts&company=3', ['X-Ledgerly-Key: ' . $ledgerlyKey]);
check('Ledgerly key refused on another company', 403, $s);
[$s] = door('module=finance&action=bank_accounts', ['X-Ledgerly-Key: ' . $ledgerlyKey]);
check('Ledgerly key refused without company', 403, $s);
[$s] = door('module=finance&action=bank_accounts&company=' . $company, ['X-Ledgerly-Key: wrong']);
check('wrong Ledgerly key refused', 401, $s);
[$s] = door('module=finance&action=bank_accounts&company=' . $company, ['X-Ledgerly-Key: ']);
check('empty Ledgerly key refused', 401, $s);
[$s] = door('module=finance&action=bank_accounts&company=' . $company, []);
check('no key refused', 401, $s);
[$s] = door('module=finance&action=bank_accounts&company=' . $company, ['X-Jarvis-Key: ' . $jarvisKey]);
check('Jarvis key may read finance', 200, $s);

// 2. Parameters.
[$s] = door('module=finance&action=leases', ['X-Jarvis-Key: ' . $jarvisKey]);
check('leases without company is a bad request', 400, $s);
[$s] = ledgerly("module=finance&action=leases&company={$company}&from=2026-13-01");
check('leases with a bad from is a bad request', 400, $s);
[$s] = ledgerly("module=finance&action=nope&company={$company}");
check('unknown finance action', 404, $s);

// 3. Bank accounts.
[$s, $j] = ledgerly("module=finance&action=bank_accounts&company={$company}");
check('bank_accounts answers', 200, $s);
check('bank_accounts = re_bank_accounts of the company',
    db_count($conn, "SELECT COUNT(*) FROM re_bank_accounts WHERE company_id = ?", [$company]), count($j['bank_accounts'] ?? []));

// 4. Leases: paging, ids, shape.
$expectLeases = db_count($conn, "SELECT COUNT(*) FROM re_leases WHERE company_id = ? AND deleted_at IS NULL AND status <> 'draft' AND end_date >= '2026-01-01'", [$company]);
[$total, $ids, $leases] = all_pages('leases', 'leases', 100);
check('leases total = database count', $expectLeases, $total);
check('every page together = total', $expectLeases, count($leases));
$pageIds = array_column($leases, 'id');
sort($pageIds);
$sortedIds = $ids;
sort($sortedIds);
check('ids covers exactly the leases of all pages', $sortedIds, $pageIds);
check('no draft lease', 0, count(array_filter($leases, static fn($l) => $l['status'] === 'draft')));

$keys = ['id', 'lease_number', 'status', 'start_date', 'end_date', 'contract_amount', 'annual_rent', 'security_deposit',
    'is_renewal_lease', 'vat_applicable_on_rent', 'lease_vat_rate', 'termination_date', 'parent_lease_id', 'updated_at',
    'fees', 'tenant', 'unit', 'building', 'installments', 'cheques', 'payments'];
$missing = $leases ? array_values(array_diff($keys, array_keys($leases[0]))) : $keys;
check('lease carries every field of the design', [], $missing);
if ($leases) {
    check('fees keys', ['ejari', 'admin', 'commission', 'chiller', 'amc'], array_keys($leases[0]['fees']));
    check('money is a 2-decimal string', 1, preg_match('/^-?\d+\.\d{2}$/', $leases[0]['contract_amount']));
}

$sample = null;
foreach ($leases as $l) {
    if ($l['lease_number'] === 'PARKPLAC-705-0001') {
        $sample = $l;
    }
}
if ($sample === null) {
    foreach ($leases as $l) {
        if ($l['cheques'] && $l['payments']) {
            $sample = $l;
            break;
        }
    }
}
if ($sample !== null) {
    echo "     sample lease {$sample['lease_number']}: " . count($sample['installments']) . ' installments, '
        . count($sample['cheques']) . ' cheques, ' . count($sample['payments']) . " payments\n";
    check('sample cheques = re_post_dated_cheques of the lease',
        db_count($conn, "SELECT COUNT(*) FROM re_post_dated_cheques WHERE company_id = ? AND lease_id = ?", [$company, $sample['id']]), count($sample['cheques']));
    check('sample payments = re_payments of the lease',
        db_count($conn, "SELECT COUNT(*) FROM re_payments WHERE company_id = ? AND lease_id = ?", [$company, $sample['id']]), count($sample['payments']));
    $chequeKeys = ['id', 'installment_id', 'cheque_number', 'bank_name', 'amount', 'cheque_date', 'received_date', 'status',
        'payment_method', 'deposited_date', 'cleared_date', 'bounced_date', 'bounced_reason', 'replaced_by_cheque_id',
        'deposit_bank_account', 'photo'];
    check('cheque carries every field of the design', [], $sample['cheques'] ? array_values(array_diff($chequeKeys, array_keys($sample['cheques'][0]))) : []);
    $payKeys = ['id', 'receipt_number', 'payment_date', 'amount', 'payment_method', 'cheque_id', 'reference_number', 'bank_account', 'allocations'];
    check('payment carries every field of the design', [], $sample['payments'] ? array_values(array_diff($payKeys, array_keys($sample['payments'][0]))) : []);
    $allocated = 0.0;
    foreach ($sample['payments'] as $p) {
        foreach ($p['allocations'] as $a) {
            $allocated += (float)$a['amount'];
        }
    }
    $dbAllocated = (float)db_count($conn, "SELECT ROUND(COALESCE(SUM(ra.amount_allocated), 0) * 100) FROM re_receipt_allocations ra
        JOIN re_payments p ON p.id = ra.payment_id WHERE p.company_id = ? AND p.lease_id = ?", [$company, $sample['id']])
        + (float)db_count($conn, "SELECT ROUND(COALESCE(SUM(pa.amount_allocated), 0) * 100) FROM re_payment_allocations pa
        JOIN re_payments p ON p.id = pa.payment_id WHERE p.company_id = ? AND p.lease_id = ?", [$company, $sample['id']]);
    check('sample allocations add up to the database', (int)$dbAllocated, (int)round($allocated * 100));
}

// 5. A page of leases costs a fixed number of queries, not one per lease.
$before = questions($conn);
[$s, $j] = ledgerly("module=finance&action=leases&company={$company}&from=2026-01-01&offset=0&limit=100");
$used = questions($conn) - $before - 1;
echo "     one page of " . count($j['leases'] ?? []) . " leases used {$used} queries\n";
check('a lease page uses fewer than 40 queries', true, $used < 40);

// 6. Money out.
foreach ([
    ['bills', 'bills', "SELECT COUNT(*) FROM re_vendor_invoices WHERE company_id = ? AND invoice_date >= '2026-01-01' AND status <> 'draft'"],
    ['vendor_payments', 'vendor_payments', "SELECT COUNT(*) FROM re_vendor_payments WHERE company_id = ? AND payment_date >= '2026-01-01' AND status IN ('posted','void')"],
    ['expenses', 'expenses', "SELECT COUNT(*) FROM erp_expense_headers WHERE company_id = ? AND expense_date >= '2026-01-01' AND status IN ('posted','cancelled')"],
] as [$action, $key, $sql]) {
    $expect = db_count($conn, $sql, [$company]);
    [$total, $ids, $rows] = all_pages($action, $key, 200);
    check("{$action} total = database count", $expect, $total);
    check("{$action} pages together = total", $expect, count($rows));
    $a = array_column($rows, 'id');
    sort($a);
    sort($ids);
    check("{$action} ids covers all pages", $ids, $a);
    check("{$action} rows carry status and updated_at", 0, count(array_filter($rows, static fn($r) => !array_key_exists('status', $r) || !array_key_exists('updated_at', $r))));
    $files = array_merge([], ...array_map(static fn($r) => $r['files'], $rows));
    echo "     {$action}: " . count($rows) . ' rows, ' . count($files) . ' files listed, '
        . count(array_filter($files, static fn($f) => $f['exists'])) . " on disk\n";
}

// 7. Files.
[$s] = ledgerly('module=finance&action=file&ref=nope:1&company=' . $company);
check('unknown file kind is a bad request', 400, $s);
[$s] = ledgerly('module=finance&action=file&ref=' . rawurlencode('journal:../../includes/config.php') . '&company=' . $company);
check('path in ref is refused', 400, $s);
[$s] = ledgerly('module=finance&action=file&ref=journal:999999999&company=' . $company);
check('missing attachment is 404', 404, $s);

$dir = dirname(__DIR__) . '/uploads/journal_attachments';
$madeDir = false;
if (!is_dir($dir)) {
    $madeDir = mkdir($dir, 0775, true);
}
$name = 'ledgerly_door_test_' . bin2hex(random_bytes(4)) . '.txt';
$bytes = "Ledgerly door test\n" . random_bytes(32);
file_put_contents($dir . '/' . $name, $bytes);
$ins = $conn->prepare("INSERT INTO re_journal_attachments (company_id, journal_id, file_name, file_path, mime_type, file_size, uploaded_by)
    VALUES (?, 0, ?, ?, ?, ?, NULL)");
$made = [];
try {
    $ins->execute([$company, 'proof.txt', 'uploads/journal_attachments/' . $name, 'text/plain', strlen($bytes)]);
    $okId = (int)$conn->lastInsertId();
    $made[] = $okId;
    $ins->execute([$company, 'config.php', 'uploads/../includes/config.php', 'text/plain', 1]);
    $evilId = (int)$conn->lastInsertId();
    $made[] = $evilId;
    $ins->execute([$company, 'config.php', '../includes/config.php', 'text/plain', 1]);
    $evil2 = (int)$conn->lastInsertId();
    $made[] = $evil2;

    [$s, $h, $body] = door("module=finance&action=file&ref=journal:{$okId}&company={$company}", ['X-Ledgerly-Key: ' . $ledgerlyKey]);
    check('file streams', 200, $s);
    check('file bytes are the bytes on disk', true, $body === $bytes);
    // PHP appends its default_charset to text/* types.
    check('file Content-Type', 'text/plain', explode(';', (string)($h['content-type'] ?? ''))[0]);
    check('file Content-Length', (string)strlen($bytes), $h['content-length'] ?? null);
    check('file X-File-Name', 'proof.txt', $h['x-file-name'] ?? null);
    [$s] = door("module=finance&action=file&ref=journal:{$okId}&company=" . ($company + 1000), ['X-Ledgerly-Key: ' . $ledgerlyKey]);
    check('Ledgerly file of another company is 403', 403, $s);
    [$s] = door("module=finance&action=file&ref=journal:{$okId}", ['X-Ledgerly-Key: ' . $ledgerlyKey]);
    check('Ledgerly file without company is 403', 403, $s);
    [$s] = door("module=finance&action=file&ref=journal:{$okId}&company=" . ($company + 1000), ['X-Jarvis-Key: ' . $jarvisKey]);
    check('file of another company is 404', 404, $s);
    [$s, $h, $body] = door("module=finance&action=file&ref=journal:{$evilId}&company={$company}", ['X-Ledgerly-Key: ' . $ledgerlyKey]);
    check('stored path climbing out of uploads/ is refused', 404, $s);
    check('nothing of config.php leaks', false, strpos($body, 'DB_PASS') !== false);
    [$s] = door("module=finance&action=file&ref=journal:{$evil2}&company={$company}", ['X-Ledgerly-Key: ' . $ledgerlyKey]);
    check('relative path outside uploads/ is refused', 404, $s);
} finally {
    if ($made) {
        $conn->exec("DELETE FROM re_journal_attachments WHERE id IN (" . implode(',', array_map('intval', $made)) . ")");
    }
    @unlink($dir . '/' . $name);
    if ($madeDir) {
        @rmdir($dir);
    }
}

echo $failures === 0 ? "\nAll good.\n" : "\n{$failures} failure(s).\n";
exit($failures === 0 ? 0 : 1);
