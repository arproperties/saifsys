<?php
declare(strict_types=1);

/**
 * Finance > Supplier Groups: the group account a supplier's voucher line takes.
 *
 * Runs against the local database inside a transaction that is rolled back.
 * Needs Madar's Finance chart (company 3, live_hotfix/madar_finance_coa_load.sql)
 * and its suppliers (co_suppliers).
 *
 *     php tests/fin_partner_group_test.php
 */

require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/fin_partner_helper.php';
require_once __DIR__ . '/../includes/fin_voucher_helper.php';
require_once __DIR__ . '/../includes/fin_partner_group_helper.php';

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

// Name guesses.
foreach ([
    'CITY GAS WORKS' => 'utility',
    'Dubai Electricity & Water Authority' => 'utility',
    'ENOC RE' => 'vehicle',
    'NAHR ANDUS AUTO SPARE PARTS TR LLC' => 'vehicle',
    'BLACK STONE TYRES TRADING LLC' => 'vehicle',
    'RASHIDCO CEMENT LLC' => 'building',
    'AL JASSOUR BULDING METIRIAL' => 'building',
    'Mahacons Building & Construction Materials' => 'building',
    'Liping Trading FZCO' => 'building',
    'PLATO BUILDING CONTRACTING LLC' => 'sub',
    'XYZ Waterproofing Contracting' => 'building',
    'DUBAI COURTS' => 'service',
] as $name => $want) {
    check("guess: {$name}", $want, fin_pgroup_guess($name)[0]);
}

$co = 3;
fin_partner_own_ready($conn);
check('table ready', true, fin_pgroup_ready($conn));
$groups = fin_pgroup_accounts($conn, $co);
check('five Madar groups found', ['utility', 'vehicle', 'building', 'sub', 'service'], array_keys($groups));
check('company 2 chart has none of them', [], fin_pgroup_accounts($conn, 2));

$conn->beginTransaction();
try {
    $all = fin_pgroup_suppliers($conn, $co);
    $gas = null;
    foreach ($all as $key => $r) {
        if (strtoupper($r['name']) === 'CITY GAS WORKS') {
            $gas = $key;
        }
    }
    check('City Gas Works is a Madar supplier', true, $gas !== null);
    check('City Gas Works proposed as Utility', $groups['utility']['id'], $all[$gas]['account_id']);
    check('... from its name', 'name', $all[$gas]['how']);

    // Saving keeps a choice; a key or account from elsewhere is skipped.
    $n = fin_pgroup_save($conn, $co, [$gas => $groups['sub']['id'], 'co_supplier:999999' => $groups['sub']['id'], 'tenant:1' => $groups['sub']['id']], 1);
    check('only the real supplier saved', 1, $n);
    $all = fin_pgroup_suppliers($conn, $co);
    check('saved group wins', [$groups['sub']['id'], 'saved'], [$all[$gas]['account_id'], $all[$gas]['how']]);
    check('non-group account refused', 0, fin_pgroup_save($conn, $co, [$gas => 1], 1));

    // A voucher learns the group only for a supplier with none saved.
    $other = null;
    foreach ($all as $key => $r) {
        if ($r['how'] !== 'saved' && $r['account_id'] !== $groups['vehicle']['id']) {
            $other = $key;
            break;
        }
    }
    fin_pgroup_learn($conn, $co, [
        ['account_id' => $groups['vehicle']['id'], 'partner' => $other],
        ['account_id' => $groups['vehicle']['id'], 'partner' => $gas],
    ], 1);
    $all = fin_pgroup_suppliers($conn, $co);
    check('unsaved supplier learns the voucher account', [$groups['vehicle']['id'], 'saved'], [$all[$other]['account_id'], $all[$other]['how']]);
    check('saved supplier keeps its group', $groups['sub']['id'], $all[$gas]['account_id']);
} finally {
    $conn->rollBack();
}

echo $failures ? "\n{$failures} FAILED\n" : "\nAll passed\n";
exit($failures ? 1 : 0);
