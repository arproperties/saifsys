<?php
/**
 * Finance > Supplier Groups: the payable account each supplier belongs under
 * (Madar: 2210001 Building Materials Suppliers ... 2210005 Subcontractors).
 *
 * A supplier's group is, in this order:
 *   saved  - chosen on the Supplier Groups page (fin_partner_accounts)
 *   used   - the group account its latest ledger line was posted to
 *   name   - guessed from words in its name ("CEMENT" -> Building Materials)
 *   other  - Service Providers, when nothing else fits
 * The voucher form fills a line's ledger account from it when a supplier is
 * picked. Saving a voucher remembers the group account used for a supplier
 * that had none saved, so a correction made on a voucher sticks.
 *
 * The group accounts are found by name among the company's liability ledgers,
 * so a company whose chart has none of them simply gets no groups.
 */

/**
 * Group => [label, regex on the account name, regex on the supplier name].
 * Names are checked in this order; the first match wins. Trading on its own
 * counts as building materials, but only after the contractors are checked.
 */
const FIN_PGROUP_GROUPS = [
    'utility' => ['Utility Suppliers', '/UTILIT/i',
        '/\b(GAS|LPG|DEWA|SEWA|FEWA|ADDC|EMPOWER|ELECTRICITY|WATER|ETISALAT|DU|EMIRATES INTEGRATED|TELECOM(MUNICATIONS?)?|INTERNET|DISTRICT COOLING|TABREED|LOOTAH)\b/i'],
    'vehicle' => ['Vehicle Related & Fuel Suppliers', '/VEHICLE|FUEL/i',
        '/\b(FUEL|PETROL|DIESEL|ENOC|ADNOC|EPPCO|EMARAT|AUTO|AUTOMOBILES?|AUTOMOTIVE|CARS?|TRUCKS?|TYRES?|TIRES?|GARAGE|MOTORS?|VEHICLES?|SALIK|RTA|RENT A CAR|LUBRICANTS?|BATTERY|BATTERIES)\b/i'],
    'building' => ['Building Materials Suppliers', '/BUILDING MATERIAL/i',
        '/\b(BUILDING MATERIALS?|BLDG\.? MATERIALS?|BULD\.?|BULDING|METIRIALS?|CONSTRUCTION MATERIALS?|HARDWARE|CEMENT|STEEL|CONCRETE|READY ?MIX|BLOCKS?|TIMBER|WOOD|PLYWOOD|ALUMINIUM|ALUMINUM|GLASS|PAINTS?|SANITARY|SANITARYWARE|TILES?|MARBLE|GRANITE|PIPES?|ELECTRICALS?|CABLES?|PLUMBING|GYPSUM|SAND|AGGREGATES?|WATERPROOFING|INSULATION|SCAFFOLDING)\b/i'],
    'sub' => ['Subcontractors', '/SUBCONTRACT|SUB-CONTRACT|SUB CONTRACT/i',
        '/\b(CONTRACTING|CONTRACTORS?|CONTRACTS|CONSTRUCTION|ELECTRO ?MECHANICAL|MEP|FIT ?OUT|INTERIORS?|TECHNICAL SERVICES|ENGINEERING|AIR CONDITIONING|HVAC|LANDSCAPING|DEMOLITION|EXCAVATION)\b/i'],
    'trading' => ['', '', '/\b(TRADING|TRDG\.?|TRADERS|TR\.?)\b/i'],
    'service' => ['Service Providers', '/SERVICE PROVIDER/i', ''],
];
/** Where a group came from, as a label. */
const FIN_PGROUP_HOW = ['saved' => 'Saved', 'used' => 'Used before', 'name' => 'From name', 'other' => 'Not matched'];

/**
 * Makes sure the saved-group table exists. Call it on page load, never inside
 * a transaction: creating a table ends one.
 */
function fin_pgroup_ready(PDO $conn): bool
{
    if (isset($GLOBALS['fin_pgroup_ok'])) {
        return $GLOBALS['fin_pgroup_ok'];
    }
    try {
        $chk = $conn->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fin_partner_accounts'");
        $chk->execute();
        if ((int)$chk->fetchColumn() !== 1) {
            $conn->exec("CREATE TABLE IF NOT EXISTS `fin_partner_accounts` (
                `company_id` int(11) NOT NULL,
                `partner_type` varchar(20) NOT NULL,
                `partner_id` int(11) NOT NULL,
                `account_id` int(11) NOT NULL,
                `updated_by` int(11) DEFAULT NULL,
                `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
                PRIMARY KEY (`company_id`,`partner_type`,`partner_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }
        $GLOBALS['fin_pgroup_ok'] = true;
    } catch (PDOException $e) {
        error_log('fin_pgroup_ready: ' . $e->getMessage());
        $GLOBALS['fin_pgroup_ok'] = false;
    }
    return $GLOBALS['fin_pgroup_ok'];
}

/**
 * The company's group accounts: group => ['id', 'code', 'name'], in the order
 * of FIN_PGROUP_GROUPS. Only active liability ledgers (code starting 2) count.
 */
function fin_pgroup_accounts(PDO $conn, int $companyId): array
{
    $stmt = $conn->prepare("
        SELECT a.id, a.code, a.name
          FROM fin_coa_accounts a
         WHERE a.company_id = ? AND a.is_active = 1 AND a.level <> 'total' AND a.code LIKE '2%'
           AND NOT EXISTS (SELECT 1 FROM fin_coa_accounts c WHERE c.parent_id = a.id AND c.level <> 'total')
         ORDER BY a.code
    ");
    $stmt->execute([$companyId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach (FIN_PGROUP_GROUPS as $group => [, $accountRe]) {
        if ($accountRe === '') {
            continue;
        }
        foreach ($rows as $r) {
            if (preg_match($accountRe, (string)$r['name'])) {
                $out[$group] = ['id' => (int)$r['id'], 'code' => (string)$r['code'], 'name' => (string)$r['name']];
                break;
            }
        }
    }
    return $out;
}

/** The group a supplier's name points to, or 'service' when no word matches. */
function fin_pgroup_guess(string $name): array
{
    $name = preg_replace('/[^\p{L}\p{N}&\-]+/u', ' ', $name);
    foreach (FIN_PGROUP_GROUPS as $group => [, , $nameRe]) {
        if ($nameRe !== '' && preg_match($nameRe, $name)) {
            return [$group === 'trading' ? 'building' : $group, 'name'];
        }
    }
    return ['service', 'other'];
}

/**
 * Every supplier of the company with its group: key => ['key', 'name',
 * 'account_id' (0 when the company has no such account), 'how' (saved, used,
 * name or other)], by name.
 */
function fin_pgroup_suppliers(PDO $conn, int $companyId): array
{
    $groups = fin_pgroup_accounts($conn, $companyId);
    if (!$groups) {
        return [];
    }
    $groupIds = array_column($groups, 'id');

    $saved = [];
    if (fin_pgroup_ready($conn)) {
        $stmt = $conn->prepare("SELECT partner_type, partner_id, account_id FROM fin_partner_accounts WHERE company_id = ?");
        $stmt->execute([$companyId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (in_array((int)$r['account_id'], $groupIds, true)) {
                $saved[$r['partner_type'] . ':' . (int)$r['partner_id']] = (int)$r['account_id'];
            }
        }
    }

    // The group account each supplier's latest line went to.
    $used = [];
    $in = implode(',', array_fill(0, count($groupIds), '?'));
    $stmt = $conn->prepare("
        SELECT partner_type, partner_id, account_id
          FROM fin_ledger_entries
         WHERE company_id = ? AND is_void = 0 AND partner_type IS NOT NULL AND account_id IN ({$in})
         ORDER BY entry_date, id
    ");
    $stmt->execute(array_merge([$companyId], $groupIds));
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $used[$r['partner_type'] . ':' . (int)$r['partner_id']] = (int)$r['account_id'];
    }

    $out = [];
    foreach (fin_partners($conn, $companyId) as $key => $p) {
        if ($p['kind'] !== 'supplier') {
            continue;
        }
        if (isset($saved[$key])) {
            [$accountId, $how] = [$saved[$key], 'saved'];
        } elseif (isset($used[$key])) {
            [$accountId, $how] = [$used[$key], 'used'];
        } else {
            [$group, $how] = fin_pgroup_guess($p['name']);
            $accountId = $groups[$group]['id'] ?? 0;
        }
        $out[$key] = ['key' => $key, 'name' => $p['name'], 'account_id' => $accountId, 'how' => $how];
    }
    return $out;
}

/**
 * Saves the groups chosen on the Supplier Groups page: supplier key =>
 * account id. Only this company's suppliers and group accounts are taken.
 * Returns how many rows were saved.
 */
function fin_pgroup_save(PDO $conn, int $companyId, array $choices, int $userId): int
{
    if (!fin_pgroup_ready($conn)) {
        throw new RuntimeException('The supplier group table could not be set up.');
    }
    $groupIds = array_column(fin_pgroup_accounts($conn, $companyId), 'id');
    $suppliers = array_filter(fin_partners($conn, $companyId), static fn($p) => $p['kind'] === 'supplier');
    $ins = $conn->prepare("INSERT INTO fin_partner_accounts (company_id, partner_type, partner_id, account_id, updated_by) VALUES (?,?,?,?,?)
                           ON DUPLICATE KEY UPDATE account_id = VALUES(account_id), updated_by = VALUES(updated_by)");
    $n = 0;
    foreach ($choices as $key => $accountId) {
        $key = (string)$key;
        $accountId = (int)$accountId;
        if (!isset($suppliers[$key]) || !in_array($accountId, $groupIds, true)) {
            continue;
        }
        [$type, $id] = fin_partner_parse($key);
        $ins->execute([$companyId, $type, $id, $accountId, $userId ?: null]);
        $n++;
    }
    return $n;
}

/**
 * After a voucher is saved: a line that puts a supplier with no saved group on
 * a group account saves that account as its group. Lines are the form's
 * ('account_id', 'partner'). Leaves groups already saved alone.
 */
function fin_pgroup_learn(PDO $conn, int $companyId, array $lines, int $userId): void
{
    if (empty($GLOBALS['fin_pgroup_ok'])) {
        return;
    }
    $groupIds = array_column(fin_pgroup_accounts($conn, $companyId), 'id');
    $ins = $conn->prepare("INSERT IGNORE INTO fin_partner_accounts (company_id, partner_type, partner_id, account_id, updated_by) VALUES (?,?,?,?,?)");
    foreach ($lines as $l) {
        $p = fin_partner_parse((string)($l['partner'] ?? ''));
        $accountId = (int)($l['account_id'] ?? 0);
        if (!$p || !in_array($accountId, $groupIds, true)
            || (FIN_PARTNER_SOURCES[$p[0]]['kind'] ?? '') !== 'supplier') {
            continue;
        }
        $ins->execute([$companyId, $p[0], $p[1], $accountId, $userId ?: null]);
    }
}
